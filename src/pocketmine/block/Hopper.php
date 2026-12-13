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
use pocketmine\math\Vector3;
use pocketmine\nbt\NBT;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\Player;
use pocketmine\tile\Hopper as TileHopper;
use pocketmine\tile\Tile;

/**
 * 漏斗(154):meta 低 3 位朝向(0下 2北 3南 4西 5东),0x8 = 被充能锁定。
 */
class Hopper extends Solid{

	protected $id = self::HOPPER;

	public function __construct($meta = 0){
		$this->meta = $meta;
	}

	public function getName() : string{
		return "Hopper";
	}

	public function getHardness(){
		return 3;
	}

	public function getToolType(){
		return Tool::TYPE_PICKAXE;
	}

	public function canBeActivated() : bool{
		return true;
	}

	public function getFacing() : int{
		$f = $this->meta & 0x7;
		return in_array($f, [0, 2, 3, 4, 5], true) ? $f : 0;
	}

	public function isLocked() : bool{
		return RedstoneSource::powerAt($this) > 0;
	}

	public function place(Item $item, Block $block, Block $target, $face, $fx, $fy, $fz, ?Player $player = null){
		//点在容器侧面时漏斗口朝向该容器(原版行为),否则朝下
		$this->meta = 0;
		if($face !== Vector3::SIDE_UP and $face !== Vector3::SIDE_DOWN){
			$this->meta = Vector3::getOppositeSide($face);
		}
		$this->getLevel()->setBlock($block, $this, true, true);
		$nbt = new CompoundTag("", [
			new ListTag("Items", []),
			new StringTag("id", Tile::HOPPER),
			new IntTag("x", $this->x),
			new IntTag("y", $this->y),
			new IntTag("z", $this->z),
		]);
		$nbt->Items->setTagType(NBT::TAG_Compound);
		if($item->hasCustomName()){
			$nbt->CustomName = new StringTag("CustomName", $item->getCustomName());
		}
		Tile::createTile(Tile::HOPPER, $this->getLevel()->getChunk($this->x >> 4, $this->z >> 4), $nbt);
		return true;
	}

	public function onActivate(Item $item, ?Player $player = null){
		if($player instanceof Player){
			$t = $this->getLevel()->getTile($this);
			if(!$t instanceof TileHopper){
				$nbt = new CompoundTag("", [
					new ListTag("Items", []),
					new StringTag("id", Tile::HOPPER),
					new IntTag("x", $this->x),
					new IntTag("y", $this->y),
					new IntTag("z", $this->z),
				]);
				$nbt->Items->setTagType(NBT::TAG_Compound);
				$t = Tile::createTile(Tile::HOPPER, $this->getLevel()->getChunk($this->x >> 4, $this->z >> 4), $nbt);
			}
			if($t instanceof TileHopper){
				if(\pocketmine\network\java\JavaSession::isContainerLockedByJava((int) $this->x, (int) $this->y, (int) $this->z)){
					return true; //Java占用中,防跨协议复制
				}
				$player->addWindow($t->getInventory());
			}
		}
		return true;
	}

	public function onUpdate($type){
		//同步锁定显示位 0x8
		$locked = $this->isLocked() ? 0x8 : 0;
		if(($this->meta & 0x8) !== $locked){
			$this->meta = ($this->meta & 0x7) | $locked;
			$this->getLevel()->setBlock($this, $this, true, false);
		}
		return true;
	}

	public function getDrops(Item $item) : array{
		return [[$this->id, 0, 1]];
	}
}
