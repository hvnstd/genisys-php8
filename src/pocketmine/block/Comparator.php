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
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\Player;
use pocketmine\tile\Comparator as TileComparator;
use pocketmine\tile\Container;
use pocketmine\tile\Tile;

/**
 * 红石比较器:149 未充能 / 150 充能(与中继器双 id 模式一致)。
 * meta:低 2 位方向(同中继器编码),0x4 = 减法模式。
 * 输出强度存 tile OutputSignal;时序 2 tick(与中继器对齐)。
 * 后方输入:红石线强度/电源/容器满度;侧方输入取两侧最大值。
 */
class Comparator extends RedstoneSource{

	protected $id = self::UNPOWERED_COMPARATOR;

	public function __construct($meta = 0){
		$this->meta = $meta;
	}

	public function getName() : string{
		return "Redstone Comparator";
	}

	public function getHardness(){
		return 0;
	}

	public function canBeActivated() : bool{
		return true;
	}

	public function isSubtractMode() : bool{
		return ($this->meta & 0x4) !== 0;
	}

	/** 输出方向(前方) */
	public function getDirection() : int{
		switch($this->meta % 4){
			case 0: return Vector3::SIDE_SOUTH;
			case 1: return Vector3::SIDE_WEST;
			case 2: return Vector3::SIDE_NORTH;
			case 3: return Vector3::SIDE_EAST;
		}
		return Vector3::SIDE_SOUTH;
	}

	public function getStrength(){
		$tile = $this->getLevel() !== null ? $this->getLevel()->getTile($this) : null;
		return $tile instanceof TileComparator ? $tile->getOutputSignal() : 0;
	}

	public function isActivated(?Block $from = null){
		if($from === null){
			return $this->getStrength() > 0;
		}
		//只向输出方向前方供能
		return $from->equals($this->getSide($this->getDirection())) and $this->getStrength() > 0;
	}

	//只向输出面供能,防线OFF重算时全向误触发(开门/点TNT)
	public function activate(array $ignore = []){
		if($this->canCalc() and $this->getStrength() > 0){
			$this->maxStrength = $this->getStrength();
			$this->activateBlock($this->getSide($this->getDirection()));
		}
	}

	public function deactivate(array $ignore = []){
		if($this->canCalc()){
			$this->deactivateBlock($this->getSide($this->getDirection()));
		}
	}

	public function place(Item $item, Block $block, Block $target, $face, $fx, $fy, $fz, ?Player $player = null){
		$down = $this->getSide(Vector3::SIDE_DOWN);
		if($down instanceof Transparent and $down->getId() != Block::INACTIVE_REDSTONE_LAMP and $down->getId() != Block::ACTIVE_REDSTONE_LAMP){
			return false;
		}
		if($player instanceof Player){
			//meta 方向编码与中继器一致:输出朝玩家看的方向
			$this->meta = [0, 1, 2, 3][$player->getDirection() & 3];
		}
		$this->getLevel()->setBlock($block, $this, true, true);
		$this->ensureTile();
		$this->scheduleRecalc();
		return true;
	}

	public function onActivate(Item $item, ?Player $player = null){
		//右键切换比较/减法模式
		$this->meta ^= 0x4;
		$this->getLevel()->setBlock($this, $this, true, true);
		$this->scheduleRecalc();
		return true;
	}

	public function onBreak(Item $item){
		$front = $this->getSide($this->getDirection());
		$this->getLevel()->setBlock($this, new Air(), true, true);
		if($front->getId() === self::REDSTONE_WIRE){
			$front->calcSignal(0, RedstoneWire::OFF);
		}
	}

	public function getDrops(Item $item) : array{
		return [[Item::COMPARATOR, 0, 1]];
	}

	public function onUpdate($type){
		if($type === Level::BLOCK_UPDATE_SCHEDULED){
			$this->recalc();
			return Level::BLOCK_UPDATE_SCHEDULED;
		}
		if($type === Level::BLOCK_UPDATE_NORMAL){
			$down = $this->getSide(Vector3::SIDE_DOWN);
			if($down instanceof Transparent and $down->getId() != Block::INACTIVE_REDSTONE_LAMP and $down->getId() != Block::ACTIVE_REDSTONE_LAMP){
				$this->getLevel()->useBreakOn($this);
				return Level::BLOCK_UPDATE_NORMAL;
			}
			$this->scheduleRecalc();
		}
		return true;
	}

