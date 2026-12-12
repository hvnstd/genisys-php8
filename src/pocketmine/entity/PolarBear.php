<?php

namespace pocketmine\entity;

use pocketmine\item\Item as ItemItem;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;

/**
 * 北极熊:借牛模型(11),中立,近身/受击反击(AmbientAI)。
 * Java 端真身见 JavaEntityMap::CLASS_MAP(类为键)。
 */
class PolarBear extends Cow{
	public $width = 1.4;
	public $length = 1.4;
	public $height = 1.4;

	public $dropExp = [1, 3];

	public function getName() : string{
		return "PolarBear";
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
		return [ItemItem::get(ItemItem::RAW_FISH, 0, mt_rand(0, 2))];
	}
}
