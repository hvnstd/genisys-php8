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

use pocketmine\level\Level;
use pocketmine\item\Item;
use pocketmine\Player;

class DeadBush extends Flowable{

	protected $id = self::DEAD_BUSH;

	public function __construct($meta = 0){
		$this->meta = $meta;
	}

	public function getName() : string{
		return BlockCarrier::displayName($this->id, $this->meta) ?? "Dead Bush";
	}

	public function place(Item $item, Block $block, Block $target, $face, $fx, $fy, $fz, ?Player $player = null){
		$down = $this->getSide(0);
		if(BlockCarrier::isCarrier($this->id, $this->meta)){ //竹子:泥土/草/沙/竹子之上
			if(in_array($down->getId(), [Block::GRASS, Block::DIRT, Block::SAND, Block::DEAD_BUSH, Block::PODZOL], true)){
				$this->getLevel()->setBlock($block, $this, true);
				return true;
			}
			return false;
		}
		if($down->getId() === Block::SAND or $down->getId() === Block::PODZOL or
			$down->getId() === Block::HARDENED_CLAY or $down->getId() === Block::STAINED_CLAY){
			$this->getLevel()->setBlock($block, $this, true);
			return true;
		}
		return false;
	}

	public function onUpdate($type){
		if($type === Level::BLOCK_UPDATE_RANDOM and $this->meta === 1){ //竹子向上生长,上限约 12 格
			$height = 1;
			for($y = 1; $y < 13; ++$y){
				if($this->getLevel()->getBlock(new \pocketmine\math\Vector3($this->x, $this->y - $y, $this->z))->getId() === self::DEAD_BUSH){
					++$height;
				}else{
					break;
				}
			}
			$above = $this->getSide(1);
			if($height < 12 and $above->getId() === self::AIR and mt_rand(1, 3) === 1){
				$this->getLevel()->setBlock($above, new DeadBush(1), true);
			}
			return Level::BLOCK_UPDATE_RANDOM;
		}
		if($type === Level::BLOCK_UPDATE_NORMAL){
			if($this->getSide(0)->isTransparent() === true){
				$this->getLevel()->useBreakOn($this);

				return Level::BLOCK_UPDATE_NORMAL;
			}
		}

		return false;
	}


	public function getDrops(Item $item) : array {
		if(BlockCarrier::isCarrier($this->id, $this->meta)){
			return [[$this->id, 1, 1]]; //竹笋掉竹子
		}
		if($item->isShears()){
			return [
				[Item::DEAD_BUSH, 0, 1],
			];
		}else{
			return [
				[Item::STICK, 0, mt_rand(0, 2)],
			];
		}
		
	}

}
