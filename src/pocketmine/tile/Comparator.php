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

use pocketmine\level\format\FullChunk;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\StringTag;

/** 比较器 tile:只存输出信号强度(原版 OutputSignal)。 */
class Comparator extends Spawnable{

	public function __construct(FullChunk $chunk, CompoundTag $nbt){
		parent::__construct($chunk, $nbt);
		if(!isset($this->namedtag->OutputSignal)){
			$this->namedtag->OutputSignal = new IntTag("OutputSignal", 0);
		}
	}

	public function getOutputSignal() : int{
		return isset($this->namedtag->OutputSignal) ? max(0, min(15, (int) $this->namedtag->OutputSignal->getValue())) : 0;
	}

	public function setOutputSignal(int $signal){
		$this->namedtag->OutputSignal = new IntTag("OutputSignal", max(0, min(15, $signal)));
		$this->markChunkChanged();
	}

	public function getSpawnCompound(){
		return new CompoundTag("", [
			new StringTag("id", Tile::COMPARATOR),
			new IntTag("x", (int) $this->x),
			new IntTag("y", (int) $this->y),
			new IntTag("z", (int) $this->z),
			new IntTag("OutputSignal", $this->getOutputSignal())
		]);
	}
}
