<?php

namespace pocketmine\entity;

use pocketmine\item\Item as ItemItem;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;

/**
 * 恼鬼:飞行穿墙近战(简化为无视地形直线飞行),借蝙蝠模型。
 * PE 端借模型 NETWORK_ID 19,Java 端真身见 JavaEntityMap::CLASS_MAP(类为键)。
 * 行为在 ai/RaidAI。
 */
class Vex extends Monster{
	const NETWORK_ID = 19;

	public $width = 0.4;
	public $length = 0.4;
	public $height = 0.8;

	public $dropExp = [5, 5];

	public $gravity = 0;

	public function getName() : string{
		return "Vex";
	}

	public function initEntity(){
		$this->setMaxHealth(14);
		parent::initEntity();
	}

	public function spawnTo(Player $player){
		$pk = new AddEntityPacket();
		$pk->eid = $this->getId();
		$pk->type = self::NETWORK_ID;
		$pk->x = $this->x;
		$pk->y = $this->y;
		$pk->z = $this->z;
		$pk->speedX = $this->motionX;
		$pk->speedY = $this->motionY;
		$pk->speedZ = $this->motionZ;
		$pk->yaw = $this->yaw;
		$pk->pitch = $this->pitch;
		$pk->metadata = $this->dataProperties;
		$player->dataPacket($pk);
		parent::spawnTo($player);
	}
}
