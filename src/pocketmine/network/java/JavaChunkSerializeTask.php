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
 * Java map_chunk 异步序列化任务:主线程只做快照提取(字符串拷贝级,
 * 见 JavaChunkSerializer::extractSnapshot),方块状态翻译/palette/光照/NBT
 * 全部在 AsyncPool worker 里算。结果经 JavaChunkCache::complete 回主线程
 * 回填缓存并通知 waiter;失败回调 null,调用方同步回退。
 *
 * ThreadSafe 约束:本类属性只放 string/int/null,快照数组先 serialize 成字符串。
 * waiter 闭包不进 task,存在 JavaChunkCache 的主线程静态表里。
 * shim 单线程模式下 Worker::stack 同步执行 onRun+onCompletion,行为等价同步路径。
 *
 */

namespace pocketmine\network\java;

use pocketmine\scheduler\AsyncTask;
use pocketmine\Server;

class JavaChunkSerializeTask extends AsyncTask{

	/** @var string JavaChunkCache::keyFor() 的键 */
	public $cacheKey;
	/** @var string 快照指纹 */
	public $fingerprint;
	/** @var string serialize() 后的快照(纯标量/字符串/数组) */
	public $snapshotData;
	/** @var string 服务端根路径(worker 里定位 resources/java1.19.2 用) */
	public $resourceBasePath;
	/** @var string|null 序列化好的 map_chunk 包体,失败为 null */
	public $resultBytes = null;
	/** @var string 失败原因(日志/排查用) */
	public $errorMessage = "";

	public function __construct(string $cacheKey, string $fingerprint, array $snapshot, string $resourceBasePath){
		$this->cacheKey = $cacheKey;
		$this->fingerprint = $fingerprint;
		$this->snapshotData = serialize($snapshot);
		$this->resourceBasePath = $resourceBasePath;
	}

	public function onRun(){
		try{
			$snapshot = unserialize($this->snapshotData, ["allowed_classes" => false]);
			if(!is_array($snapshot)
				or !isset($snapshot["blocks"], $snapshot["meta"], $snapshot["biome"], $snapshot["tiles"], $snapshot["borders"])
				or strlen($snapshot["blocks"]) !== 32768
				or strlen($snapshot["meta"]) !== 16384
				or strlen($snapshot["biome"]) !== 64){
				throw new \RuntimeException("invalid chunk snapshot");
			}
			$this->ensureBlockMapInitialized();
			$this->resultBytes = JavaChunkSerializer::serializeSnapshot($snapshot);
			$this->setResult($this->resultBytes, false);
		}catch(\Throwable $e){
			$this->resultBytes = null;
			$this->errorMessage = get_class($e) . ": " . $e->getMessage();
			//不向上抛:失败统一走 complete(null) 让调用方同步回退,
			//避免 AsyncPool 把它当任务崩溃重复记日志
		}
		$this->snapshotData = null; //尽早释放大字符串
	}

	public function onCompletion(Server $server){
		JavaChunkCache::complete($this->cacheKey, $this->fingerprint, $this->resultBytes);
	}

	/**
	 * worker 里 JavaBlockMap 静态表是空的(每线程一份),init() 又依赖
	 * Server::getInstance()->getFilePath() 定位 blocks.json/items.json;
	 * worker 线程没有 Server 实例(getInstance 返回类型声明会直接 TypeError)。
	 * 处理:主线程/shim 下实例存在则直接 init;worker 下反射造一个只带
	 * filePath 的 Server 壳塞进静态 instance,再走正常 init 加载资源。
	 * 壳只在本 worker 线程内可见,init 后 JavaBlockMap::$initialized 为真,
	 * 后续任务零成本。长远更干净的做法是给 JavaBlockMap 加 initFromPath(),
	 * 但该文件不在本包修改范围内,先用此法并在此注明。
	 */
	private function ensureBlockMapInitialized(){
		try{
			$server = Server::getInstance();
			if($server->getFilePath() !== null and $server->getFilePath() !== ""){
				JavaBlockMap::init();
				return;
			}
		}catch(\Throwable $e){
			//worker 线程:无 Server 实例,走下面的壳
		}
		$class = new \ReflectionClass(Server::class);
		$stub = $class->newInstanceWithoutConstructor();
		$filePath = $class->getProperty("filePath");
		$filePath->setAccessible(true);
		$filePath->setValue($stub, $this->resourceBasePath);
		$instance = $class->getProperty("instance");
		$instance->setAccessible(true);
		$instance->setValue(null, $stub);
		JavaBlockMap::init();
	}
}
