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
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 * 
 *
*/
namespace pocketmine\utils;
#include <rules/DataPacket.h>
#ifndef COMPILE
#endif
use pocketmine\item\Item;

class BinaryStream extends \stdClass{
	public $offset;
	public $buffer;

	public function __construct($buffer = "", $offset = 0){
		$this->buffer = $buffer;
		$this->offset = $offset;
	}

	public function reset(){
		$this->buffer = "";
		$this->offset = 0;
	}

	public function setBuffer($buffer = null, $offset = 0){
		$this->buffer = $buffer;
		$this->offset = (int) $offset;
	}

	public function getOffset(){
		return $this->offset;
	}

	public function getBuffer(){
		return $this->buffer;
	}

	/**
	 * Reads $len bytes from the buffer, or the rest of the buffer if $len is true.
	 *
	 * @param int|bool $len
	 *
	 * @throws \RuntimeException if $len is negative or exceeds the remaining bytes.
	 *         Network callers (RakLibInterface::handleEncapsulated,
	 *         Network::processBatch) catch \Throwable around packet decoding,
	 *         so a malformed/truncated packet is dropped instead of being
	 *         processed with silently truncated field values.
	 */
	public function get($len){
		$buffer = (string) $this->buffer;
		if($len === true){
			return $this->offset >= strlen($buffer) ? "" : substr($buffer, $this->offset);
		}
		$len = (int) $len;
		$remaining = strlen($buffer) - $this->offset;
		if($len < 0 or $this->offset < 0 or $len > $remaining){
			throw new \RuntimeException("Not enough bytes left in BinaryStream (need " . $len . ", have " . max(0, $remaining) . " at offset " . $this->offset . ")");
		}
		if($len === 0){
			return "";
		}
		$result = substr($buffer, $this->offset, $len);
		$this->offset += $len;
		return $result;
	}

	public function put($str){
		$this->buffer .= $str;
	}

	public function getLong(){
		return Binary::readLong($this->get(8));
	}

	public function putLong($v){
		$this->buffer .= Binary::writeLong($v);
	}

	public function getInt(){
		return Binary::readInt($this->get(4));
	}

	public function putInt($v){
		$this->buffer .= Binary::writeInt($v);
	}

	public function getLLong(){
		return Binary::readLLong($this->get(8));
	}

	public function putLLong($v){
		$this->buffer .= Binary::writeLLong($v);
	}

	public function getLInt(){
		return Binary::readLInt($this->get(4));
	}

	public function putLInt($v){
		$this->buffer .= Binary::writeLInt($v);
	}

	public function getSignedShort(){
		return Binary::readSignedShort($this->get(2));
	}

	public function putShort($v){
		$this->buffer .= Binary::writeShort($v);
	}

	public function getShort(){
		return Binary::readShort($this->get(2));
	}

	public function putSignedShort($v){
		$this->buffer .= Binary::writeShort($v);
	}

	public function getFloat(){
		return Binary::readFloat($this->get(4));
	}

	public function putFloat($v){
		$this->buffer .= Binary::writeFloat($v);
	}

	public function getLShort($signed = true){
		return $signed ? Binary::readSignedLShort($this->get(2)) : Binary::readLShort($this->get(2));
	}

	public function putLShort($v){
		$this->buffer .= Binary::writeLShort($v);
	}

	public function getLFloat(){
		return Binary::readLFloat($this->get(4));
	}

	public function putLFloat($v){
		$this->buffer .= Binary::writeLFloat($v);
	}

	public function getTriad(){
		return Binary::readTriad($this->get(3));
	}

	public function putTriad($v){
		$this->buffer .= Binary::writeTriad($v);
	}

	public function getLTriad(){
		return Binary::readLTriad($this->get(3));
	}

	public function putLTriad($v){
		$this->buffer .= Binary::writeLTriad($v);
	}

	public function getByte(){
		$buffer = (string) $this->buffer;
		if($this->offset < 0 or $this->offset >= strlen($buffer)){
			throw new \RuntimeException("Not enough bytes left in BinaryStream (need 1, have 0 at offset " . $this->offset . ")");
		}
		return ord($buffer[$this->offset++]);
	}

	public function putByte($v){
		$this->buffer .= chr($v);
	}

	public function getDataArray($len = 10){
		$data = [];
		for($i = 1; $i <= $len and !$this->feof(); ++$i){
			$data[] = $this->get($this->getTriad());
		}
		return $data;
	}

	public function putDataArray(array $data = []){
		foreach($data as $v){
			$this->putTriad(strlen($v));
			$this->put($v);
		}
	}

	public function getUUID(){
		return UUID::fromBinary($this->get(16));
	}

	public function putUUID(UUID $uuid){
		$this->put($uuid->toBinary());
	}

	public function getSlot(){
		$id = $this->getSignedShort();

		if($id <= 0){
			return Item::get(0, 0, 0);
		}

		$cnt = $this->getByte();

		$data = $this->getShort();

		$nbtLen = $this->getLShort();

		$nbt = "";

		if($nbtLen > 0){
			$nbt = $this->get($nbtLen);
		}
		//回移植物品:PE 客户端发回的是替身 id+NBT 标记,还原为 canonical id
		return Item::fromPeWire($id, $data, $cnt, $nbt);
	}

	public function putSlot(Item $item){
		if($item->getId() === 0){
			$this->putShort(0);
			return;
		}

		//回移植物品:PE 0.14 不认识 canonical 内部 id,换替身 id+NBT 标记+显示名
		$sub = $item->getPeSubstitute();
		$this->putShort($sub !== null ? $sub[0] : $item->getId());
		$this->putByte($item->getCount());
		$this->putShort($item->getDamage() === null ? -1 : $item->getDamage());
		$nbt = $item->getPeWireCompoundTag();
		$this->putLShort(strlen($nbt));
		$this->put($nbt);

	}

	/**
	 * Reads a short-prefixed string. The length prefix is an unsigned short,
	 * so $maxLength defaults to its maximum value; callers expecting short
	 * fields (names, messages) may pass a tighter limit.
	 *
	 * @throws \RuntimeException if the declared length exceeds $maxLength
	 *         or the remaining bytes (see get()).
	 */
	public function getString($maxLength = 65535){
		$len = $this->getShort();
		if($len > $maxLength){
			throw new \RuntimeException("String length " . $len . " exceeds limit " . $maxLength . " in BinaryStream");
		}
		return $this->get($len);
	}

	public function putString($v){
		$this->putShort(strlen((string) $v));
		$this->put($v);
	}

	public function feof(){
		return !isset($this->buffer[$this->offset]);
	}
}