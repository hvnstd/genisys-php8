<?php

namespace pocketmine\entity;

use pocketmine\item\Item as ItemItem;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\network\protocol\MobEquipmentPacket;
use pocketmine\Player;

/**
 * 猪灵蛮兵:PE 端借僵尸猪人模型(36)+金斧装备,Java 端真身 piglin_brute。
 * 无条件敌对(金装备也不中立),血量 50,近战伤害高,见 ai/NetherAI。
 */
class PiglinBrute extends PigZombie{

	public $width = 0.6;
	public $length = 0.6;
	public $height = 1.95;

	public $dropExp = [20, 20];

	public function getName() : string{
		return "PiglinBrute";
	}

	public function initEntity(){
		$this->setMaxHealth(50);
		parent::initEntity();
	}

	public function spawnTo(Player $player){
		$pk = new AddEntityPacket();
		$pk->eid = $this->getId();
		$pk->type = PigZombie::NETWORK_ID;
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

		Monster::spawnTo($player);

		$pk = new MobEquipmentPacket();
		$pk->eid = $this->getId();
		$pk->item = new ItemItem(ItemItem::GOLDEN_AXE);
		$pk->slot = 0;
		$pk->selectedSlot = 0;
		$player->dataPacket($pk);
	}

	public function getDrops(){
		$drops = [];
		if(mt_rand(0, 9) < 3){
			$drops[] = ItemItem::get(ItemItem::GOLDEN_AXE, mt_rand(0, 30), 1);
		}
		return $drops;
	}
}
