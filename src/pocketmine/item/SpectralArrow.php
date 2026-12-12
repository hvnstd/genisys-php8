<?php

namespace pocketmine\item;

//回移植物品:canonical id 1026,PE 端借替身贴图+NBT 标记,Java 端真身。见 Item::PE_SUBSTITUTES。
class SpectralArrow extends Item{
	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::SPECTRAL_ARROW, 0, $count, "Spectral Arrow");
	}
}
