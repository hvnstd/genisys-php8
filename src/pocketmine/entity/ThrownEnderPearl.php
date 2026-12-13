<?php
namespace pocketmine\entity;

use pocketmine\level\format\FullChunk;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\Player;
use pocketmine\network\protocol\AddEntityPacket;

/**
 * 末影珍珠投掷物(集成裁决补齐):PE 借鸡蛋模型(82),Java 真身 ender_pearl。
 * 落地/撞墙时把投掷者传送到落点并扣 5 点生命(原版)。
 * Java 投掷者经 $javaOwner 会话引用回调(不持久化,重启后珍珠失效)。
 */
class ThrownEnderPearl extends Projectile{
	const NETWORK_ID = 82; //借鸡蛋

	public $width = 0.25;
	public $length = 0.25;
	public $height = 0.25;

	protected $gravity = 0.03;
	protected $drag = 0.01;

	/** @var \pocketmine\network\java\JavaSession|null */
	public $javaOwner = null;
	private $teleported = false;

	public function __construct(FullChunk $chunk, CompoundTag $nbt, ?Entity $shootingEntity = null){
		parent::__construct($chunk, $nbt, $shootingEntity);
	}

	public function onUpdate($currentTick){
		if($this->closed){
			return false;
		}
		$this->timings->startTiming();
		$hasUpdate = parent::onUpdate($currentTick);
		if($this->age > 1200 or $this->isCollided){
			$this->teleportOwner();
			$this->kill();
			$hasUpdate = true;
		}
		$this->timings->stopTiming();
		return $hasUpdate;
	}

	private function teleportOwner(){
		if($this->teleported){
			return;
		}
		$this->teleported = true;
		if($this->javaOwner !== null){
			$this->javaOwner->onEnderPearlLand($this->x, $this->y, $this->z, $this->level);
			return;
		}
		$owner = $this->shootingEntity;
		if($owner instanceof Player and $owner->isAlive() and !$owner->closed and $owner->getLevel() === $this->level){ //切维度/死亡后失效
			$owner->teleport(new \pocketmine\level\Position($this->x, $this->y, $this->z, $this->level));
			if($owner->isSurvival()){
				$owner->attack(5, new \pocketmine\event\entity\EntityDamageEvent($owner, \pocketmine\event\entity\EntityDamageEvent::CAUSE_FALL, 5));
			}
		}
	}

	public function spawnTo(Player $player){
		$pk = new AddEntityPacket();
		$pk->type = self::NETWORK_ID;
		$pk->eid = $this->getId();
		$pk->x = $this->x;
		$pk->y = $this->y;
		$pk->z = $this->z;
		$pk->speedX = $this->motionX;
		$pk->speedY = $this->motionY;
		$pk->speedZ = $this->motionZ;
		$pk->metadata = $this->dataProperties;
		$player->dataPacket($pk);
		parent::spawnTo($player);
	}
}
