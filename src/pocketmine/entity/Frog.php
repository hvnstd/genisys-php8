<?php

namespace pocketmine\entity;

use pocketmine\item\Item as ItemItem;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;

/**
 * 青蛙:借兔模型(18),跳跃移动(AmbientAI)。
 * Java 端真身见 JavaEntityMap::CLASS_MAP(类为键)。
 */
class Frog extends Rabbit{
	public $width = 0.5;
	public $length = 0.5;
	public $height = 0.5;

	public $dropExp = [1, 3];

	public function getName() : string{
		return "Frog";
	}

	public function initEntity(){
		parent::initEntity();
		$this->setMaxHealth(10);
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
		return [ItemItem::get(ItemItem::SLIMEBALL, 0, 1)];
	}
}
