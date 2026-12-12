<?php

namespace pocketmine\item;

//回移植物品:canonical id 1021,PE 端借替身贴图+NBT 标记,Java 端真身。见 Item::PE_SUBSTITUTES。
class CookedMutton extends Food{
	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::COOKED_MUTTON, 0, $count, "Cooked Mutton");
	}
	public function getFoodRestore() : int{ return 6; }
	public function getSaturationRestore() : float{ return 9.6; }
}
