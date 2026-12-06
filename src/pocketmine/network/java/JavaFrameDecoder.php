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

	/** @var string */
	private $buffer = "";
	/** @var int */
	private $threshold = JavaFraming::NO_COMPRESSION;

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
		$this->buffer .= $bytes;
		$out = [];
		while(true){
			$consumed = 0;
			$complete = false;
			$frameLen = JavaFraming::peekVarInt($this->buffer, $consumed, $complete);
			if(!$complete){
				break; //长度前缀还没读齐
			}
			if($frameLen < 0){
				throw new \RuntimeException("Negative framed packet length $frameLen");
			}
			//原版上限 2^21-1;防恶意声明超大帧缓慢喂字节撑爆内存
			if($frameLen > 2097151){
				throw new \RuntimeException("Frame too large: $frameLen");
			}
			if(strlen($this->buffer) < $consumed + $frameLen){
				break; //帧体还没到齐
			}
			$frame = substr($this->buffer, $consumed, $frameLen);
			$this->buffer = substr($this->buffer, $consumed + $frameLen);
			$out[] = $this->decodeFrame($frame);
		}
		return $out;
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
			}else{
				$compressed = $s->getRemaining();
				$payload = zlib_decode($compressed);
				if($payload === false){
					throw new \RuntimeException("Failed to inflate framed packet");
				}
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
		if($this->threshold < 0 and $id === 0x03){
			try{
				$cs = new JavaBinaryStream($rest);
				$this->setThreshold($cs->readVarInt());
			}catch(\Throwable $e){
			}
		}
		return [$id, $rest];
	}
}
