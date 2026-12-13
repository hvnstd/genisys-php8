<?php

/*
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author iTX Technologies
 * @link https://mcper.cn
 *
 */

namespace pocketmine\block;

use pocketmine\item\Item;
use pocketmine\item\Tool;
use pocketmine\level\Level;
use pocketmine\math\Vector3;
use pocketmine\Player;

/**
 * 观察者(218,PE 1.1+ id,0.14 客户端可能不认识,真机探活)。
 * meta:低 3 位观察方向(0下 1上 2北 3南 4西 5东),0x8 = 输出脉冲中。
 * 前方方块 id/meta 变化 → 2 tick 后输出 15,持续 2 tick(原版时序)。
 * 输出在背面。
 */
class Observer extends RedstoneSource{

	protected $id = self::OBSERVER;

	/** @var array hash => "id:meta" 上次观察到的前方状态 */
	private static $lastSeen = [];

	public function __construct($meta = 0){
		$this->meta = $meta;
	}

	public function getName() : string{
		return "Observer";
	}

	public function getHardness(){
		return 3;
	}

	public function getToolType(){
		return Tool::TYPE_PICKAXE;
	}

	public function getFacing() : int{
		$f = $this->meta & 0x7;
		return $f <= 5 ? $f : Vector3::SIDE_NORTH;
	}

	public function isPulsing() : bool{
		return ($this->meta & 0x8) !== 0;
	}

	public function getStrength(){
		return $this->isPulsing() ? 15 : 0;
	}

	public function isActivated(?Block $from = null){
		if(!$this->isPulsing()){
			return false;
		}
		if($from === null){
			return true;
		}
		return $from->equals($this->getSide(Vector3::getOppositeSide($this->getFacing())));
	}

	public function activate(array $ignore = []){
		if($this->canCalc() and $this->isPulsing()){
			$this->activateBlock($this->getSide(Vector3::getOppositeSide($this->getFacing())));
		}
	}

	public function deactivate(array $ignore = []){
		if($this->canCalc()){
			$this->deactivateBlock($this->getSide(Vector3::getOppositeSide($this->getFacing())));
		}
	}

	public function place(Item $item, Block $block, Block $target, $face, $fx, $fy, $fz, ?Player $player = null){
		//观察面朝向玩家(背面朝玩家看的方向,与原版一致)
		if($player instanceof Player){
			$pitch = $player->getPitch();
			if(abs($pitch) >= 45){
				$this->meta = $pitch < 0 ? Vector3::SIDE_DOWN : Vector3::SIDE_UP;
			}else{
				$this->meta = [Vector3::SIDE_NORTH, Vector3::SIDE_EAST, Vector3::SIDE_SOUTH, Vector3::SIDE_WEST][$player->getDirection() & 3];
			}
		}
		if($this->getLevel() === null){
			return false;
		}
		$this->getLevel()->setBlock($block, $this, true, true);
		self::$lastSeen[$this->hash()] = $this->frontState();
		return true;
	}

	public function onBreak(Item $item){
		unset(self::$lastSeen[$this->hash()]);
		if($this->getLevel() === null){
			return false;
		}
		//清理脉冲 tempData:不清则同坐标新观察者会继承旧的 on/off 调度状态
		$this->getLevel()->setBlockTempData($this, null);
		$wasPulsing = $this->isPulsing();
		$back = $this->getSide(Vector3::getOppositeSide($this->getFacing()));
		$this->getLevel()->setBlock($this, new Air(), true, true);
		if($wasPulsing){
			if($back->getId() === self::REDSTONE_WIRE){
				$back->calcSignal(0, RedstoneWire::OFF);
			}else{
				$this->deactivateBlockWithoutWire($back);
			}
		}
		return true;
	}

	public function getDrops(Item $item) : array{
		return [[$this->id, 0, 1]];
	}

	private function hash() : string{
		$levelId = $this->getLevel() !== null ? $this->getLevel()->getId() : -1;
		return $levelId . ":" . Level::blockHash((int) $this->x, (int) $this->y, (int) $this->z);
	}

	private function frontState() : string{
		$front = $this->getSide($this->getFacing());
		return $front->getId() . ":" . ($front->getDamage() & 0xf);
	}

	public function onUpdate($type){
		if($this->getLevel() === null){
			return false;
		}
		if($type === Level::BLOCK_UPDATE_SCHEDULED){
			$temp = $this->getLevel()->getBlockTempData($this);
			if($temp === "observer_on"){
				$this->setPulse(true);
				$this->getLevel()->setBlockTempData($this, "observer_off");
				$this->getLevel()->scheduleUpdate($this, 2);
			}elseif($temp === "observer_off"){
				$this->setPulse(false);
				$this->getLevel()->setBlockTempData($this, null);
			}
			return Level::BLOCK_UPDATE_SCHEDULED;
		}
		if($type === Level::BLOCK_UPDATE_NORMAL and $this->canCalc()){
			if($this->isPulsing() and empty($this->getLevel()->getBlockTempData($this))){ //getBlockTempData 缺失返回 0 不是 null,=== null 恒假会让脉冲卡死恒输出
				//脉冲中卸载/重启:关断调度丢失,补排防恒输出15卡死
				$this->getLevel()->setBlockTempData($this, "observer_off");
				$this->getLevel()->scheduleUpdate($this, 2);
			}
			$state = $this->frontState();
			$hash = $this->hash();
			if(!isset(self::$lastSeen[$hash])){
				self::$lastSeen[$hash] = $state;
				return true;
			}
			if(self::$lastSeen[$hash] !== $state){
				self::$lastSeen[$hash] = $state;
				if(!$this->isPulsing()){
					$this->getLevel()->setBlockTempData($this, "observer_on");
					$this->getLevel()->scheduleUpdate($this, 2);
				}
			}
		}
		return true;
	}

	private function setPulse(bool $on){
		if($this->getLevel() === null){
			return;
		}
		$this->meta = ($this->meta & 0x7) | ($on ? 0x8 : 0);
		$this->getLevel()->setBlock($this, $this, true, false);
		$back = $this->getSide(Vector3::getOppositeSide($this->getFacing()));
		if($back->getId() === self::REDSTONE_WIRE){
			/** @var RedstoneWire $back */
			if($on){
				$back->calcSignal(15, RedstoneWire::ON);
			}else{
				$back->calcSignal(0, RedstoneWire::OFF);
			}
		}elseif($on){
			$this->activateBlockWithoutWire($back);
		}else{
			$this->deactivateBlockWithoutWire($back);
		}
		$this->getLevel()->updateAround($this);
	}
}
