<?php

namespace pocketmine\item;

//回移植物品:canonical id 1031,PE 端借替身贴图+NBT 标记,Java 端真身。见 Item::PE_SUBSTITUTES。
class LodestoneCompass extends Item{
	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::LODESTONE_COMPASS, 0, $count, "Lodestone Compass");
	}
}
