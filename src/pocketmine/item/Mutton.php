<?php

namespace pocketmine\item;

//回移植物品:canonical id 1020,PE 端借替身贴图+NBT 标记,Java 端真身。见 Item::PE_SUBSTITUTES。
class Mutton extends Food{
	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::MUTTON, 0, $count, "Raw Mutton");
	}
	public function getFoodRestore() : int{ return 2; }
	public function getSaturationRestore() : float{ return 1.2; }
}
