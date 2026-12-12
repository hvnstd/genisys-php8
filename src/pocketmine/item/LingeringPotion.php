<?php

namespace pocketmine\item;

//回移植物品:canonical id 1024,PE 端借替身贴图+NBT 标记,Java 端真身。见 Item::PE_SUBSTITUTES。
class LingeringPotion extends Item{
	//meta = 药水类型 id(同 Potion::* 常量)
	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::LINGERING_POTION, $meta, $count, "Lingering Potion");
	}
	public function getMaxStackSize() : int{ return 1; }
}
