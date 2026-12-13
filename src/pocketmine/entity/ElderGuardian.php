<?php

namespace pocketmine\entity;

/**
 * 远古守卫者:守卫者变体,80 血,激光更强+挖掘疲劳光环(简化)。
 * PE 端借鱿鱼模型 17(沿用 Guardian::spawnTo),Java 真身 elder_guardian。
 * 行为在 ai/RaidAI。
 */
class ElderGuardian extends Guardian{

	public $width = 1.9975;
	public $length = 1.9975;
	public $height = 1.9975;

	public $dropExp = [10, 10];

	public function getName() : string{
		return "ElderGuardian";
	}

	public function initEntity(){
		parent::initEntity();
		$this->setMaxHealth(80); //须在Guardian(30)之后
	}
}
