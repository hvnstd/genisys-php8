<?php

namespace pocketmine\item;

//Nether Star(canonical 1043):凋灵掉落,信标合成材料;PE 端替身+NBT 标记,Java 端真身
class NetherStar extends Item{
	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::NETHER_STAR, $meta, $count, "Nether Star");
	}
}
