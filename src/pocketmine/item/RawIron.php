<?php

namespace pocketmine\item;

//回移植物品:canonical id 1014,PE 端借替身贴图+NBT 标记,Java 端真身。见 Item::PE_SUBSTITUTES。
class RawIron extends Item{
	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::RAW_IRON, 0, $count, "Raw Iron");
	}
}
