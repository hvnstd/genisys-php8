<?php

namespace pocketmine\entity;

use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;

/**
 * 凋零头颅投射物:PE 端借箭模型(NETWORK_ID 80,Arrow 同款),
 * Java 端真身 wither_skull。命中附加凋零效果(Projectile::hitEffect* 通用字段),
 * 伤害由 Projectile 基础逻辑按 $damage 结算。
 */
class WitherSkull extends Projectile{

	const NETWORK_ID = 80;

	public $width = 0.3125;
	public $length = 0.3125;
	public $height = 0.3125;

	protected $damage = 8;
	protected $gravity = 0.01; //凋零头颅近直射

	public function getName() : string{
		return "WitherSkull";
	}

	public function onUpdate($currentTick){
		if($this->closed){
			return false;
		}
		$hasUpdate = parent::onUpdate($currentTick);
		if($this->age > 600 or $this->hadCollision){
			$this->kill(); //防落地头颅实体泄漏
			$hasUpdate = true;
		}
		return $hasUpdate;
	}

	protected function initEntity(){
		parent::initEntity();
		$this->hitEffectId = Effect::WITHER;
		$this->hitEffectDuration = 10 * 20;
		$this->hitEffectAmplifier = 1;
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
