<?php

namespace pocketmine\entity;

use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\level\Explosion;
use pocketmine\level\Position;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;

/**
 * 末地水晶:Java 端真身 end_crystal,PE 端借 PrimedTNT 模型
 * (NETWORK_ID 与 PrimedTNT 相同,靠 CLASS_MAP 区分 Java 显示)。
 * 被打爆时爆炸;存活期间给末影龙回血(见 EnderDragon::onUpdate)。
 * 治疗光束双端省略。
 */
class EndCrystal extends Creature{
	const NETWORK_ID = 65; //借 PrimedTNT

	public $width = 2;
	public $length = 2;
	public $height = 2;

	protected $gravity = 0;
	protected $drag = 0;

	public function getName() : string{
		return "End Crystal";
	}

	public function initEntity(){
		$this->setMaxHealth(1);
		parent::initEntity();
	}

	public function spawnTo(Player $player){
		$pk = new AddEntityPacket();
		$pk->eid = $this->getId();
		$pk->type = self::NETWORK_ID;
		$pk->x = $this->x;
		$pk->y = $this->y;
		$pk->z = $this->z;
		$pk->speedX = 0;
		$pk->speedY = 0;
		$pk->speedZ = 0;
		$pk->yaw = 0;
		$pk->pitch = 0;
		$pk->metadata = $this->dataProperties;
		$player->dataPacket($pk);
		parent::spawnTo($player);
	}

	public function attack($damage, EntityDamageEvent $source){
		if($source->isCancelled() or !$this->isAlive()){
			return;
		}
		//任意伤害即爆(原版 1 血);先从战斗状态销账,防重进末地重复刷
		EnderDragon::onCrystalDestroyed($this->level, (float)$this->x, (float)$this->z);
		$this->kill(); //先死再爆,防相邻水晶连锁递归
		$ex = new Explosion(new Position($this->x, $this->y, $this->z, $this->level), 3.0, $this);
		$ex->explode();
	}

	public function onUpdate($currentTick){
		if($this->closed or !$this->isAlive()){
			return parent::onUpdate($currentTick);
		}
		$tickDiff = $currentTick - $this->lastUpdate;
		$this->lastUpdate = $currentTick;
		if($tickDiff > 0){
			//效果 tick 子集:不走 entityBaseTick(无重力/碰撞),但效果要结算
			foreach($this->getEffects() as $effect){
				if($effect->canTick()){
					$effect->applyEffect($this);
				}
				$effect->setDuration($effect->getDuration() - $tickDiff);
				if($effect->getDuration() <= 0){
					$this->removeEffect($effect->getId());
				}
			}
			if($this->noDamageTicks > 0){
				$this->noDamageTicks = max(0, $this->noDamageTicks - $tickDiff);
			}
		}
		return true;
	}

	public function getDrops(){
		return [];
	}
}
