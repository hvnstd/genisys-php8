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
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use pocketmine\Player;

/**
 * 活塞(33)/粘性活塞(29)。
 * meta:低 3 位朝向(0下 1上 2北 3南 4西 5东,与 Vector3::SIDE_* 一致),
 * 0x8 = 已伸出。伸出时前方一格是活塞头(34,meta=朝向|粘性?0x8:0)。
 * 时序与中继器对齐:收到功率变化后 scheduleUpdate 2 tick 再动作。
 * 推动为瞬时移位(无 moving block 实体),上限 12 格。
 */
class Piston extends Solid{

	protected $id = self::PISTON;

	const MAX_PUSH = 12;

	/** 不可推动:基岩/黑曜石类/传送门/末地框架/活塞头/伸出的活塞 */
	const IMMOVABLE = [
		self::BEDROCK => true, self::OBSIDIAN => true, self::GLOWING_OBSIDIAN => true,
		self::PORTAL => true, self::END_PORTAL_FRAME => true, self::PISTON_HEAD => true,
		self::MONSTER_SPAWNER => true, self::ENCHANTING_TABLE => true,
		self::ANVIL => true, self::CAKE_BLOCK => true,
	];

	/** 推动时直接破坏掉落(脆弱方块) */
	const BREAKABLE = [
		self::TORCH => true, self::REDSTONE_TORCH => true, self::UNLIT_REDSTONE_TORCH => true,
		self::REDSTONE_WIRE => true, self::LEVER => true, self::STONE_BUTTON => true,
		self::WOODEN_BUTTON => true, self::SAPLING => true, self::TALL_GRASS => true,
		self::DEAD_BUSH => true, self::DANDELION => true, self::RED_FLOWER => true,
		self::BROWN_MUSHROOM => true, self::RED_MUSHROOM => true, self::SNOW_LAYER => true,
		self::CARPET => true, self::TRIPWIRE => true, self::VINE => true,
		self::WATER_LILY => true, self::COCOA_BLOCK => true, self::FLOWER_POT_BLOCK => true,
		self::SKULL_BLOCK => true, self::ITEM_FRAME_BLOCK => true,
		self::UNPOWERED_REPEATER => true, self::POWERED_REPEATER => true,
		self::UNPOWERED_COMPARATOR => true, self::POWERED_COMPARATOR => true,
		self::WHEAT_BLOCK => true, self::CARROT_BLOCK => true, self::POTATO_BLOCK => true,
		self::BEETROOT_BLOCK => true, self::NETHER_WART_BLOCK => true,
		self::PUMPKIN_STEM => true, self::MELON_STEM => true, self::SUGARCANE_BLOCK => true,
		self::CACTUS => true, self::DOUBLE_PLANT => true, self::RAIL => true,
		self::POWERED_RAIL => true, self::DETECTOR_RAIL => true, self::ACTIVATOR_RAIL => true,
		//多格方块只推一半会留孤儿半块,按脆弱处理
		self::BED_BLOCK => true, self::DOOR_BLOCK => true, self::IRON_DOOR_BLOCK => true,
		self::SPRUCE_DOOR_BLOCK => true, self::BIRCH_DOOR_BLOCK => true, self::JUNGLE_DOOR_BLOCK => true,
		self::ACACIA_DOOR_BLOCK => true, self::DARK_OAK_DOOR_BLOCK => true,
		self::STONE_PRESSURE_PLATE => true, self::WOODEN_PRESSURE_PLATE => true,
		self::LIGHT_WEIGHTED_PRESSURE_PLATE => true, self::HEAVY_WEIGHTED_PRESSURE_PLATE => true,
		self::TRAPDOOR => true, self::IRON_TRAPDOOR => true,
		self::FENCE_GATE => true, self::FENCE_GATE_SPRUCE => true, self::FENCE_GATE_BIRCH => true,
		self::FENCE_GATE_JUNGLE => true, self::FENCE_GATE_DARK_OAK => true, self::FENCE_GATE_ACACIA => true,
	];

	public function __construct($meta = 0){
		$this->meta = $meta;
	}

	public function getName() : string{
		return $this->id === self::STICKY_PISTON ? "Sticky Piston" : "Piston";
	}

	public function getHardness(){
		return 0.5;
	}

	public function getToolType(){
		return Tool::TYPE_PICKAXE;
	}

	public function isSticky() : bool{
		return $this->id === self::STICKY_PISTON;
	}

