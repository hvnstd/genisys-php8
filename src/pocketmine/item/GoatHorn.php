<?php

namespace pocketmine\item;

//回移植物品:canonical id 1030,PE 端借替身贴图+NBT 标记,Java 端真身。见 Item::PE_SUBSTITUTES。
class GoatHorn extends Item{
	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::GOAT_HORN, 0, $count, "Goat Horn");
	}
}
