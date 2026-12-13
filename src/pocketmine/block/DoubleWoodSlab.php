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

class DoubleWoodSlab extends Solid{

	protected $id = self::DOUBLE_WOOD_SLAB;

	public function __construct($meta = 0){
		$this->meta = $meta;
	}

	public function getHardness() {
		return 2;
	}

	public function getToolType(){
		return Tool::TYPE_AXE;
	}

	public function getName() : string{
		static $names = [
			0 => "Oak",
			1 => "Spruce",
			2 => "Birch",
			3 => "Jungle",
			4 => "Acacia",
			5 => "Dark Oak",
			6 => "",
			7 => ""
		];
		if($this->meta === 6){
			return "Double Mud Brick Slab"; //泥砖双台阶
		}
		if(($this->meta & 0x07) === 7){
			return "Mud Brick Slab"; //泥砖台阶载体 157:7 下半 / 157:15 上半
		}
		return "Double " . $names[$this->meta & 0x07] . " Wooden Slab";
	}

	public function getDrops(Item $item) : array {
		//泥砖台阶载体特判:形状载体 isCarrier 查不到,旧逻辑掉 2 个诡异台阶(158:7)复制变形
		if(($this->meta & 0x07) === 7){
			return [[$this->id, 7, 1]]; //单台阶掉 1 个自身
		}
		if($this->meta === 6){
			return [[$this->id, 7, 2]]; //双台阶掉 2 个泥砖台阶
		}
		return [
			[Item::WOOD_SLAB, $this->meta & 0x07, 2],
		];
	}

	protected function recalculateBoundingBox(){
		if($this->meta === 7){
			return new AxisAlignedBB($this->x, $this->y, $this->z, $this->x + 1, $this->y + 0.5, $this->z + 1);
		}
		if($this->meta === 15){
			return new AxisAlignedBB($this->x, $this->y + 0.5, $this->z, $this->x + 1, $this->y + 1, $this->z + 1);
		}
		return parent::recalculateBoundingBox();
	}

	public function place(Item $item, Block $block, Block $target, $face, $fx, $fy, $fz, ?Player $player = null){
		if(($this->meta & 0x07) !== 7 or $this->getLevel() === null){
			return parent::place($item, $block, $target, $face, $fx, $fy, $fz, $player);
		}
		//泥砖台阶单台阶放置特判(无空闲单台阶载体位,借双台阶 id 编码上下半):
		//叠到已有泥砖单台阶上合并为双台阶 157:6,不再整块放置/复制
		if($block->getId() === self::DOUBLE_WOOD_SLAB and ($block->getDamage() === 7 or $block->getDamage() === 15)){
			return $this->getLevel()->setBlock($block, Block::get(self::DOUBLE_WOOD_SLAB, 6), true, true);
		}
		if($face === 1 and $target->getId() === self::DOUBLE_WOOD_SLAB and $target->getDamage() === 7){
			return $this->getLevel()->setBlock($target, Block::get(self::DOUBLE_WOOD_SLAB, 6), true, true);
		}
		if($face === 0 and $target->getId() === self::DOUBLE_WOOD_SLAB and $target->getDamage() === 15){
			return $this->getLevel()->setBlock($target, Block::get(self::DOUBLE_WOOD_SLAB, 6), true, true);
		}
		$this->meta = ($face === 0 or ($face !== 1 and $fy > 0.5)) ? 15 : 7;
		return $this->getLevel()->setBlock($block, $this, true, true);
	}
}