	public function getFacing() : int{
		$f = $this->meta & 0x7;
		return $f <= 5 ? $f : Vector3::SIDE_NORTH; //非法meta6/7防自推
	}

	public function isExtended() : bool{
		return ($this->meta & 0x8) !== 0;
	}

	public function place(Item $item, Block $block, Block $target, $face, $fx, $fy, $fz, ?Player $player = null){
		//朝向玩家视线(与发射器同逻辑):俯仰大时朝上/下,否则水平朝向的反向面
		if($player instanceof Player){
			$pitch = $player->getPitch();
			if(abs($pitch) >= 45){
				$this->meta = $pitch < 0 ? Vector3::SIDE_UP : Vector3::SIDE_DOWN;
			}else{
				//getDirection:0南 1西 2北 3东;活塞面朝玩家看的方向
				$this->meta = [Vector3::SIDE_SOUTH, Vector3::SIDE_WEST, Vector3::SIDE_NORTH, Vector3::SIDE_EAST][$player->getDirection() & 3];
			}
		}else{
			$this->meta = Vector3::SIDE_NORTH;
		}
		$this->getLevel()->setBlock($block, $this, true, true);
		$this->checkPowerState();
		return true;
	}

	public function onBreak(Item $item){
		if($this->isExtended()){
			$head = $this->getSide($this->getFacing());
			if($head->getId() === self::PISTON_HEAD){
				$this->getLevel()->setBlock($head, new Air(), true, true);
			}
		}
		$this->getLevel()->setBlock($this, new Air(), true, true);
	}

	public function getDrops(Item $item) : array{
		return [[$this->id, 0, 1]];
	}

	public function onUpdate($type){
		if($type === Level::BLOCK_UPDATE_SCHEDULED){
			$this->applyPowerState();
			return Level::BLOCK_UPDATE_SCHEDULED;
		}
		if($type === Level::BLOCK_UPDATE_NORMAL){
			$this->checkPowerState();
		}
		return true;
	}

	/** 功率与伸出状态不一致时排 2 tick 后动作(与中继器时序对齐) */
	public function checkPowerState(){
		if($this->getLevel() === null){
			return;
		}
		$powered = RedstoneSource::powerAt($this) > 0;
		//准连接(Java 规则):上方一格被充能也算
		if(!$powered){
			$above = $this->getSide(Vector3::SIDE_UP);
			$powered = RedstoneSource::powerAt($above) > 0;
		}
		if($powered !== $this->isExtended()){
			$this->getLevel()->scheduleUpdate($this, 2);
		}
	}

	private function applyPowerState(){
		$powered = RedstoneSource::powerAt($this) > 0;
		if(!$powered){
			$above = $this->getSide(Vector3::SIDE_UP);
			$powered = RedstoneSource::powerAt($above) > 0;
		}
		if($powered and !$this->isExtended()){
			$this->extend();
		}elseif(!$powered and $this->isExtended()){
			$this->retract();
		}
	}

