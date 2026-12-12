<?php

namespace pocketmine\entity;

use pocketmine\item\Item as ItemItem;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;

/**
 * 劫掠兽:高血近战+击退,借牛模型。
 * PE 端借模型 NETWORK_ID 11,Java 端真身见 JavaEntityMap::CLASS_MAP(类为键)。
 * 行为在 ai/RaidAI。
 */
class Ravager extends Monster{
	const NETWORK_ID = 11;

	public $width = 1.95;
	public $length = 1.95;
	public $height = 2.2;

	public $dropExp = [20, 20];

	public function getName() : string{
		return "Ravager";
	}

	public function initEntity(){
		$this->setMaxHealth(100);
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
