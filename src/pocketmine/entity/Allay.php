<?php

namespace pocketmine\entity;

use pocketmine\item\Item as ItemItem;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;

/**
 * 悦灵:借蝙蝠模型(19),跟随附近玩家(AmbientAI,拾物未做)。
 * Java 端真身见 JavaEntityMap::CLASS_MAP(类为键)。
 */
class Allay extends Bat{
	public $width = 0.35;
	public $length = 0.35;
	public $height = 0.6;

	public $dropExp = [1, 3];

	public function getName() : string{
		return "Allay";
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
