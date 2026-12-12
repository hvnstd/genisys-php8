<?php

namespace pocketmine\entity;

use pocketmine\item\Item as ItemItem;

/**
 * 炽足兽:PE 端借猪模型(NETWORK_ID 12),Java 端真身 strider。
 * 被动,岩浆免疫(见 ai/NetherAI 清 fireTicks 与岩浆面行走简化),
 * 可骑乘标记 Rideable(PE 骑乘交互沿用核心机制,Java 端骑乘未接)。
 */
class Strider extends Pig implements Rideable{

	public $width = 0.9;
	public $length = 0.9;
	public $height = 1.7;

	public $dropExp = [1, 3];

	public function getName() : string{
		return "Strider";
	}

	public function initEntity(){
		$this->setMaxHealth(20);
		parent::initEntity();
	}

	public function getDrops(){
		return [
			ItemItem::get(ItemItem::STRING, 0, mt_rand(2, 5)),
		];
	}
}
