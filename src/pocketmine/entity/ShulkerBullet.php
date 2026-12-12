<?php

namespace pocketmine\entity;

use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;

/**
 * 潜影贝浮空弹:PE 端借箭模型(80),Java 端真身 shulker_bullet。
 * 追踪由 ai/AmbientAI 每 5 tick 修正速度方向;命中伤害 4 + 迟缓
 * (原版漂浮效果本核心 Effect 表未收,降级为迟缓 10 秒)。
 */
class ShulkerBullet extends Projectile{
	const NETWORK_ID = 80; //借箭

	public $width = 0.3125;
	public $length = 0.3125;
	public $height = 0.3125;

	protected $gravity = 0.0;
	protected $drag = 0.0;

	protected $damage = 4;

	/** @var Player|null 追踪目标 */
	public $target = null;

	public function getName() : string{
		return "Shulker Bullet";
	}

	public function onUpdate($currentTick){
		if($this->closed){
			return false;
		}
		if($this->age > 600){ //30 秒自毁,防追踪弹永生
			$this->kill();
			return true;
		}
		return parent::onUpdate($currentTick);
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
