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

namespace raklib\protocol;

#ifndef COMPILE
use raklib\Binary;
#endif

#include <rules/RakLibPacket.h>

class EncapsulatedPacket{

    public $reliability;
    public $hasSplit = false;
    public $length = 0;
    public $messageIndex = null;
    public $orderIndex = null;
    public $orderChannel = null;
    public $splitCount = null;
    public $splitID = null;
    public $splitIndex = null;
    public $buffer;
    public $needACK = false;
    public $identifierACK = null;

    /**
     * @param string $binary
     * @param bool   $internal
     * @param int    &$offset
     *
     * @return EncapsulatedPacket
     */
    public static function fromBinary($binary, $internal = false, &$offset = null){
        return self::fromBinaryAt($binary, 0, $internal, $offset);
    }

    /**
     * 从 $binary 的 $start 偏移处解析一个封装包,$offset 返回消费字节数。
     * DataPacket::decode 用此免去逐子包 substr 拷贝剩余缓冲(子包越多拷贝越平方)。
     */
    public static function fromBinaryAt($binary, $start, $internal = false, &$offset = null){

	    $packet = new EncapsulatedPacket();
        $binary = (string) $binary;
        $total = strlen($binary);
        if($start >= $total){
            $packet->reliability = 0;
            $packet->buffer = "";
            $offset = 0;
            return $packet;
        }
        $base = $start;

        $flags = ord($binary[$base]);
        $packet->reliability = $reliability = ($flags & 0b11100000) >> 5;
        $packet->hasSplit = $hasSplit = ($flags & 0b00010000) > 0;
        if($internal){
            $length = Binary::readInt(substr($binary, $base + 1, 4));
            $packet->identifierACK = Binary::readInt(substr($binary, $base + 5, 4));
            $offset = 9;
        }else{
            $length = (int) ceil(Binary::readShort(substr($binary, $base + 1, 2)) / 8);
            $offset = 3;
	        $packet->identifierACK = null;
        }


        /*
         * From http://www.jenkinssoftware.com/raknet/manual/reliabilitytypes.html
         *
         * Default: 0b010 (2) or 0b011 (3)
         *
         * 0: UNRELIABLE
         * 1: UNRELIABLE_SEQUENCED
         * 2: RELIABLE
         * 3: RELIABLE_ORDERED
         * 4: RELIABLE_SEQUENCED
         * 5: UNRELIABLE_WITH_ACK_RECEIPT
         * 6: RELIABLE_WITH_ACK_RECEIPT
         * 7: RELIABLE_ORDERED_WITH_ACK_RECEIPT
         */

		if($reliability > 0){
			if($reliability >= 2 and $reliability !== 5){
				$packet->messageIndex = Binary::readLTriad(substr($binary, $base + $offset, 3));
				$offset += 3;
			}

			if($reliability <= 4 and $reliability !== 2){
				$packet->orderIndex = Binary::readLTriad(substr($binary, $base + $offset, 3));
				$offset += 3;
				$packet->orderChannel = $base + $offset < strlen($binary) ? ord($binary[$base + $offset]) : 0;
				++$offset; //截断包越界读旧代码 warning+ValueError 刷日志
			}
		}

        if($hasSplit){
            $packet->splitCount = Binary::readInt(substr($binary, $base + $offset, 4));
            $offset += 4;
            $packet->splitID = Binary::readShort(substr($binary, $base + $offset, 2));
            $offset += 2;
            $packet->splitIndex = Binary::readInt(substr($binary, $base + $offset, 4));
            $offset += 4;
        }

        //声明长度可大于实际剩余(截断/畸形包):钳制到实际字节,offset 不越过包尾
        $length = max(0, min($length, $total - $base - $offset));
        $packet->buffer = $length > 0 ? substr($binary, $base + $offset, $length) : "";
        $packet->length = $length;
        $offset += $length;

        return $packet;
    }

    public function getTotalLength(){
        return 3 + strlen($this->buffer) + ($this->messageIndex !== null ? 3 : 0) + ($this->orderIndex !== null ? 4 : 0) + ($this->hasSplit ? 10 : 0);
    }

    /**
     * @param bool $internal
     *
     * @return string
     */
    public function toBinary($internal = false){
        return
			chr(($this->reliability << 5) | ($this->hasSplit ? 0b00010000 : 0)) .
			($internal ? Binary::writeInt(strlen($this->buffer)) . Binary::writeInt($this->identifierACK) : Binary::writeShort(strlen($this->buffer) << 3)) .
			($this->reliability > 0 ?
				(($this->reliability >= 2 and $this->reliability !== 5) ? Binary::writeLTriad($this->messageIndex) : "") .
				(($this->reliability <= 4 and $this->reliability !== 2) ? Binary::writeLTriad($this->orderIndex) . chr($this->orderChannel) : "")
				: ""
			) .
			($this->hasSplit ? Binary::writeInt($this->splitCount) . Binary::writeShort($this->splitID) . Binary::writeInt($this->splitIndex) : "")
			. $this->buffer;
    }

    public function __toString(){
        return $this->toBinary();
    }
}
