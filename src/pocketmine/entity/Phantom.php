<?php

namespace pocketmine\entity;

use pocketmine\item\Item as ItemItem;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;

/**
 * 幻翼:PE 借蝙蝠模型(19),Java 真身 phantom。
 * 行为在 ai/PhantomAI:高空盘旋 + 俯冲攻击;白天燃烧(原版)。
 */
class Phantom extends Monster{

	const NETWORK_ID = 19;

	public $width = 0.9;
	public $length = 0.9;
	public $height = 0.5;
	protected $gravity = 0;
	protected $drag = 0.02;
	public $dropExp = [5, 5];

	public function getName() : string{
		return "Phantom";
	}

	public function initEntity(){
		$this->setMaxHealth(20);
		parent::initEntity();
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
		//幻翼膜无对应物品,借羽毛替身(Java 端映射表无 phantom_membrane 时丢弃,见报告)
		return [ItemItem::get(ItemItem::FEATHER, 0, mt_rand(0, 1))];
	}
}
