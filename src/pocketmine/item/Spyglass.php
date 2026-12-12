<?php

namespace pocketmine\item;

//回移植物品:canonical id 1029,PE 端借替身贴图+NBT 标记,Java 端真身。见 Item::PE_SUBSTITUTES。
class Spyglass extends Item{
	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::SPYGLASS, 0, $count, "Spyglass");
	}
}
