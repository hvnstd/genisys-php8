<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Java map_chunk 包体缓存(参考 PM5 ChunkCache 的思路,协议字节不变):
 * - 键 = 世界标识 + 区块坐标;条目另带内容指纹(JavaChunkSerializer::fingerprint),
 *   指纹不符即视为失效,不依赖任何方块变更事件钩子。
 * - 值 = 帧前包体字节,即 JavaSession::sendPacket(0x21, $bytes) 的 $bytes;
 *   帧头/压缩因会话而异,不进缓存。
 * - LRU:PHP 数组保序,命中移到队尾,超限从队头淘汰;条目数与总字节双限。
 * - 异步去重:同一区块同一指纹的并发请求只投递一个 JavaChunkSerializeTask,
 *   其余请求挂 waiter 列表,完成时统一回调(主线程)。
 * 本类全部状态只在主线程访问(task 的 onCompletion 也在主线程),无需加锁。
 *
 */

namespace pocketmine\network\java;

use pocketmine\Server;

class JavaChunkCache{

	/** 默认条目上限:视距半径 2 时单玩家 25 区块,512 约够 20 名 Java 玩家的工作集 */
	const DEFAULT_MAX_ENTRIES = 512;
	/** 默认总字节上限 32MiB:单包体典型 20-40KB,512 条约 10-20MB,双限取先到者 */
	const DEFAULT_MAX_BYTES = 33554432;

	private static $maxEntries = self::DEFAULT_MAX_ENTRIES;
	private static $maxBytes = self::DEFAULT_MAX_BYTES;

	/** @var array key => [fingerprint, bytes],数组序即 LRU 序(队头最旧) */
	private static $entries = [];
	private static $totalBytes = 0;

	/** @var array pendingKey(key."\x00".fingerprint) => callable[] 等待者(主线程闭包,不进 task) */
	private static $pending = [];
	/** @var array pendingKey => 投递时间(microtime),任务丢失时超时兜底 */
	private static $pendingSince = [];
	/** pending 超时秒数:worker 死亡/任务被强制移除时 onCompletion 永不触发,
	 *  waiter 会永久挂起、该区块再也发不出去;超时后 complete(null) 走同步回退 */
	const PENDING_TIMEOUT = 60.0;
	/** @var array key => 最近一次请求的 fingerprint(防旧任务完成时覆盖新内容) */
	private static $latestFingerprint = [];

	private static $stats = [
		"hits" => 0,
		"misses" => 0,
		"puts" => 0,
		"evictions" => 0,
		"asyncSubmitted" => 0,
		"asyncDeduped" => 0,
		"asyncCompleted" => 0,
		"asyncFailed" => 0,
	];

	/** 调整上限(测试/调优用);调小后立即淘汰到限内 */
	public static function configure(int $maxEntries, int $maxBytes){
		self::$maxEntries = max(1, $maxEntries);
		self::$maxBytes = max(1, $maxBytes);
		self::evict();
	}

	/**
	 * 缓存键:世界标识 + 区块坐标。$worldId 建议传 (string)$level->getId()
	 * (缓存仅运行时存在);长度前缀防标识含分隔符时撞键。
	 */
	public static function keyFor(string $worldId, int $chunkX, int $chunkZ) : string{
		return strlen($worldId) . ":" . $worldId . ":" . $chunkX . ":" . $chunkZ;
	}

	/**
	 * 查缓存:指纹一致才命中;指纹不符说明内容已变,删旧条目按未命中处理。
	 */
	public static function get(string $key, string $fingerprint) : ?string{
		if(!isset(self::$entries[$key])){
			++self::$stats["misses"];
			return null;
		}
		$entry = self::$entries[$key];
		if($entry[0] !== $fingerprint){
			self::$totalBytes -= strlen($entry[1]);
			unset(self::$entries[$key]);
			++self::$stats["misses"];
			return null;
		}
		//LRU:移到队尾
		unset(self::$entries[$key]);
		self::$entries[$key] = $entry;
		++self::$stats["hits"];
		return $entry[1];
	}

	/**
	 * 存入包体。单条超过字节上限则不存(返回 false),避免一条挤光整个缓存。
	 */
	public static function put(string $key, string $fingerprint, string $bytes) : bool{
		$size = strlen($bytes);
		if($size > self::$maxBytes){
			return false;
		}
		if(isset(self::$entries[$key])){
			self::$totalBytes -= strlen(self::$entries[$key][1]);
			unset(self::$entries[$key]);
		}
		self::$entries[$key] = [$fingerprint, $bytes];
		self::$totalBytes += $size;
		++self::$stats["puts"];
		self::evict();
		return true;
	}

	private static function evict(){
		while(count(self::$entries) > self::$maxEntries or self::$totalBytes > self::$maxBytes){
			$oldest = array_key_first(self::$entries);
			if($oldest === null){
				break;
			}
			self::$totalBytes -= strlen(self::$entries[$oldest][1]);
			unset(self::$entries[$oldest]);
			++self::$stats["evictions"];
		}
	}

