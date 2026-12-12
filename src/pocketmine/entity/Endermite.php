<?php

namespace pocketmine\entity;

use pocketmine\item\Item as ItemItem;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;

/**
 * 末影螨:借蠹虫模型(39),追击玩家(AmbientAI)。
 * Java 端真身见 JavaEntityMap::CLASS_MAP(类为键)。
 */
class Endermite extends Silverfish{
	public $width = 0.4;
	public $length = 0.4;
	public $height = 0.3;

	public $dropExp = [3, 3];

	public function getName() : string{
		return "Endermite";
	}

	public function initEntity(){
		parent::initEntity();
		$this->setMaxHealth(8);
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
