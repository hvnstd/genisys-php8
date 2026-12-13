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

namespace pocketmine\tile;

use pocketmine\entity\Item as ItemEntity;
use pocketmine\inventory\HopperInventory;
use pocketmine\inventory\Inventory;
use pocketmine\item\Item;
use pocketmine\level\format\FullChunk;
use pocketmine\math\AxisAlignedBB;
use pocketmine\nbt\NBT;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\ListTag;

/**
 * 漏斗 tile:每 8 tick 传输 1 个物品。
 * 被红石充能时锁定(不传输),与原版一致。
 * 吸取:上方容器 / 上方掉落物实体;输出:朝向容器。
 */
class Hopper extends Spawnable implements \pocketmine\inventory\InventoryHolder, Container, Nameable{

	const TRANSFER_COOLDOWN = 8;

	/** @var HopperInventory */
	protected $inventory;
	protected $transferCooldown = 0;

	public function __construct(FullChunk $chunk, CompoundTag $nbt){
		parent::__construct($chunk, $nbt);
		$this->inventory = new HopperInventory($this);
		if(!isset($this->namedtag->Items) or !($this->namedtag->Items instanceof ListTag)){
			$this->namedtag->Items = new ListTag("Items", []);
			$this->namedtag->Items->setTagType(NBT::TAG_Compound);
		}
		for($i = 0; $i < $this->getSize(); ++$i){
			$this->inventory->setItem($i, $this->getItem($i));
		}
		$this->transferCooldown = isset($this->namedtag->TransferCooldown) ? (int) $this->namedtag->TransferCooldown->getValue() : 0;
		$this->scheduleUpdate();
	}

	public function close(){
		if($this->closed === false){
			foreach($this->getInventory()->getViewers() as $player){
				$player->removeWindow($this->getInventory());
			}
			parent::close();
		}
	}

	public function saveNBT(){
		parent::saveNBT(); //id/x/y/z must reflect current position
		$this->namedtag->Items = new ListTag("Items", []);
		$this->namedtag->Items->setTagType(NBT::TAG_Compound);
		for($index = 0; $index < $this->getSize(); ++$index){
			$this->setItem($index, $this->inventory->getItem($index));
		}
		$this->namedtag->TransferCooldown = new IntTag("TransferCooldown", $this->transferCooldown);
	}

	public function getSize(){
		return 5;
	}

	protected function getSlotIndex($index){
		foreach($this->namedtag->Items as $i => $slot){
			if((int) $slot["Slot"] === (int) $index){
				return (int) $i;
			}
		}
		return -1;
	}

	public function getItem($index){
		$i = $this->getSlotIndex($index);
		if($i < 0){
			return Item::get(Item::AIR, 0, 0);
		}
		return NBT::getItemHelper($this->namedtag->Items[$i]);
	}

	public function setItem($index, Item $item){
		$i = $this->getSlotIndex($index);
		$d = NBT::putItemHelper($item, $index);
		if($item->getId() === Item::AIR or $item->getCount() <= 0){
			if($i >= 0){
				unset($this->namedtag->Items[$i]);
			}
		}elseif($i < 0){
			for($i = 0; $i <= $this->getSize(); ++$i){
				if(!isset($this->namedtag->Items[$i])){
					break;
				}
			}
			$this->namedtag->Items[$i] = $d;
		}else{
			$this->namedtag->Items[$i] = $d;
		}
		$this->markChunkChanged();
		return true;
	}

	public function getInventory(){
		return $this->inventory;
	}

	public function getName() : string{
		return isset($this->namedtag->CustomName) ? $this->namedtag->CustomName->getValue() : "Hopper";
	}

	public function hasName(){
		return isset($this->namedtag->CustomName) and $this->namedtag->CustomName->getValue() !== "";
	}

	public function setName($name){
		$this->namedtag->CustomName = new \pocketmine\nbt\tag\StringTag("CustomName", $name);
	}

	public function getSpawnCompound(){
		$c = new CompoundTag("", [
			new \pocketmine\nbt\tag\StringTag("id", Tile::HOPPER),
			new IntTag("x", (int) $this->x),
			new IntTag("y", (int) $this->y),
			new IntTag("z", (int) $this->z)
		]);

		if($this->hasName()){
			$c->CustomName = $this->namedtag->CustomName;
		}

		return $c;
	}

