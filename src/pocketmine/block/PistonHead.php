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

/** 活塞头(34):meta 低 3 位朝向,0x8 = 粘性。破坏时连带破坏活塞本体。 */
class PistonHead extends Solid{

	protected $id = self::PISTON_HEAD;

	public function __construct($meta = 0){
		$this->meta = $meta;
	}

	public function getName() : string{
		return "Piston Head";
	}

	public function getHardness(){
		return 0.5;
	}

	public function getToolType(){
		return Tool::TYPE_PICKAXE;
	}

	public function onBreak(Item $item){
		$base = $this->getSide(\pocketmine\math\Vector3::getOppositeSide($this->meta & 0x7));
		$this->getLevel()->setBlock($this, new Air(), true, true);
		if($base->getId() === self::PISTON or $base->getId() === self::STICKY_PISTON){
			$this->getLevel()->useBreakOn($base);
		}
	}

	public function getDrops(Item $item) : array{
		return [];
	}
}
