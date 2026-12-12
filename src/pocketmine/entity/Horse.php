<?php

namespace pocketmine\entity;

/** 马:PE 借牛模型(11),Java 真身 horse。可穿马铠。 */
class Horse extends AbstractHorse{
	const NETWORK_ID = 11;

	public function getName() : string{
		return "Horse";
	}

	protected function canWearArmor() : bool{
		return true;
	}
}
