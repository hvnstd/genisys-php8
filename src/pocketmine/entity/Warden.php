<?php

namespace pocketmine\entity;

use pocketmine\item\Item as ItemItem;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;

/**
 * 监守者:振动感知简化(距离+潜行判定),音波远程+重击近战,借铁傀儡模型。
 * PE 端借模型 NETWORK_ID 20,Java 端真身见 JavaEntityMap::CLASS_MAP(类为键)。
 * 行为在 ai/RaidAI。
 */
class Warden extends Monster{
	const NETWORK_ID = 20;

	public $width = 0.9;
	public $length = 0.9;
	public $height = 2.9;

	public $dropExp = [5, 5];

	public function getName() : string{
		return "Warden";
	}

	public function initEntity(){
		$this->setMaxHealth(500);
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
