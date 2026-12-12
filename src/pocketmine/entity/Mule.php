<?php

namespace pocketmine\entity;

/** 骡:PE 借猪模型(12),Java 真身 mule。可挂箱,不可穿马铠。 */
class Mule extends AbstractHorse{
	const NETWORK_ID = 12;

	public $width = 1.4;
	public $length = 1.4;
	public $height = 1.6;

	public function getName() : string{
		return "Mule";
	}

	protected function canCarryChest() : bool{
		return true;
	}
}