	/**
	 * 收集要推动的方块链。返回 [Block[] 移动列表(近→远), Block[] 破坏列表],
	 * 无法推动返回 null。
	 */
	private function collectPush() : ?array{
		$facing = $this->getFacing();
		$move = [];
		$break = [];
		$seen = [];
		$queue = [$this->getSide($facing)];
		while(!empty($queue)){
			$block = array_shift($queue);
			if($block->y < 0 or $block->y >= 128
				or $this->getLevel()->getChunk(((int) floor($block->x)) >> 4, ((int) floor($block->z)) >> 4, false) === null){
				return null; //越界/未加载区块读作Air会删方块或强行生成覆盖
			}
			$hash = Level::blockHash((int) $block->x, (int) $block->y, (int) $block->z);
			if(isset($seen[$hash])){
				continue;
			}
			$seen[$hash] = true;
			$id = $block->getId();
			if($id === self::AIR or $id === self::WATER or $id === self::STILL_WATER or $id === self::LAVA or $id === self::STILL_LAVA or $id === self::FIRE){
				continue;
			}
			if(isset(self::BREAKABLE[$id])){
				$break[] = $block;
				continue;
			}
			if(isset(self::IMMOVABLE[$id])){
				return null;
			}
			//带 tile 的方块(箱子/熔炉/漏斗等)不可推动,与旧版原版一致
			if($this->getLevel()->getTile($block) !== null){
				return null;
			}
			//伸出的活塞不可推;未伸出的可推
			if(($id === self::PISTON or $id === self::STICKY_PISTON) and ($block->getDamage() & 0x8) !== 0){
				return null;
			}
			$move[] = $block;
			if(count($move) > self::MAX_PUSH){
				return null;
			}
			//链前方一格
			$queue[] = $block->getSide($facing);
			//粘液块粘连:侧面相邻的方块一并移动(蜂蜜块本仓无此方块)
			if($id === self::SLIME_BLOCK){
				foreach([Vector3::SIDE_DOWN, Vector3::SIDE_UP, Vector3::SIDE_NORTH, Vector3::SIDE_SOUTH, Vector3::SIDE_WEST, Vector3::SIDE_EAST] as $side){
					if($side === $facing or $side === Vector3::getOppositeSide($facing)){
						continue;
					}
					$queue[] = $block->getSide($side);
				}
			}
		}
		//校验每个移动方块的目标格:为空/可破坏/同在移动列表内
		foreach($move as $block){
			$dest = $block->getSide($facing);
			if($dest->y < 0 or $dest->y >= 128
				or $this->getLevel()->getChunk(((int) floor($dest->x)) >> 4, ((int) floor($dest->z)) >> 4, false) === null){
				return null;
			}
			$destHash = Level::blockHash((int) $dest->x, (int) $dest->y, (int) $dest->z);
			if(isset($seen[$destHash])){
				continue;
			}
			$destId = $dest->getId();
			if($destId === self::AIR or $destId === self::WATER or $destId === self::STILL_WATER or $destId === self::LAVA or $destId === self::STILL_LAVA or $destId === self::FIRE){
				continue;
			}
			if(isset(self::BREAKABLE[$destId])){
				$break[] = $dest;
				$seen[$destHash] = true;
				continue;
			}
			return null;
		}
		return [$move, $break];
	}

	private function extend() : bool{
		$collected = $this->collectPush();
		if($collected === null){
			return false;
		}
		list($move, $break) = $collected;
		$facing = $this->getFacing();
		$level = $this->getLevel();
		foreach($break as $block){
			$level->useBreakOn($block);
		}
		//远→近移位,避免覆盖;先清原位再落新位(粘液分支需要)
		$moved = [];
		foreach($move as $block){
			$moved[] = [clone $block, $block->getSide($facing)];
		}
		foreach($move as $block){
			$level->setBlock($block, new Air(), true, false);
		}
		foreach($moved as $entry){
			$level->setBlock($entry[1], $entry[0], true, false);
		}
		//推实体:前方 2 格范围内的实体给推力
		$headPos = $this->getSide($facing);
		$bb = new AxisAlignedBB($headPos->x, $headPos->y, $headPos->z, $headPos->x + 1, $headPos->y + 1, $headPos->z + 1);
		$dir = $headPos->subtract($this);
		foreach($level->getNearbyEntities($bb->expand(0.5, 0.5, 0.5)) as $entity){
			$entity->setMotion($entity->getMotion()->add($dir->x * 0.5, $dir->y * 0.5, $dir->z * 0.5));
		}
		$this->meta |= 0x8;
		$level->setBlock($this, $this, true, false);
		$level->setBlock($headPos, Block::get(self::PISTON_HEAD, $facing | ($this->isSticky() ? 0x8 : 0)), true, true);
		foreach($moved as $entry){
			$level->updateAround($entry[1]);
		}
		$level->updateAround($this);
		return true;
	}

	private function retract(){
		$facing = $this->getFacing();
		$level = $this->getLevel();
		$headPos = $this->getSide($facing);
		$head = $level->getBlock($headPos);
		if($head->getId() === self::PISTON_HEAD){
			$level->setBlock($headPos, new Air(), true, false);
		}
		$this->meta &= ~0x8;
		$level->setBlock($this, $this, true, false);
		if($this->isSticky() and $level->getBlock($headPos)->getId() === self::AIR){
			$front = $headPos->getSide($facing);
			$block = $level->getBlock($front);
			$id = $block->getId();
			if($id !== self::AIR and !isset(self::IMMOVABLE[$id]) and !isset(self::BREAKABLE[$id])
				and $level->getTile($block) === null
				and !(($id === self::PISTON or $id === self::STICKY_PISTON) and ($block->getDamage() & 0x8) !== 0)){
				$level->setBlock($front, new Air(), true, false);
				$level->setBlock($headPos, $block, true, true);
				$level->updateAround($front);
			}
		}
		$level->updateAround($this);
	}
}
