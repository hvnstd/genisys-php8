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
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use pocketmine\Player;

class EndPortalFrame extends Solid{

	protected $id = self::END_PORTAL_FRAME;

	public function __construct($meta = 0){
		$this->meta = $meta;
	}

	public function getLightLevel(){
		return 1;
	}

	public function getName() : string{
		return "End Portal Frame";
	}

	public function getHardness() {
		return -1;
	}

	public function getResistance(){
		return 18000000;
	}

	public function isBreakable(Item $item){
		return false;
	}

	protected function recalculateBoundingBox() {

		return new AxisAlignedBB(
			$this->x,
			$this->y,
			$this->z,
			$this->x + 1,
			$this->y + (($this->getDamage() & 0x04) > 0 ? 1 : 0.8125),
			$this->z + 1
		);
	}
	public function canBeActivated() : bool{
		return true;
	}

	/**
	 * 手持末影之眼右键:放入眼睛(meta bit2);12 框全满时在框环中心
	 * 3x3 生成 EndPortal。框环按原版布局:中心 3x3 外圈 12 框,
	 * 以被点框架为环上一点反推中心(试 12 个候选中心,验环完整)。
	 */
	public function onActivate(Item $item, ?Player $player = null){
		if(($this->meta & 0x04) !== 0){
			return false; //已有眼
		}
		if($item->getId() !== Item::ENDER_EYE){
			return false;
		}
		$level = $this->getLevel();
		$level->setBlock($this, Block::get(self::END_PORTAL_FRAME, $this->meta | 0x04), false, true);
		if($player !== null and $player->isSurvival()){
			$item->count--;
		}
		//反推中心:本框在环上的偏移 ∈ [-2..2]x[-2..2] 且 max(|dx|,|dz|)=2
		for($ox = -2; $ox <= 2; ++$ox){
			for($oz = -2; $oz <= 2; ++$oz){
				if(max(abs($ox), abs($oz)) !== 2){
					continue;
				}
				$cx = $this->x - $ox;
				$cz = $this->z - $oz;
				$complete = true;
				for($dx = -2; $dx <= 2 and $complete; ++$dx){
					for($dz = -2; $dz <= 2; ++$dz){
						if(max(abs($dx), abs($dz)) !== 2){
							continue;
						}
						$bx = $cx + $dx;
						$bz = $cz + $dz;
						if($level->getBlockIdAt($bx, $this->y, $bz) !== self::END_PORTAL_FRAME
							or ($level->getBlockDataAt($bx, $this->y, $bz) & 0x04) === 0){
							$complete = false;
							break;
						}
					}
				}
				if($complete){
					for($dx = -1; $dx <= 1; ++$dx){
						for($dz = -1; $dz <= 1; ++$dz){
							$level->setBlock(new Vector3($cx + $dx, $this->y, $cz + $dz), Block::get(Block::END_PORTAL), false, true);
						}
					}
					return true;
				}
			}
		}
		return true;
	}
}
