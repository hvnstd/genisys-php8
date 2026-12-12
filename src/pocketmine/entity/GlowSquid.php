<?php

namespace pocketmine\entity;

use pocketmine\item\Item as ItemItem;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;

/**
 * 发光鱿鱼:借鱿鱼模型(17),掉荧光墨囊替身萤石粉。
 * Java 端真身见 JavaEntityMap::CLASS_MAP(类为键)。
 */
class GlowSquid extends Squid{
	public $width = 0.8;
	public $length = 0.8;
	public $height = 0.8;

	public $dropExp = [1, 3];

	public function getName() : string{
		return "GlowSquid";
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
		return [ItemItem::get(ItemItem::GLOWSTONE_DUST, 0, mt_rand(1, 3))];
	}
}
