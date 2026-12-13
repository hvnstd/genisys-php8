<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Java 协议流式解帧器:TCP 分片到达时持续 push,凑齐完整帧后解出 [包ID, 包体]。
 * threshold 在收到服务端 Set Compression 后调用 setThreshold() 切换。
 *
 */

namespace pocketmine\network\java;

class JavaFrameDecoder{

	//解压后单帧上限:原版帧长上限约 2MiB,8MiB 已留足余量;防压缩炸弹在主线程展开到 GB 级
	const MAX_DECOMPRESSED_LENGTH = 2097152; //2MiB(原版量级;旧 8MiB×1024 帧单批可展开约 8GiB)
	//入站背压:单批最多解出包数,余帧留缓冲由会话 tick 续排,防小包洪泛一 tick 卡死主线程
	const MAX_PACKETS_PER_PUSH = 256;
	//单批解压总字节预算:防多帧各自不超限但合计展开撑爆主线程
	const MAX_DECOMPRESSED_PER_PUSH = 8388608; //8MiB
	//未消费缓冲上限(单帧上限 2MiB,留 4 帧余量):超限说明对端只发不被消费/声明不一致,断开
	const MAX_BUFFER_LENGTH = 8388608; //8MiB

	/** @var string */
	private $buffer = "";
	/** @var int 已消费游标:帧切分只推进游标不 substr 剩余缓冲,免每帧 O(剩余) 拷贝成 O(n^2) */
	private $offset = 0;
	/** @var int */
	private $threshold = JavaFraming::NO_COMPRESSION;
	/** @var bool 是否允许入站 0x03 自动切换阈值(仅客户端侧解码器;服务端必须关,防攻击者自设阈值) */
	private $allowThresholdSwitch = true;
	/** @var int 本批已解压字节累计 */
	private $pushDecompressed = 0;

	public function setAllowThresholdSwitch(bool $allow){
		$this->allowThresholdSwitch = $allow;
	}

	public function setThreshold(int $threshold){
		$this->threshold = $threshold;
	}

	public function getThreshold() : int{
		return $this->threshold;
	}

	/**
	 * 喂入 socket 原始字节,返回本批凑齐的所有完整包:[[packetId, payload], ...]
	 * 半截帧留在内部缓冲等下一次 push。
	 *
	 * @param string $bytes
	 * @return array[]
	 */
	public function push(string $bytes) : array{
		if($bytes !== ""){
			if($this->offset > 0){
				//追加前先压掉已消费前缀,缓冲只留未消费部分
				$this->buffer = $this->offset >= strlen($this->buffer) ? "" : substr($this->buffer, $this->offset);
				$this->offset = 0;
			}
			$this->buffer .= $bytes;
			if(strlen($this->buffer) > self::MAX_BUFFER_LENGTH){
				throw new \RuntimeException("Inbound buffer too large: " . strlen($this->buffer));
			}
		}
		$out = [];
		$this->pushDecompressed = 0;
		$bufLen = strlen($this->buffer);
		while(count($out) < self::MAX_PACKETS_PER_PUSH){
			$consumed = 0;
			$complete = false;
			//长度前缀至多 5 字节,只切一小片给 peek,免整缓冲传参
			$frameLen = JavaFraming::peekVarInt(substr($this->buffer, $this->offset, 5), $consumed, $complete);
			if(!$complete){
				break; //长度前缀还没读齐
			}
			if($frameLen <= 0){
				throw new \RuntimeException("Invalid framed packet length $frameLen");
			}
			//原版上限 2^21-1;防恶意声明超大帧缓慢喂字节撑爆内存
			if($frameLen > 2097151){
				throw new \RuntimeException("Frame too large: $frameLen");
			}
			if($bufLen - $this->offset < $consumed + $frameLen){
				break; //帧体还没到齐
			}
			$frame = substr($this->buffer, $this->offset + $consumed, $frameLen);
			$this->offset += $consumed + $frameLen;
			$out[] = $this->decodeFrame($frame);
		}
		if($this->offset >= $bufLen){
			$this->buffer = "";
			$this->offset = 0;
		}
		return $out;
	}

	/** 缓冲中是否还有已凑齐未解出的帧(单批封顶后由会话 tick 以 push("") 续排) */
	public function hasPending() : bool{
		if($this->offset >= strlen($this->buffer)){
			return false;
		}
		$consumed = 0;
		$complete = false;
		try{
			$frameLen = JavaFraming::peekVarInt(substr($this->buffer, $this->offset, 5), $consumed, $complete);
		}catch(\Throwable $e){
			return true; //坏前缀交给 push 抛错断开,不在此吞
		}
		return $complete and $frameLen > 0 and strlen($this->buffer) - $this->offset >= $consumed + $frameLen;
	}

	/**
	 * @return array [packetId, payload]
	 */
	private function decodeFrame(string $frame) : array{
		if($this->threshold >= 0){
			$s = new JavaBinaryStream($frame);
			$dataLen = $s->readVarInt();
			if($dataLen === 0){
				$payload = $s->getRemaining();
			}elseif($dataLen < 0){
				throw new \RuntimeException("Negative data length $dataLen");
			}elseif($dataLen < $this->threshold){
				//协议要求:小于阈值的包必须以 dataLen=0 明文发送,非零小长度是违规帧
				throw new \RuntimeException("Compressed packet below threshold: declared $dataLen, threshold {$this->threshold}");
			}elseif($dataLen > self::MAX_DECOMPRESSED_LENGTH or $this->pushDecompressed + $dataLen > self::MAX_DECOMPRESSED_PER_PUSH){
				//解压前先拒:声明长度超限的帧不给解压器任何展开机会
				throw new \RuntimeException("Decompressed packet too large: $dataLen");
			}else{
				$compressed = $s->getRemaining();
				//max_length 再兜一层:实际展开超过声明/上限时直接失败,不分配超限内存
				$payload = @zlib_decode($compressed, self::MAX_DECOMPRESSED_LENGTH);
				if($payload === false){
					throw new \RuntimeException("Failed to inflate framed packet");
				}
				$this->pushDecompressed += strlen($payload);
				if(strlen($payload) !== $dataLen){
					throw new \RuntimeException("Compressed packet length mismatch: declared $dataLen, decoded " . strlen($payload));
				}
			}
		}else{
			$payload = $frame;
		}

		$ps = new JavaBinaryStream($payload);
		$id = $ps->readVarInt();
		$rest = substr($payload, $ps->getOffset());
		//客户端侧:同一 TCP 批次里 Set Compression 后面的帧已按新规则压缩,
		//这里在解出 0x03 时立即切换阈值,避免整批包被按旧规则误读
		if($this->allowThresholdSwitch and $this->threshold < 0 and $id === 0x03){
			try{
				$cs = new JavaBinaryStream($rest);
				$this->setThreshold($cs->readVarInt());
			}catch(\Throwable $e){
			}
		}
		return [$id, $rest];
	}
}
