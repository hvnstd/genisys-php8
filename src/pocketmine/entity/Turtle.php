<?php

namespace pocketmine\entity;

use pocketmine\item\Item as ItemItem;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;

/**
 * 海龟:借鱿鱼模型(17),掉海草替身绿色染料。
 * Java 端真身见 JavaEntityMap::CLASS_MAP(类为键)。
 */
class Turtle extends Squid{
	public $width = 1.2;
	public $length = 1.2;
	public $height = 0.4;

	public $dropExp = [1, 3];

	public function getName() : string{
		return "Turtle";
	}

	public function initEntity(){
		parent::initEntity();
		$this->setMaxHealth(30);
		if($this->getHealth() > $this->getMaxHealth()){
			$this->setHealth($this->getMaxHealth());
		}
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
		return [ItemItem::get(ItemItem::DYE, 2, mt_rand(0, 2))];
	}
}
