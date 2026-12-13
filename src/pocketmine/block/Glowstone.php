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

class Glowstone extends Transparent{

	protected $id = self::GLOWSTONE_BLOCK;

	public function __construct($meta = 0){
		$this->meta = $meta;
	}

	public function getName() : string{
		return BlockCarrier::displayName($this->id, $this->meta) ?? "Glowstone";
	}

	public function onUpdate($type){
		//母岩随机在相邻空气格催生芽,芽逐级长大(简化:不校验朝向面)
		if($type === Level::BLOCK_UPDATE_RANDOM and $this->meta >= 3 and $this->meta <= 6){
			if($this->meta === 3){
				$side = $this->getSide(mt_rand(0, 5));
				if($side->getId() === self::AIR and mt_rand(1, 5) === 1){
					$this->getLevel()->setBlock($side, new Glowstone(4), true);
				}
			}elseif(mt_rand(1, 5) === 1){
				$this->getLevel()->setBlock($this, new Glowstone($this->meta + 1), true);
			}
			return Level::BLOCK_UPDATE_RANDOM;
		}
		return false;
	}

	public function getHardness() {
		return 0.3;
	}

	public function getToolType(){
		return Tool::TYPE_PICKAXE;
	}

	public function getLightLevel(){
		return $this->meta >= 8 ? 0 : 15; //功能方块载体不发光
	}

	public function canBeActivated() : bool{
		return $this->meta >= 8;
	}

	public function onActivate(Item $item, ?\pocketmine\Player $player = null){
		return BlockCarrier::onActivateCarrier($this, $item, $player);
	}

	public function getDrops(Item $item) : array {
		if($this->meta === 7){ //紫水晶簇:掉碎片 canonical 1033,精准采集掉簇本体(与 Java dropFor 一致)
			if($item->getEnchantmentLevel(Enchantment::TYPE_MINING_SILK_TOUCH) > 0){
				return [[$this->id, 7, 1]];
			}
			return [[\pocketmine\item\Item::AMETHYST_SHARD, 0, mt_rand(2, 4)]];
		}
		if(BlockCarrier::isCarrier($this->id, $this->meta)){
			return $this->meta === 3 ? [] : [[$this->id, $this->meta, 1]]; //母岩不可获得
		}
		if($item->getEnchantmentLevel(Enchantment::TYPE_MINING_SILK_TOUCH) > 0){
			return [
				[Item::GLOWSTONE_BLOCK, 0, 1],
			];
		}else{
			$fortunel = $item->getEnchantmentLevel(Enchantment::TYPE_MINING_FORTUNE);
			$fortunel = $fortunel > 3 ? 3 : $fortunel;
			$times = [1,1,2,3,4];
			$time = $times[mt_rand(0, $fortunel + 1)];
			$num = mt_rand(2, 4) * $time;
			$num = $num > 4 ? 4 : $num;
			return [
				[Item::GLOWSTONE_DUST, 0, $num],
			];
		}
	}

	public function onBreak(Item $item){
		BlockCarrier::onBreakCarrier($this); //清理载体内存状态(堆肥/充能/蜂蜜等)
		return $this->getLevel() !== null ? $this->getLevel()->setBlock($this, new Air(), true, true) : false;
	}
}
