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
use pocketmine\level\Level;
use pocketmine\math\Vector3;
use pocketmine\Player;

class Bricks extends Solid{

	protected $id = self::BRICKS_BLOCK;

	public function __construct($meta = 0){
		$this->meta = $meta; //meta 1 为黑色混凝土载体,见 BlockCarrier

	}

	public function getHardness() {
		if($this->isTarget()){
			return 0.5; //标靶
		}
		return BlockCarrier::hardness($this->id, $this->meta) ?? (BlockCarrier::isCarrier($this->id, $this->meta) ? 1.8 : 2); //黑混凝土1.8/泥砖1.5
	}

	//--- 标靶载体(meta 2):弹射物命中输出红石,强度按命中精度 1-15 ---
	/** @var array hash => [strength, expiryTick] */
	private static $targetPower = [];

	public function isTarget() : bool{
		return ($this->meta & 0xf) === 2;
	}

	public static function targetStrength(Block $block) : int{
		if($block->getId() !== self::BRICKS_BLOCK or ($block->getDamage() & 0xf) !== 2 or $block->getLevel() === null){
			return 0;
		}
		$key = $block->getLevel()->getId() . ":" . Level::blockHash((int) $block->x, (int) $block->y, (int) $block->z);
		$entry = self::$targetPower[$key] ?? null;
		if($entry === null or $block->getLevel()->getServer()->getTick() >= $entry[1]){
			return 0;
		}
		return $entry[0];
	}

	/** 弹射物命中:durationTicks 箭 20 / 其他 8(原版) */
	public function onProjectileHit(int $strength, int $durationTicks){
		if(!$this->isTarget() or $this->getLevel() === null){
			return;
		}
		$old = self::targetStrength($this);
		$key = $this->getLevel()->getId() . ":" . Level::blockHash((int) $this->x, (int) $this->y, (int) $this->z);
		self::$targetPower[$key] = [max(1, min(15, $strength)), $this->getLevel()->getServer()->getTick() + $durationTicks];
		$this->getLevel()->scheduleUpdate($this, $durationTicks);
		$this->notifyNeighbors($old);
	}

	public function onUpdate($type){
		if($type === Level::BLOCK_UPDATE_SCHEDULED and $this->isTarget()){
			if(self::targetStrength($this) === 0){
				$key = $this->getLevel()->getId() . ":" . Level::blockHash((int) $this->x, (int) $this->y, (int) $this->z);
				$old = self::$targetPower[$key][0] ?? 0;
				unset(self::$targetPower[$key]);
				$this->notifyNeighbors($old);
			}else{
				//重击刷新了到期时间但旧调度先到:按剩余重排,防恒通电
				$key = $this->getLevel()->getId() . ":" . Level::blockHash((int) $this->x, (int) $this->y, (int) $this->z);
				$remain = (self::$targetPower[$key][1] ?? 0) - $this->getLevel()->getServer()->getTick();
				$this->getLevel()->scheduleUpdate($this, max(1, $remain));
			}
		}
		if(FunctionalBlocks::isFunctional($this->id, $this->meta)){
			FunctionalBlocks::onUpdate($this);
		}
		return true;
	}

	/**
	 * 标靶功率变化通知全套邻居:红石线(强度下降先 OFF 再 ON,线 ON 只升不降)、
	 * 门/活板门/栅栏门/TNT/红石灯/发射器/投掷器/中继器(经 powerNeighbor)、
	 * 活塞/漏斗/比较器(经 notifyRedstone 在 powerNeighbor 内)。
	 */
	private function notifyNeighbors($oldStrength = 0){
		if($this->getLevel() === null){
			return;
		}
		$strength = self::targetStrength($this);
		foreach([Vector3::SIDE_DOWN, Vector3::SIDE_UP, Vector3::SIDE_NORTH, Vector3::SIDE_SOUTH, Vector3::SIDE_WEST, Vector3::SIDE_EAST] as $side){
			$neighbor = $this->getSide($side);
			if($neighbor->getId() === self::REDSTONE_WIRE){
				/** @var RedstoneWire $neighbor */
				if($strength < $oldStrength){
					$neighbor->calcSignal(0, RedstoneWire::OFF); //下降先清线再灌新强度
				}
				if($strength > 0){
					$neighbor->calcSignal($strength, RedstoneWire::ON);
				}elseif($strength >= $oldStrength){
					$neighbor->calcSignal(0, RedstoneWire::OFF);
				}
			}elseif($strength > 0){
				RedstoneSource::powerNeighbor($this, $neighbor, true);
			}else{
				RedstoneSource::powerNeighbor($this, $neighbor, false);
			}
		}
		$this->getLevel()->updateAround($this);
	}

	public function onBreak(Item $item){
		if($this->getLevel() === null){
			return false;
		}
		if($this->isTarget()){
			//破坏清表 + 通知邻居关断,不留幽灵电源
			$key = $this->getLevel()->getId() . ":" . Level::blockHash((int) $this->x, (int) $this->y, (int) $this->z);
			$old = self::$targetPower[$key][0] ?? 0;
			unset(self::$targetPower[$key]);
			$this->getLevel()->setBlock($this, new Air(), true, true);
			if($old > 0){
				$this->notifyNeighbors($old);
			}
			return true;
		}
		if(FunctionalBlocks::isFunctional($this->id, $this->meta)){
			FunctionalBlocks::onBreak($this); //清状态+掉落讲台书/唱片
		}
		BlockCarrier::onBreakCarrier($this);
		return $this->getLevel()->setBlock($this, new Air(), true, true);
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

	public function canBeActivated() : bool{
		return FunctionalBlocks::isFunctional($this->id, $this->meta);
	}

	public function onActivate(Item $item, ?Player $player = null){
		return FunctionalBlocks::activate($this, $item, $player);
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