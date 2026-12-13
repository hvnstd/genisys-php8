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
use pocketmine\Player;

class Dirt extends Solid{

	protected $id = self::DIRT;

	public function __construct($meta = 0){
		$this->meta = $meta; //meta3 泥巴/4 泥坯/5 苔藓块载体,见 BlockCarrier
	}

	public function canBeActivated() : bool {
		return true;
	}

	public function getHardness() {
		return BlockCarrier::hardness($this->id, $this->meta) ?? 0.5;
	}

	public function getToolType(){
		if($this->meta === 4){
			return Tool::TYPE_PICKAXE; //泥坯
		}
		if($this->meta === 5){
			return Tool::TYPE_HOE; //苔藓块
		}
		return Tool::TYPE_SHOVEL;
	}

	public function getName() : string{
		$carrier = BlockCarrier::displayName($this->id, $this->meta);
		if($carrier !== null){
			return $carrier;
		}
		return [0 => "Dirt", 1 => "Coarse Dirt", 2 => "Podzol"][$this->meta & 0x03] ?? "Dirt";
	}

	public function getDrops(Item $item) : array {
		return BlockCarrier::carrierDrops($this) ?? [[$this->id, $this->meta & 0x03, 1]];
	}

	public function onActivate(Item $item, ?Player $player = null){
		if(BlockCarrier::onActivateCarrier($this, $item, $player)){
			return true;
		}
		if($item->isHoe() and $this->meta === 0){ //载体/粗土/灰化土不耕地
			$item->useOn($this, 2);
			$this->getLevel()->setBlock($this, Block::get(Item::FARMLAND, 0), true);

			return true;
		}

		return false;
	}

	public function onUpdate($type){
		if($type === \pocketmine\level\Level::BLOCK_UPDATE_RANDOM){
			BlockCarrier::tryOxidize($this);
		}
	}

	public function onBreak(Item $item){
		BlockCarrier::onBreakCarrier($this); //清理载体内存状态(堆肥/充能/蜂蜜等)
		return $this->getLevel() !== null ? $this->getLevel()->setBlock($this, new Air(), true, true) : false;
	}
}
