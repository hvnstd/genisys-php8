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
 * Java Edition 的包分帧(1.19.2 / protocol 760):
 *   未压缩:  [帧总长 VarInt][包ID VarInt + 包体]
 *   已压缩:  [帧总长 VarInt][数据长度 VarInt][zlib(包ID VarInt + 包体)]
 *            数据长度为 0 表示本帧未压缩(长度小于阈值时允许)
 * zlib 为 RFC1950 包装(Java Deflater/Inflater 默认格式),非 raw deflate。
 *
 */

namespace pocketmine\network\java;

class JavaFraming{

	const NO_COMPRESSION = -1; //status 阶段 / Set Compression 包发送前

	/**
	 * 编码一个完整帧
	 *
	 * @param int $packetId 包ID(VarInt)
	 * @param string $payload 包体
	 * @param int $threshold 压缩阈值,JavaFraming::NO_COMPRESSION 表示未启用压缩
	 */
	public static function encodePacket(int $packetId, string $payload, int $threshold = JavaFraming::NO_COMPRESSION) : string{
		//热路径(每包必经):不建流对象,帧头/包 ID 用静态 VarInt 编码,
		//各段一次 implode 拼装,避免 payload 被 inner/body/frame 逐层拷贝
		$idBytes = JavaBinaryStream::encodeVarInt($packetId);
		$innerLen = strlen($idBytes) + strlen($payload);
		if($threshold >= 0 and $innerLen >= $threshold){
			$body = JavaBinaryStream::encodeVarInt($innerLen)
				. zlib_encode($idBytes . $payload, ZLIB_ENCODING_DEFLATE);
			return JavaBinaryStream::encodeVarInt(strlen($body)) . $body;
		}
		$prefix = $threshold >= 0 ? "\x00" : ""; //已启用压缩但本帧未压缩:数据长度 0
		return implode("", [
			JavaBinaryStream::encodeVarInt(strlen($prefix) + $innerLen),
			$prefix,
			$idBytes,
			$payload,
		]);
	}

	/**
	 * 尝试从缓冲区头部解析一个 VarInt(不消费)
	 *
	 * @param string $buffer
	 * @param int $consumed 解析引用:成功时消耗的字节数
	 * @param bool $complete 引用:字节是否齐全
	 * @return int
	 */
	public static function peekVarInt(string $buffer, int &$consumed, bool &$complete) : int{
		$complete = false;
		$consumed = 0;
		$result = 0;
		for($i = 0; $i < 5; ++$i){
			if($i >= strlen($buffer)){
				return 0; //字节还没到齐
			}
			$byte = ord($buffer[$i]);
			$result |= ($byte & 0x7f) << (7 * $i);
			++$consumed;
			if(($byte & 0x80) === 0){
				$complete = true;
				return JavaBinaryStream::signExtend32($result);
			}
		}
		throw new \RuntimeException("Framed packet length VarInt is too big");
	}
}
