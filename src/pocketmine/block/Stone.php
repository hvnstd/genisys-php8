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
use pocketmine\item\enchantment\enchantment;

class Stone extends Solid{
	const NORMAL = 0;
	const GRANITE = 1;
	const POLISHED_GRANITE = 2;
	const DIORITE = 3;
	const POLISHED_DIORITE = 4;
	const ANDESITE = 5;
	const POLISHED_ANDESITE = 6;

	protected $id = self::STONE;

	public function __construct($meta = 0){
		$this->meta = $meta;

	}

	public function getHardness() {
		return BlockCarrier::hardness($this->id, $this->meta) ?? 1.5; //meta7-15 深板岩系载体
	}

	public function getToolType(){
		return Tool::TYPE_PICKAXE;
	}

	public function getName() : string{
		$carrier = BlockCarrier::displayName($this->id, $this->meta);
		if($carrier !== null){
			return $carrier;
		}
		static $names = [
			self::NORMAL => "Stone",
			self::GRANITE => "Granite",
			self::POLISHED_GRANITE => "Polished Granite",
			self::DIORITE => "Diorite",
			self::POLISHED_DIORITE => "Polished Diorite",
			self::ANDESITE => "Andesite",
			self::POLISHED_ANDESITE => "Polished Andesite",
			7 => "Unknown Stone",
		];
		return $names[$this->meta & 0x07];
	}

	public function getDrops(Item $item) : array {
		if(BlockCarrier::isCarrier($this->id, $this->meta)){
			//载体:强化深板岩(meta15)无掉落;深板岩(meta7)无精准掉圆石深板岩;其余走 carrierDrops
			if($this->meta === 15){
				return [];
			}
			if($item->isPickaxe() < Tool::TIER_WOODEN){
				return [];
			}
			if($this->meta === 7){
				return $item->getEnchantmentLevel(Enchantment::TYPE_MINING_SILK_TOUCH) > 0
					? [[Item::STONE, 7, 1]] : [[Item::STONE, 8, 1]]; //精准掉深板岩本体
			}
			return BlockCarrier::carrierDrops($this) ?? [[Item::STONE, $this->meta, 1]];
		}
		if($item->isPickaxe() >= Tool::TIER_WOODEN){
			if($item->getEnchantmentLevel(Enchantment::TYPE_MINING_SILK_TOUCH) > 0 and $this->getDamage() === 0){
				return [
					[Item::STONE, 0, 1],
				];
			}
			return [
				[$this->getDamage() === 0 ? Item::COBBLESTONE : Item::STONE, $this->getDamage(), 1],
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
			BlockCarrier::tryOxidize($this);
		}
	}

	public function onBreak(Item $item){
		BlockCarrier::onBreakCarrier($this); //清理载体内存状态(堆肥/充能/蜂蜜等)
		return $this->getLevel() !== null ? $this->getLevel()->setBlock($this, new Air(), true, true) : false;
	}
}
