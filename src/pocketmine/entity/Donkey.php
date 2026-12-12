<?php

namespace pocketmine\entity;

/** 驴:PE 借猪模型(12),Java 真身 donkey。可挂箱,不可穿马铠。 */
class Donkey extends AbstractHorse{
	const NETWORK_ID = 12;

	public $width = 1.4;
	public $length = 1.4;
	public $height = 1.5;

	public function getName() : string{
		return "Donkey";
	}

	protected function canCarryChest() : bool{
		return true;
	}
}
