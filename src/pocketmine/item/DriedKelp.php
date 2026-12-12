<?php

namespace pocketmine\item;

//回移植物品:canonical id 1019,PE 端借替身贴图+NBT 标记,Java 端真身。见 Item::PE_SUBSTITUTES。
class DriedKelp extends Food{
	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::DRIED_KELP, 0, $count, "Dried Kelp");
	}
	public function getFoodRestore() : int{ return 1; }
	public function getSaturationRestore() : float{ return 0.6; }
}
