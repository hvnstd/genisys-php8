<?php

namespace pocketmine\entity;

use pocketmine\item\Item as ItemItem;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;

/**
 * 掠夺者:弩远程(简化为箭投射物),袭击主力。
 * PE 端借模型 NETWORK_ID 15,Java 端真身见 JavaEntityMap::CLASS_MAP(类为键)。
 * 行为在 ai/RaidAI。
 */
class Pillager extends Monster{
	const NETWORK_ID = 15;

	public $width = 0.6;
	public $length = 0.6;
	public $height = 1.95;

	public $dropExp = [5, 5];

	public function getName() : string{
		return "Pillager";
	}

	public function initEntity(){
		$this->setMaxHealth(24);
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
			ItemItem::get(ItemItem::ARROW, 0, mt_rand(0, 2)),
		];
	}
}
