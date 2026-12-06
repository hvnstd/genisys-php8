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
 * Java Edition 网络 NBT(1.20.2 前):大端、长度为普通 short/int,root compound 带空名。
 * 与 PE 的小端网络 NBT 不通用,故独立实现。本类只做写出(写入方向够用:
 * registry codec / heightmap / 方块实体)。
 *
 * 值的包装约定:
 *   JavaNbt::b(1) byte | s(2) short | i(3) int | l(4) long | f(5) float | d(0.5) double
 *   str("x") string | bytes("\x01") byte array | lst(T, [values]) list
 *   intArray/lngArray | 普通数组 => compound
 *
 */

namespace pocketmine\network\java;

class JavaNbt{

	const T_BYTE = 1;
	const T_SHORT = 2;
	const T_INT = 3;
	const T_LONG = 4;
	const T_FLOAT = 5;
	const T_DOUBLE = 6;
	const T_BYTE_ARRAY = 7;
	const T_STRING = 8;
	const T_LIST = 9;
	const T_COMPOUND = 10;
	const T_INT_ARRAY = 11;
	const T_LONG_ARRAY = 12;

	/** @var string 输出缓冲 */
	private $buf = "";

	public static function b($v){
		return [self::T_BYTE, (int)$v];
	}

	public static function s($v){
		return [self::T_SHORT, (int)$v];
	}

	public static function i($v){
		return [self::T_INT, (int)$v];
	}

	public static function l($v){
		return [self::T_LONG, (int)$v];
	}

	public static function f($v){
		return [self::T_FLOAT, (float)$v];
	}

	public static function d($v){
		return [self::T_DOUBLE, (float)$v];
	}

	public static function str(string $v){
		return [self::T_STRING, $v];
	}

	public static function bytes(string $v){
		return [self::T_BYTE_ARRAY, $v];
	}

	public static function intArray(array $v){
		return [self::T_INT_ARRAY, array_map("intval", $v)];
	}

	public static function longArray(array $v){
		return [self::T_LONG_ARRAY, array_map("intval", $v)];
	}

	/**
	 * @param int $type 元素 tag 类型(JavaNbt::T_*)
	 * @param array $values 每个元素为该类型的[已包装值]或 compound 数组
	 */
	public static function lst(int $type, array $values){
		return [self::T_LIST, [$type, $values]];
	}

	/**
	 * 写出 root compound(带空名,即网络 NBT 顶层)
	 *
	 * @param array $compound
	 * @return string
	 */
	public static function writeRoot(array $compound) : string{
		$w = new self();
		$w->buf .= chr(self::T_COMPOUND) . pack("n", 0); //root: TAG_Compound + 空名
		$w->writeCompoundPayload($compound);
		$w->buf .= chr(0); //TAG_End
		return $w->buf;
	}

	private function writeCompoundPayload(array $compound){
		foreach($compound as $key => $wrapped){
			if(!is_array($wrapped) or !isset($wrapped[0])){
				//裸数组 => compound
				$this->buf .= chr(self::T_COMPOUND) . $this->nameString((string)$key);
				$this->writeCompoundPayload($wrapped);
				$this->buf .= chr(0);
			}else{
				$this->buf .= chr($wrapped[0]) . $this->nameString((string)$key);
				$this->writePayload($wrapped[0], $wrapped[1]);
			}
		}
	}

	private function writePayload(int $type, $value){
		switch($type){
			case self::T_BYTE:
				$this->buf .= chr($value & 0xff);
				break;
			case self::T_SHORT:
				$this->buf .= pack("n", $value & 0xffff);
				break;
			case self::T_INT:
				$this->buf .= pack("N", $value);
				break;
			case self::T_LONG:
				$this->buf .= pack("NN", $value >> 32, $value & 0xFFFFFFFF);
				break;
			case self::T_FLOAT:
				$this->buf .= pack("G", $value);
				break;
			case self::T_DOUBLE:
				$this->buf .= pack("E", $value);
				break;
			case self::T_BYTE_ARRAY:
				$this->buf .= pack("N", strlen($value)) . $value;
				break;
			case self::T_STRING:
				$this->buf .= pack("n", strlen($value)) . $value;
				break;
			case self::T_LIST:
				$elemType = $value[0];
				$values = $value[1];
				$this->buf .= chr($elemType) . pack("N", count($values));
				foreach($values as $v){
					if($elemType === self::T_COMPOUND){
						$this->writeCompoundPayload($v);
						$this->buf .= chr(0);
					}else{
						$this->writePayload($elemType, is_array($v) ? $v[1] : $v);
					}
				}
				break;
			case self::T_COMPOUND:
				$this->writeCompoundPayload($value);
				$this->buf .= chr(0);
				break;
			case self::T_INT_ARRAY:
				$this->buf .= pack("N", count($value));
				foreach($value as $v){
					$this->buf .= pack("N", $v);
				}
				break;
			case self::T_LONG_ARRAY:
				$this->buf .= pack("N", count($value));
				foreach($value as $v){
					$this->buf .= pack("NN", $v >> 32, $v & 0xFFFFFFFF);
				}
				break;
			default:
				throw new \RuntimeException("Unsupported NBT tag type $type");
		}
	}

	private function nameString(string $name) : string{
		return pack("n", strlen($name)) . $name;
	}
}
