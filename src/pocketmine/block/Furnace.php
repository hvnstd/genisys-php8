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


class Furnace extends BurningFurnace{

	protected $id = self::FURNACE;

	/** 营火烹饪队列:"x:y:z" => 熟食物品 id(简化:单槽,30 秒出餐) */
	private static $campfireCooking = [];

	public function getName() : string{
		return BlockCarrier::displayName($this->id, $this->meta) ?? "Furnace";
	}

	public function getLightLevel(){
		return BlockCarrier::isCarrier($this->id, $this->meta) ? 15 : parent::getLightLevel();
	}

	public function place(\pocketmine\item\Item $item, Block $block, Block $target, $face, $fx, $fy, $fz, ?\pocketmine\Player $player = null){
		if(BlockCarrier::isCarrier($this->id, $this->meta)){ //营火:不建熔炉 tile,保 meta
			$this->getLevel()->setBlock($block, $this, true, true);
			return true;
		}
		return parent::place($item, $block, $target, $face, $fx, $fy, $fz, $player);
	}

	public function onActivate(\pocketmine\item\Item $item, ?\pocketmine\Player $player = null){
		if(!BlockCarrier::isCarrier($this->id, $this->meta)){
			return parent::onActivate($item, $player);
		}
		//营火烹饪:手持生食右键放入,30 秒后上方掉出熟食
		static $cookMap = [
			\pocketmine\item\Item::RAW_BEEF => \pocketmine\item\Item::COOKED_BEEF,
			\pocketmine\item\Item::RAW_PORKCHOP => \pocketmine\item\Item::COOKED_PORKCHOP,
			\pocketmine\item\Item::RAW_CHICKEN => \pocketmine\item\Item::COOKED_CHICKEN,
			\pocketmine\item\Item::RAW_RABBIT => \pocketmine\item\Item::COOKED_RABBIT,
			\pocketmine\item\Item::POTATO => \pocketmine\item\Item::BAKED_POTATO,
			\pocketmine\item\Item::RAW_FISH => \pocketmine\item\Item::COOKED_FISH,
		];
		$key = $this->x . ":" . $this->y . ":" . $this->z;
		if(isset($cookMap[$item->getId()]) and !isset(self::$campfireCooking[$key])){
			self::$campfireCooking[$key] = $cookMap[$item->getId()];
			if($player === null or ($player->gamemode & 0x01) === 0){
				$item->count--;
			}
			$this->getLevel()->scheduleUpdate($this, 600);
			return true;
		}
		return false;
	}

	public function onUpdate($type){
		if($type === \pocketmine\level\Level::BLOCK_UPDATE_SCHEDULED and BlockCarrier::isCarrier($this->id, $this->meta)){
			$key = $this->x . ":" . $this->y . ":" . $this->z;
			if(isset(self::$campfireCooking[$key])){
				$cooked = self::$campfireCooking[$key];
				unset(self::$campfireCooking[$key]);
				$this->getLevel()->dropItem($this->add(0.5, 1.2, 0.5), \pocketmine\item\Item::get($cooked, 0, 1));
			}
			return \pocketmine\level\Level::BLOCK_UPDATE_SCHEDULED;
		}
		return false;
	}

	public function getDrops(\pocketmine\item\Item $item) : array {
		if(BlockCarrier::isCarrier($this->id, $this->meta)){
			return [[$this->id, $this->meta, 1]];
		}
		return parent::getDrops($item);
	}
}