	public function onUpdate(){
		if($this->closed){
			return false;
		}
		if(!$this->getBlock() instanceof \pocketmine\block\Hopper){
			//孤儿tile(方块被覆盖):掉内容自关,防隐形库存继续吸物
			for($i = 0; $i < $this->getSize(); ++$i){
				$item = $this->inventory->getItem($i);
				if($item->getId() !== Item::AIR and $item->getCount() > 0){
					$this->getLevel()->dropItem(new \pocketmine\math\Vector3($this->x + 0.5, $this->y + 0.5, $this->z + 0.5), $item);
				}
			}
			$this->close();
			return false;
		}
		if(\pocketmine\network\java\JavaSession::isContainerLockedByJava((int)$this->x, (int)$this->y, (int)$this->z)){
			return true; //Java 占用期间暂停搬运,防快照复制
		}
		$this->timings->startTiming();
		if($this->transferCooldown > 0){
			--$this->transferCooldown;
		}
		if($this->transferCooldown <= 0){
			$block = $this->getBlock();
			$locked = $block instanceof \pocketmine\block\Hopper and $block->isLocked();
			if(!$locked){
				$moved = $this->pushOut() or $this->pullIn();
				if($moved){
					$this->transferCooldown = self::TRANSFER_COOLDOWN;
				}
			}
		}
		$this->timings->stopTiming();
		return true;
	}

	/** 把 1 个物品塞进目标库存;成功返回 true */
	private function insertInto(Inventory $target, Item $item) : bool{
		$one = clone $item;
		$one->setCount(1);
		$leftover = $target->addItem($one);
		return empty($leftover);
	}

	private function pushOut() : bool{
		$block = $this->getBlock();
		if(!$block instanceof \pocketmine\block\Hopper){
			return false;
		}
		$dest = $block->getSide($block->getFacing());
		$tile = $this->getLevel()->getTile($dest);
		if(!$tile instanceof Container){
			return false;
		}
		if(\pocketmine\network\java\JavaSession::isContainerLockedByJava((int)$tile->x, (int)$tile->y, (int)$tile->z)){
			return false; //目标容器被 Java 占用,塞入会与快照合并冲突
		}
		$target = $tile->getInventory();
		for($i = 0; $i < $this->getSize(); ++$i){
			$item = $this->inventory->getItem($i);
			if($item->getId() === Item::AIR or $item->getCount() <= 0){
				continue;
			}
			if($this->insertInto($target, $item)){
				$item->setCount($item->getCount() - 1);
				$this->inventory->setItem($i, $item);
				return true;
			}
		}
		return false;
	}

	private function pullIn() : bool{
		$above = $this->getBlock()->getSide(\pocketmine\math\Vector3::SIDE_UP);
		$tile = $this->getLevel()->getTile($above);
		if($tile instanceof Container and \pocketmine\network\java\JavaSession::isContainerLockedByJava((int)$tile->x, (int)$tile->y, (int)$tile->z)){
			return false; //来源容器被 Java 占用,吸走会与快照复制
		}
		if($tile instanceof Container){
			$source = $tile->getInventory();
			for($i = 0; $i < $source->getSize(); ++$i){
				$item = $source->getItem($i);
				if($item->getId() === Item::AIR or $item->getCount() <= 0){
					continue;
				}
				if($this->insertInto($this->inventory, $item)){
					$item->setCount($item->getCount() - 1);
					$source->setItem($i, $item);
					return true;
				}
			}
			return false;
		}
		//吸取上方掉落物
		$bb = new AxisAlignedBB($this->x, $this->y + 0.5, $this->z, $this->x + 1, $this->y + 1.5, $this->z + 1);
		foreach($this->getLevel()->getNearbyEntities($bb) as $entity){
			if(!$entity instanceof ItemEntity or $entity->closed){
				continue;
			}
			$item = $entity->getItem();
			if($item === null or $item->getCount() <= 0){
				continue;
			}
			if($this->insertInto($this->inventory, $item)){
				$item->setCount($item->getCount() - 1);
				if($item->getCount() <= 0){
					$entity->kill();
				}
				//getItem() 返回实体持有的同一对象,count 已原地修改
				return true;
			}
		}
		return false;
	}
}
