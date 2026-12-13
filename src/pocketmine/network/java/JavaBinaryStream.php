<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/  | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Java Edition 协议(1.19.2 / protocol 760)的二进制读写流。
 * 与 PE 侧 BinaryStream 分开实现:Java 协议全部大端,VarInt/VarLong 为
 * 7bit 分组 little-endian 组序、最高位为续位标志,与 PE 的 varint 不通用。
 *
 */

namespace pocketmine\network\java;

class JavaBinaryStream{

	const MAX_STRING_LENGTH = 32767; //vanilla VarInt-prefixed string 上限

	/** @var string */
	protected $buffer;
	/** @var int */
	protected $offset;

	public function __construct(string $buffer = ""){
		$this->buffer = $buffer;
		$this->offset = 0;
	}

	public function __toString(){
		return $this->buffer;
	}

	public function rewind(){
		$this->offset = 0;
	}

	public function setBuffer(string $buffer = "", int $offset = 0){
		$this->buffer = $buffer;
		$this->offset = $offset;
	}

	/**
	 * @return string
	 */
	public function getBuffer() : string{
		return $this->buffer;
	}

	public function getOffset() : int{
		return $this->offset;
	}

	public function getLength() : int{
		return strlen($this->buffer);
	}

	/**
	 * 是否已读到末尾
	 */
	public function feof() : bool{
		return $this->offset >= strlen($this->buffer);
	}

	/**
	 * 读取 $len 字节
	 */
	public function get(int $len) : string{
		if($len < 0 or $this->offset + $len > strlen($this->buffer)){
			throw new \RuntimeException("Not enough bytes left in JavaBinaryStream (need $len, have " . (strlen($this->buffer) - $this->offset) . ")");
		}
		$result = substr($this->buffer, $this->offset, $len);
		$this->offset += $len;
		return $result;
	}

	/**
	 * 是否还有未读字节(不消费缓冲)
	 */
	public function hasRemaining() : bool{
		return $this->offset < strlen($this->buffer);
	}

	public function getRemaining() : string{
		$result = substr($this->buffer, $this->offset);
		$this->offset = strlen($this->buffer);
		return $result;
	}

	/**
	 * 读取一个 VarInt(按补码解释,支持负值)
	 */
	public function readVarInt() : int{
		$result = 0;
		for($i = 0; $i < 5; ++$i){
			if($this->offset >= strlen($this->buffer)){
				throw new \RuntimeException("No bytes left to read VarInt");
			}
			$byte = ord($this->buffer[$this->offset++]);
			if($i === 4 and ($byte & 0x7f) > 0x0f){
				throw new \RuntimeException("VarInt fifth byte has invalid high bits");
			}
			$result |= ($byte & 0x7f) << (7 * $i);
			if(($byte & 0x80) === 0){
				return JavaBinaryStream::signExtend32($result);
			}
		}
		throw new \RuntimeException("VarInt is too big");
	}

	/**
	 * 读取一个 VarLong(按补码解释,支持负值)
	 */
	public function readVarLong() : int{
		$result = 0;
		for($i = 0; $i < 10; ++$i){
			if($this->offset >= strlen($this->buffer)){
				throw new \RuntimeException("No bytes left to read VarLong");
			}
			$byte = ord($this->buffer[$this->offset++]);
			$result |= ($byte & 0x7f) << (7 * $i);
			if(($byte & 0x80) === 0){
				return $result; //PHP int 即 64 位补码,位或组合的结果已是正确的有符号值
			}
		}
		throw new \RuntimeException("VarLong is too big");
	}

	/**
	 * VarInt 前缀长度 + UTF-8 字节的字符串
	 */
	public function readString() : string{
		$len = $this->readVarInt();
		if($len < 0 or $len > JavaBinaryStream::MAX_STRING_LENGTH){
			throw new \RuntimeException("String length $len out of range");
		}
		return $this->get($len);
	}

	/**
	 * 16 字节二进制 UUID,返回 32 位 hex 字符串(无连字符)
	 */
	public function readUUID() : string{
		return bin2hex($this->get(16));
	}

	/**
	 * 32/36 位 hex UUID 字符串 -> 16 字节二进制
	 */
	public function readUUIDString() : string{
		$s = str_replace("-", "", $this->readString());
		if(strlen($s) !== 32 or !ctype_xdigit($s)){
			throw new \RuntimeException("Invalid UUID string");
		}
		return hex2bin($s);
	}

	public function readBool() : bool{
		return $this->get(1) !== "\x00";
	}

	public function readByte() : int{
		return ord($this->get(1)) << 56 >> 56; //signed,经 64 位符号位扩展
	}

	public function readUByte() : int{
		return ord($this->get(1));
	}

