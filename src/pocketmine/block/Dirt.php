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
		$this->meta = $meta; //meta 3-15 为铜/木桶等载体,见 BlockCarrier
	}

	public function canBeActivated() : bool {
		return true;
	}

	public function getHardness() {
		return 0.5;
	}

	public function getToolType(){
		return Tool::TYPE_SHOVEL;
	}

	public function getName() : string{
		return BlockCarrier::displayName($this->id, $this->meta) ?? "Dirt";
	}

	public function getDrops(Item $item) : array {
		return BlockCarrier::carrierDrops($this) ?? [[$this->id, 0, 1]];
	}

	public function onActivate(Item $item, ?Player $player = null){
		if(BlockCarrier::onActivateCarrier($this, $item, $player)){
			return true;
		}
		if($item->isHoe() and !BlockCarrier::isCarrier($this->id, $this->meta)){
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
}
