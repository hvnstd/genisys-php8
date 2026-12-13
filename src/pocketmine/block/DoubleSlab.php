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
use pocketmine\math\AxisAlignedBB;
use pocketmine\Player;

class DoubleSlab extends Solid{

	protected $id = self::DOUBLE_SLAB;

	public function __construct($meta = 0){
		$this->meta = $meta;
	}

	public function getHardness() {
		return 2;
	}

	public function getToolType(){
		return Tool::TYPE_PICKAXE;
	}

	public function getName() : string{
		if($this->meta === 10 or $this->meta === 11){
			return "Mangrove Slab"; //红树台阶载体 43:10 下半 / 43:11 上半
		}
		if($this->meta === 12){
			return "Double Mangrove Slab";
		}
		static $names = [
			0 => "Stone",
			1 => "Sandstone",
			2 => "Wooden",
			3 => "Cobblestone",
			4 => "Brick",
			5 => "Stone Brick",
			6 => "Quartz",
			7 => "Nether Brick",
		];
		return "Double " . $names[$this->meta & 0x07] . " Slab";
	}

	public function getDrops(Item $item) : array {
		if($this->meta === 10 or $this->meta === 11){
			return [[$this->id, 10, 1]]; //红树单台阶掉 1 个自身
		}
		if($this->meta === 12){
			return [[$this->id, 10, 2]]; //红树双台阶掉 2 个
		}
		if($item->isPickaxe() >= 1){
			return [
				[Item::SLAB, $this->meta & 0x07, 2],
			];
		}else{
			return [];
		}
	}

	protected function recalculateBoundingBox(){
		if($this->meta === 10){
			return new AxisAlignedBB($this->x, $this->y, $this->z, $this->x + 1, $this->y + 0.5, $this->z + 1);
		}
		if($this->meta === 11){
			return new AxisAlignedBB($this->x, $this->y + 0.5, $this->z, $this->x + 1, $this->y + 1, $this->z + 1);
		}
		return parent::recalculateBoundingBox();
	}

	public function place(Item $item, Block $block, Block $target, $face, $fx, $fy, $fz, ?Player $player = null){
		if(($this->meta !== 10 and $this->meta !== 11) or $this->getLevel() === null){
			return parent::place($item, $block, $target, $face, $fx, $fy, $fz, $player);
		}
		//红树台阶单台阶放置特判:叠到已有红树单台阶上合并为双台阶 43:12
		if($block->getId() === self::DOUBLE_SLAB and ($block->getDamage() === 10 or $block->getDamage() === 11)){
			return $this->getLevel()->setBlock($block, Block::get(self::DOUBLE_SLAB, 12), true, true);
		}
		if($face === 1 and $target->getId() === self::DOUBLE_SLAB and $target->getDamage() === 10){
			return $this->getLevel()->setBlock($target, Block::get(self::DOUBLE_SLAB, 12), true, true);
		}
		if($face === 0 and $target->getId() === self::DOUBLE_SLAB and $target->getDamage() === 11){
			return $this->getLevel()->setBlock($target, Block::get(self::DOUBLE_SLAB, 12), true, true);
		}
		$this->meta = ($face === 0 or ($face !== 1 and $fy > 0.5)) ? 11 : 10;
		return $this->getLevel()->setBlock($block, $this, true, true);
	}
}
