<?php

namespace pocketmine\entity;

use pocketmine\item\Item as ItemItem;

/**
 * 疣猪兽:PE 端借猪模型(NETWORK_ID 12),Java 端真身 hoglin。
 * 敌对近战+击退,血量 40,见 ai/NetherAI。
 */
class Hoglin extends Pig{

	public $width = 1.4;
	public $length = 1.4;
	public $height = 1.4;

	public $dropExp = [5, 5];

	public function getName() : string{
		return "Hoglin";
	}

	public function initEntity(){
		$this->setMaxHealth(40);
		parent::initEntity();
	}

	public function getDrops(){
		return [
			ItemItem::get(ItemItem::RAW_PORKCHOP, 0, mt_rand(2, 4)),
			ItemItem::get(ItemItem::LEATHER, 0, mt_rand(0, 1)),
		];
	}
}
