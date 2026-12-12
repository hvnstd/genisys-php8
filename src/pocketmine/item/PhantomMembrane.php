<?php

namespace pocketmine\item;

//Phantom Membrane(canonical 1044):幻翼掉落,鞘翅修复/缓降药水材料;PE 端替身+NBT 标记,Java 端真身
class PhantomMembrane extends Item{
	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::PHANTOM_MEMBRANE, $meta, $count, "Phantom Membrane");
	}
}