	public function readShort() : int{
		return unpack("n", $this->get(2))[1] << 48 >> 48; //signed,经 64 位符号位扩展
	}

	public function readUShort() : int{
		return unpack("n", $this->get(2))[1];
	}

	public function readInt() : int{
		return JavaBinaryStream::signExtend32(unpack("N", $this->get(4))[1]);
	}

	public function readLong() : int{
		//unpack("J") 在符号位置 1 时超出 PHP_INT_MAX 会退化成 float,改用小端有符号 q + strrev 精确还原
		return unpack("q", strrev($this->get(8)))[1];
	}

	public function readFloat() : float{
		return unpack("G", $this->get(4))[1];
	}

	public function readDouble() : float{
		return unpack("E", $this->get(8))[1];
	}

	/**
	 * 1.14+ Position:x(26bit) z(26bit) y(12bit) 打包进一个 long
	 * @return int[] [x, y, z]
	 */
	public function readPosition() : array{
		$v = $this->readLong();
		$x = $v >> 38; //算术右移,x 的符号位(bit63)已被自动扩展,勿再手动扩展
		$z = ($v >> 12) & 0x3FFFFFF;
		$y = $v & 0xFFF;
		if($z & 0x2000000){ //26bit 符号扩展
			$z -= 0x4000000;
		}
		if($y & 0x800){ //12bit 符号扩展
			$y -= 0x1000;
		}
		return [$x, $y, $z];
	}

	public function put(string $bytes){
		$this->buffer .= $bytes;
	}

	public function writeVarInt(int $v){
		$this->buffer .= self::encodeVarInt($v);
	}

	/** VarInt 编码为字符串(分帧等热路径免建流对象);字节与 writeVarInt 完全一致 */
	public static function encodeVarInt(int $v) : string{
		$v = JavaBinaryStream::toUnsigned32($v);
		$out = "";
		while(true){
			if(($v & ~0x7f) === 0){
				return $out . chr($v);
			}
			$out .= chr(($v & 0x7f) | 0x80);
			$v >>= 7;
		}
	}

	public function writeVarLong(int $v){
		//负数必须按无符号 64 位补码编满 10 字节,与 Java 端 >>> 循环编码一致;
		//"最优短编码"(首组 bit6 判断)只对明确按有符号 N 位解释的解码器有效,标准 VarLong 解码器不认
		if($v < 0){
			for($i = 0; $i < 9; ++$i){
				$this->buffer .= chr(($v & 0x7f) | 0x80);
				$v >>= 7; //算术右移,高位持续补 1,保证各组低 7 位与无进制表示一致
			}
			$this->buffer .= chr($v & 1); //第 10 组只剩 bit63
			return;
		}
		while(true){
			if(($v & ~0x7f) === 0){
				$this->buffer .= chr($v);
				return;
			}
			$this->buffer .= chr(($v & 0x7f) | 0x80);
			$v >>= 7;
		}
	}

	public function writeString(string $s){
		$this->writeVarInt(strlen($s));
		$this->buffer .= $s;
	}

	public function writeUUID(string $hex){ //32 hex 无连字符
		$this->buffer .= hex2bin(str_replace("-", "", $hex));
	}

	public function writeUUIDString(string $hex){
		$this->writeString(str_replace("-", "", $hex));
	}

	public function writeBool(bool $b){
		$this->buffer .= $b ? "\x01" : "\x00";
	}

	public function writeByte(int $b){
		$this->buffer .= chr($b & 0xff);
	}

	public function writeUByte(int $b){
		$this->buffer .= chr($b & 0xff);
	}

	public function writeShort(int $b){
		$this->buffer .= pack("n", $b & 0xffff);
	}

	public function writeUShort(int $b){
		$this->buffer .= pack("n", $b & 0xffff);
	}

	public function writeInt(int $b){
		$this->buffer .= pack("N", $b);
	}

	public function writeLong(int $b){
		$this->buffer .= pack("NN", $b >> 32, $b & 0xFFFFFFFF);
	}

	public function writeFloat(float $v){
		$this->buffer .= pack("G", $v);
	}

	public function writeDouble(float $v){
		$this->buffer .= pack("E", $v);
	}

	/**
	 * 1.14+ Position
	 */
	public function writePosition(int $x, int $y, int $z){
		$this->writeLong((($x & 0x3FFFFFF) << 38) | (($z & 0x3FFFFFF) << 12) | ($y & 0xFFF));
	}

	/**
	 * 无符号 32 位模式值转有符号 int(补码解释)
	 */
	public static function signExtend32(int $v) : int{
		if($v >= 0x80000000 and $v <= 0xFFFFFFFF){
			return $v - 0x100000000;
		}
		return $v;
	}

	public static function toUnsigned32(int $v) : int{
		return $v & 0xFFFFFFFF;
	}
}
