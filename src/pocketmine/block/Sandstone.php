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

use pocketmine\item\Item;
use pocketmine\item\Tool;

class Sandstone extends Solid{
	
	const NORMAL = 0;
	const CHISELED = 1;
	const SMOOTH = 2;

	protected $id = self::SANDSTONE;

	public function __construct($meta = 0){
		$this->meta = $meta;
	}

	public function getHardness() {
		return 0.8;
	}

	public function getName() : string{
		$carrier = BlockCarrier::displayName($this->id, $this->meta);
		if($carrier !== null){
			return $carrier; //meta 3-10 为功能方块载体
		}
		static $names = [
			0 => "Sandstone",
			1 => "Chiseled Sandstone",
			2 => "Smooth Sandstone",
			3 => "",
		];
		return $names[$this->meta & 0x03];
	}

	public function getToolType(){
		return Tool::TYPE_PICKAXE;
	}

	public function getDrops(Item $item) : array {
		$carrier = BlockCarrier::carrierDrops($this);
		if($carrier !== null){
			return $carrier;
		}
		if($item->isPickaxe() >= 1){
			return [
				[$this->id, $this->meta & 0x03, 1],
			];
		}else{
			return [];
		}
	}


	public function canBeActivated() : bool{
		return BlockCarrier::isCarrier($this->id, $this->meta);
	}

	public function onActivate(Item $item, ?\pocketmine\Player $player = null){
		return BlockCarrier::onActivateCarrier($this, $item, $player);
	}

	public function onUpdate($type){
		if($type === \pocketmine\level\Level::BLOCK_UPDATE_RANDOM){
			BlockCarrier::tickHoney($this); //蜂箱/蜂巢蜂蜜等级生长 0-5
		}
		return true;
	}

	public function onBreak(Item $item){
		BlockCarrier::onBreakCarrier($this); //清理载体内存状态(堆肥/充能/蜂蜜等)
		return $this->getLevel() !== null ? $this->getLevel()->setBlock($this, new Air(), true, true) : false;
	}
}
