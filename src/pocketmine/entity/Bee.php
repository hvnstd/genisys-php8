<?php

namespace pocketmine\entity;

use pocketmine\item\Item as ItemItem;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\Player;

/**
 * 蜜蜂:借蝙蝠模型(19)缩小,授粉简化为花丛附近游荡,被攻击后蜇人中毒并死亡(AmbientAI)。
 * Java 端真身见 JavaEntityMap::CLASS_MAP(类为键)。
 */
class Bee extends Bat{
	/** @var Player|null 被激怒的目标(AmbientAI 蜇人) */
	public $angryTarget = null;
	public $stingTimer = -1;

	public $width = 0.7;
	public $length = 0.7;
	public $height = 0.6;

	public $dropExp = [1, 3];

	public function getName() : string{
		return "Bee";
	}

	public function initEntity(){
		parent::initEntity();
		$this->setMaxHealth(10);
		if($this->getHealth() > $this->getMaxHealth()){
			$this->setHealth($this->getMaxHealth());
		}
	}

	public function attack($damage, EntityDamageEvent $source){
		parent::attack($damage, $source);
		if(!$source->isCancelled() and $source instanceof EntityDamageByEntityEvent){
			$damager = $source->getDamager();
			if($damager instanceof Player){
				$this->angryTarget = $damager;
			}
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