	/**
	 * 异步请求区块包体(主线程调用):
	 * - 缓存命中:$onDone($bytes) 立即同步回调(注意重入,调用方先登记状态再调本方法);
	 * - 同区块同指纹已有任务在飞:挂 waiter,不重复投递(多玩家同区块只算一次);
	 * - 否则投递 JavaChunkSerializeTask 到 AsyncPool。
	 * $onDone(?string $bytes):失败时传 null,调用方应走同步回退
	 * (JavaChunkSerializer::serializeCached 或 serialize)。
	 * shim 单线程模式下任务同步执行,$onDone 可能在本方法返回前就被回调。
	 */
	public static function requestAsync(string $worldId, array $snapshot, callable $onDone){
		$key = self::keyFor($worldId, (int)$snapshot["x"], (int)$snapshot["z"]);
		$fingerprint = JavaChunkSerializer::fingerprint($snapshot);
		unset(self::$latestFingerprint[$key]); //移到队尾,便于下面按旧淘汰
		self::$latestFingerprint[$key] = $fingerprint;
		//防 latest 表随访问过的区块数无界增长:只保留最近 2 倍缓存容量的键
		while(count(self::$latestFingerprint) > self::$maxEntries * 2){
			unset(self::$latestFingerprint[array_key_first(self::$latestFingerprint)]);
		}

		$hit = self::get($key, $fingerprint);
		if($hit !== null){
			$onDone($hit);
			return;
		}

		self::sweepStalePending();

		$pendingKey = $key . "\x00" . $fingerprint;
		if(isset(self::$pending[$pendingKey])){
			self::$pending[$pendingKey][] = $onDone;
			++self::$stats["asyncDeduped"];
			return;
		}
		self::$pending[$pendingKey] = [$onDone];
		self::$pendingSince[$pendingKey] = microtime(true);
		try{
			$server = Server::getInstance();
			$task = new JavaChunkSerializeTask($key, $fingerprint, $snapshot, $server->getFilePath());
			++self::$stats["asyncSubmitted"];
			$server->getScheduler()->scheduleAsyncTask($task);
		}catch(\Throwable $e){
			//投递失败(调度器不可用等):走失败回调,调用方同步回退
			self::complete($key, $fingerprint, null);
		}
	}

	/**
	 * 任务完成入口(JavaChunkSerializeTask::onCompletion 在主线程调用)。
	 * 成功且仍是该区块最近请求的指纹才回填缓存(内容在飞期间又变了,
	 * 旧结果只发给当时的 waiter,不污染缓存);失败统一回调 null。
	 */
	public static function complete(string $key, string $fingerprint, ?string $bytes){
		$pendingKey = $key . "\x00" . $fingerprint;
		$waiters = self::$pending[$pendingKey] ?? [];
		unset(self::$pending[$pendingKey]);
		unset(self::$pendingSince[$pendingKey]);
		if($bytes !== null){
			++self::$stats["asyncCompleted"];
			if((self::$latestFingerprint[$key] ?? null) === $fingerprint){
				self::put($key, $fingerprint, $bytes);
			}
		}else{
			++self::$stats["asyncFailed"];
		}
		foreach($waiters as $onDone){
			try{
				$onDone($bytes);
			}catch(\Throwable $e){
				//单个 waiter 异常(如会话已断开)不能拖死其余 waiter 与 AsyncPool 回收
				try{
					Server::getInstance()->getLogger()->logException($e);
				}catch(\Throwable $ignored){
				}
			}
		}
	}

	/** 超时 pending 按失败完成,触发 waiter 同步回退,防任务丢失永久挂起 */
	private static function sweepStalePending(){
		if(count(self::$pendingSince) === 0){
			return;
		}
		$now = microtime(true);
		foreach(self::$pendingSince as $pendingKey => $since){
			if($now - $since >= self::PENDING_TIMEOUT){
				$pos = strrpos($pendingKey, "\x00");
				if($pos !== false){
					self::complete(substr($pendingKey, 0, $pos), substr($pendingKey, $pos + 1), null);
				}else{
					unset(self::$pending[$pendingKey], self::$pendingSince[$pendingKey]);
				}
			}
		}
	}

	/** 清空缓存条目(统计保留;在飞任务与 waiter 不受影响,完成时照常回调) */
	public static function clear(){
		self::$entries = [];
		self::$totalBytes = 0;
		self::$latestFingerprint = [];
	}

	/** @return array 命中/未命中/淘汰/异步计数 + 当前条目数/字节数/在飞数 */
	public static function stats() : array{
		return self::$stats + [
			"entries" => count(self::$entries),
			"bytes" => self::$totalBytes,
			"pending" => count(self::$pending),
			"maxEntries" => self::$maxEntries,
			"maxBytes" => self::$maxBytes,
		];
	}
}
