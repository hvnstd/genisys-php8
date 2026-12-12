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

class Bricks extends Solid{

	protected $id = self::BRICKS_BLOCK;

	public function __construct($meta = 0){
		$this->meta = $meta; //meta 1 为黑色混凝土载体,见 BlockCarrier

	}

	public function getHardness() {
		return BlockCarrier::hardness($this->id, $this->meta) ?? (BlockCarrier::isCarrier($this->id, $this->meta) ? 1.8 : 2); //黑混凝土1.8/泥砖1.5
	}

	public function getResistance(){
		return 30;
	}

	public function getToolType(){
		return Tool::TYPE_PICKAXE;
	}

	public function getName() : string{
		return BlockCarrier::displayName($this->id, $this->meta) ?? "Bricks";
	}

	public function getDrops(Item $item) : array {
		if($item->isPickaxe() >= 1){
			return [
				[Item::BRICKS_BLOCK, $this->meta, 1],
			];
		}else{
			return [];
		}
	}
}