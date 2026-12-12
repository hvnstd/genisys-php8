<?php

namespace pocketmine\entity;

use pocketmine\item\Item as ItemItem;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;

/**
 * 熊猫:借牛模型(11),CowAI 漫游;竹子掉落待杂项包。
 * Java 端真身见 JavaEntityMap::CLASS_MAP(类为键)。
 */
class Panda extends Cow{
	public $width = 1.3;
	public $length = 1.3;
	public $height = 1.25;

	public $dropExp = [1, 3];

	public function getName() : string{
		return "Panda";
	}

	public function initEntity(){
		parent::initEntity();
		$this->setMaxHealth(20);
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
}
