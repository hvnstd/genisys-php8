<?php

namespace pocketmine\entity;

use pocketmine\item\Item as ItemItem;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\math\Vector3;
use pocketmine\Player;

/**
 * 潜影贝:借史莱姆模型(37),静止附着,受击传送,浮空弹见 ai/AmbientAI;掉潜影壳 canonical 1037(潜影盒来源)。
 * Java 端真身见 JavaEntityMap::CLASS_MAP(类为键)。
 */
class Shulker extends Monster{
	const NETWORK_ID = 37; //借史莱姆

	public $width = 1.0;
	public $length = 1.0;
	public $height = 1.0;

	public $dropExp = [5, 5];

	public function getName() : string{
		return "Shulker";
	}

	public function initEntity(){
		parent::initEntity();
		$this->setMaxHealth(30);
		if($this->getHealth() > $this->getMaxHealth()){
			$this->setHealth($this->getMaxHealth());
		}
	}

	public function attack($damage, EntityDamageEvent $source){
		parent::attack($damage, $source);
		//原版:受击有概率传送到附近方块表面(简化:随机偏移找落点)
		if(!$source->isCancelled() and $this->isAlive() and mt_rand(0, 3) === 0){
			for($i = 0; $i < 8; $i++){
				$x = $this->x + mt_rand(-8, 8);
				$z = $this->z + mt_rand(-8, 8);
				$y = $this->level->getHighestBlockAt((int) $x, (int) $z) + 1;
				if($y > 0 and $y < 127 and $this->level->getBlockIdAt((int) $x, $y, (int) $z) === 0){
					$this->teleport(new Vector3($x, $y, $z));
					break;
				}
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

	public function getDrops(){
		return mt_rand(0, 1) === 0 ? [ItemItem::get(ItemItem::SHULKER_SHELL, 0, 1)] : [];
	}
}
