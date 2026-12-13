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

class Netherrack extends Solid{

	protected $id = self::NETHERRACK;

	public function __construct($meta = 0){
		$this->meta = $meta;
	}

	public function getName() : string{
		return BlockCarrier::displayName($this->id, $this->meta) ?? "Netherrack";
	}

	public function onEntityCollide(\pocketmine\entity\Entity $entity){
		if($this->meta === 5 and $entity instanceof \pocketmine\entity\Living){ //岩浆块站立伤害
			$ev = new \pocketmine\event\entity\EntityDamageByBlockEvent($this, $entity, \pocketmine\event\entity\EntityDamageEvent::CAUSE_CONTACT, 1);
			$entity->attack($ev);
		}
	}

	public function getHardness() {
		return 0.4;
	}

	public function getResistance(){
		return 2;
	}

	public function getToolType(){
		return Tool::TYPE_PICKAXE;
	}

	public function canBeActivated() : bool{
		return BlockCarrier::isCarrier($this->id, $this->meta);
	}

	public function onActivate(Item $item, ?\pocketmine\Player $player = null){
		return BlockCarrier::onActivateCarrier($this, $item, $player);
	}

	public function onUpdate($type){
		if($type === \pocketmine\level\Level::BLOCK_UPDATE_RANDOM){
			BlockCarrier::tryOxidize($this); //铜载体随机氧化
		}
		return true;
	}

	public function getDrops(Item $item) : array {
		if($this->meta >= 7){ //铜载体
			return $item->isPickaxe() >= 1 ? (BlockCarrier::carrierDrops($this) ?? []) : [];
		}
		if($item->isPickaxe() >= 1){
			return [
				[Item::NETHERRACK, $this->meta === 1 || $this->meta === 2 ? 0 : $this->meta, 1], //菌岩掉下界岩
			];
		}else{
			return [];
		}
	}

	public function onBreak(Item $item){
		BlockCarrier::onBreakCarrier($this); //清理载体内存状态(堆肥/充能/蜂蜜等)
		return $this->getLevel() !== null ? $this->getLevel()->setBlock($this, new Air(), true, true) : false;
	}
}
