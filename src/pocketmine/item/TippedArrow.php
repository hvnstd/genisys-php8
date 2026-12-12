<?php

namespace pocketmine\item;

//回移植物品:canonical id 1025,PE 端借替身贴图+NBT 标记,Java 端真身。见 Item::PE_SUBSTITUTES。
class TippedArrow extends Item{
	//meta = 药水类型 id(同 Potion::* 常量)
	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::TIPPED_ARROW, $meta, $count, "Tipped Arrow");
	}
	public function getMaxStackSize() : int{ return 64; }
}
