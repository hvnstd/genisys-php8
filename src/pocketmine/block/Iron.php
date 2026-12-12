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

class Iron extends Solid{

	/**
	 * 载体约定(回移植):meta 1 = 下界合金块(netherite_block)。
	 * PE 0.14 客户端借铁块 id 42 的空闲 meta 1 渲染(铁块 meta 恒为 0);
	 * Java 端由 JavaBlockMap::META[42] 翻译成真身 netherite_block。
	 */
	const META_NETHERITE_BLOCK = 1;

	protected $id = self::IRON_BLOCK;

	public function __construct($meta = 0){
		$this->meta = $meta;
	}

	public function isNetheriteBlock() : bool{
		return $this->meta === self::META_NETHERITE_BLOCK;
	}

	public function getName() : string{
		return $this->isNetheriteBlock() ? "Block of Netherite" : "Iron Block";
	}

	public function getToolType(){
		return Tool::TYPE_PICKAXE;
	}

	public function getHardness() {
		//原版下界合金块硬度 50,铁块 5
		return $this->isNetheriteBlock() ? 50 : 5;
	}

	public function getResistance(){
		//原版下界合金块爆炸抗性 1200;铁块沿用默认(硬度*5)
		return $this->isNetheriteBlock() ? 1200 : parent::getResistance();
	}

	public function getDrops(Item $item) : array {
		//原版下界合金块需钻石镐以上,铁块石镐以上
		$minTier = $this->isNetheriteBlock() ? Tool::TIER_DIAMOND : Tool::TIER_STONE;
		if($item->isPickaxe() >= $minTier){
			return [
				[Item::IRON_BLOCK, $this->isNetheriteBlock() ? self::META_NETHERITE_BLOCK : 0, 1],
			];
		}else{
			return [];
		}
	}
}