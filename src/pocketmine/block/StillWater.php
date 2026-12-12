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

namespace pocketmine\block;

use pocketmine\level\Level;

class StillWater extends Water{

	protected $id = self::STILL_WATER;

	public function onUpdate($type){
		if($type == Level::BLOCK_UPDATE_NORMAL){
			//静止液体被扰动时转为流动 id 再调度,否则 SCHEDULED 被吞永不流动
			$this->getLevel()->setBlock($this, Block::get(self::WATER, $this->getDamage()), true);
			$this->getLevel()->scheduleUpdate($this, $this->tickRate());
		}
	}

	public function getName() : string{
		return "Still Water";
	}
}