	private function ensureTile() : ?TileComparator{
		$tile = $this->getLevel()->getTile($this);
		if($tile instanceof TileComparator){
			return $tile;
		}
		$nbt = new CompoundTag("", [
			new StringTag("id", Tile::COMPARATOR),
			new IntTag("x", $this->x),
			new IntTag("y", $this->y),
			new IntTag("z", $this->z),
			new IntTag("OutputSignal", 0),
		]);
		$tile = Tile::createTile(Tile::COMPARATOR, $this->getLevel()->getChunk($this->x >> 4, $this->z >> 4), $nbt);
		return $tile instanceof TileComparator ? $tile : null;
	}

	private function scheduleRecalc(){
		if($this->canCalc()){
			$this->getLevel()->scheduleUpdate($this, 2);
		}
	}

	/** 某侧输入强度:线/电源/容器满度(仅后方读容器) */
	private function inputStrength(Block $block, bool $readContainer) : int{
		if($block->getId() === self::REDSTONE_WIRE){
			return $block->getDamage() & 0xf;
		}
		//标靶载体是电源:后方/侧方输入都要读它的命中强度
		$target = Bricks::targetStrength($block);
		if($target > 0){
			return $target;
		}
		if($readContainer){
			$tile = $this->getLevel()->getTile($block);
			if($tile instanceof Container){
				return self::containerSignal($tile);
			}
			//隔一格实心方块读容器(原版规则)
			if($block->isSolid() and !$block->isTransparent()){
				$dir = $this->getDirection();
				$behind = $block->getSide(Vector3::getOppositeSide($dir));
				$tile = $this->getLevel()->getTile($behind);
				if($tile instanceof Container){
					return self::containerSignal($tile);
				}
			}
			if($block->getId() === self::CAKE_BLOCK){
				return max(0, 14 - (($block->getDamage() & 0x7) * 2));
			}
		}
		if($block instanceof RedstoneSource and $block->isActivated($this)){
			return $block->getStrength();
		}
		return 0;
	}

	public static function containerSignal(Container $tile) : int{
		$inv = $tile->getInventory();
		$size = $inv->getSize();
		if($size <= 0){
			return 0;
		}
		$fullness = 0.0;
		$nonEmpty = 0;
		for($i = 0; $i < $size; ++$i){
			$item = $inv->getItem($i);
			if($item->getId() !== Item::AIR and $item->getCount() > 0){
				$fullness += $item->getCount() / max(1, $item->getMaxStackSize());
				++$nonEmpty;
			}
		}
		if($nonEmpty === 0){
			return 0;
		}
		return (int) floor(($fullness / $size) * 14) + 1;
	}

	private function recalc(){
		if(!$this->canCalc()){
			return;
		}
		$dir = $this->getDirection();
		$rear = $this->getSide(Vector3::getOppositeSide($dir));
		$back = $this->inputStrength($rear, true);
		$sideA = $dir === Vector3::SIDE_NORTH or $dir === Vector3::SIDE_SOUTH ? Vector3::SIDE_WEST : Vector3::SIDE_NORTH;
		$sideB = Vector3::getOppositeSide($sideA);
		$side = max(
			$this->inputStrength($this->getSide($sideA), false),
			$this->inputStrength($this->getSide($sideB), false)
		);
		if($this->isSubtractMode()){
			$output = max(0, $back - $side);
		}else{
			$output = $back >= $side ? $back : 0;
		}
		$tile = $this->ensureTile();
		$old = $tile !== null ? $tile->getOutputSignal() : 0;
		if($tile !== null){
			$tile->setOutputSignal($output);
		}
		$newId = $output > 0 ? self::POWERED_COMPARATOR : self::UNPOWERED_COMPARATOR;
		if($this->id !== $newId){
			$this->id = $newId;
			$this->getLevel()->setBlock($this, $this, true, false);
		}
		if($output !== $old){
			$front = $this->getSide($dir);
			if($front->getId() === self::REDSTONE_WIRE){
				/** @var RedstoneWire $front */
				if($output < $old){
					$front->calcSignal(0, RedstoneWire::OFF); //线ON只升不降,先清再灌
				}
				if($output > 0){
					$front->calcSignal($output, RedstoneWire::ON);
				}
			}elseif($output > 0){
				$this->activateBlockWithoutWire($front);
			}else{
				$this->deactivateBlockWithoutWire($front); //关断不再先激活
			}
			$this->getLevel()->updateAround($this);
		}
	}
}

