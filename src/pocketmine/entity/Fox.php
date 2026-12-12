<?php

namespace pocketmine\entity;

use pocketmine\item\Item as ItemItem;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;

/**
 * 狐狸:借狼模型(14),CowAI 漫游(同 NETWORK_ID 命中)。
 * Java 端真身见 JavaEntityMap::CLASS_MAP(类为键)。
 */
class Fox extends Wolf{
	public $width = 0.6;
	public $length = 0.6;
	public $height = 0.7;

	public $dropExp = [1, 3];

	public function getName() : string{
		return "Fox";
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
		return mt_rand(0, 4) === 0 ? [ItemItem::get(ItemItem::FEATHER, 0, 1)] : [];
	}
}
