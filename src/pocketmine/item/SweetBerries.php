<?php

namespace pocketmine\item;

//回移植物品:canonical id 1017,PE 端借替身贴图+NBT 标记,Java 端真身。见 Item::PE_SUBSTITUTES。
class SweetBerries extends Food{
	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::SWEET_BERRIES, 0, $count, "Sweet Berries");
	}
	public function getFoodRestore() : int{ return 2; }
	public function getSaturationRestore() : float{ return 0.4; }
}
