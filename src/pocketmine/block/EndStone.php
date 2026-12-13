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

class EndStone extends Solid{

	protected $id = self::END_STONE;

	public function __construct($meta = 0){
		$this->meta = $meta; //meta 1 为龙蛋载体,见 BlockCarrier
	}

	public function getName() : string{
		return BlockCarrier::displayName($this->id, $this->meta) ?? "End Stone";
	}

	public function getToolType(){
		return Tool::TYPE_PICKAXE;
	}

	public function getHardness() {
		return 3;
	}

	public function canBeActivated() : bool{
		return BlockCarrier::isCarrier($this->id, $this->meta);
	}

	public function onActivate(Item $item, ?\pocketmine\Player $player = null){
		return BlockCarrier::onActivateCarrier($this, $item, $player);
	}

	public function getDrops(Item $item) : array {
		if($this->meta >= 1){ //龙蛋/粗矿块/木桶载体
			return BlockCarrier::carrierDrops($this) ?? [[$this->id, $this->meta, 1]];
		}
		return [[$this->id, 0, 1]];
	}

	public function onBreak(Item $item){
		BlockCarrier::onBreakCarrier($this); //清理载体内存状态(堆肥/充能/蜂蜜等)
		return $this->getLevel() !== null ? $this->getLevel()->setBlock($this, new Air(), true, true) : false;
	}
}
