<?php

namespace pocketmine\entity;

use pocketmine\item\Item as ItemItem;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;

/**
 * 守卫者:激光蓄力后命中(简化无光束渲染),借鱿鱼模型。
 * PE 端借模型 NETWORK_ID 17,Java 端真身见 JavaEntityMap::CLASS_MAP(类为键)。
 * 行为在 ai/RaidAI。
 */
class Guardian extends Monster{
	const NETWORK_ID = 17;

	public $width = 0.85;
	public $length = 0.85;
	public $height = 0.85;

	public $dropExp = [10, 10];

	public function getName() : string{
		return "Guardian";
	}

	public function initEntity(){
		$this->setMaxHealth(30);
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

	public function getDrops(){
		return [
			ItemItem::get(ItemItem::RAW_FISH, 0, mt_rand(0, 2)),
		];
	}
}
