<?php

namespace pocketmine\entity;

use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\Item as ItemItem;
use pocketmine\Player;

/**
 * 猪灵:PE 端借僵尸猪人模型(NETWORK_ID 36,金剑装备由 PigZombie::spawnTo 发),
 * Java 端真身 piglin(JavaEntityMap::CLASS_MAP 类为键)。
 * 中立规则:玩家穿任意金装备时不主动攻击;被攻击后记仇 angryUntil(所有猪灵共享仇恨简化为个体);
 * 以物易物在 ai/NetherAI(扔金锭换随机物品)。
 */
class Piglin extends PigZombie{

	public $width = 0.6;
	public $length = 0.6;
	public $height = 1.95;

	public $dropExp = [5, 5];

	/** @var float 记仇截止时间(microtime),0 = 中立 */
	public $angryUntil = 0.0;

	public function getName() : string{
		return "Piglin";
	}

	public function initEntity(){
		$this->setMaxHealth(16);
		parent::initEntity();
	}

	public function attack($damage, EntityDamageEvent $source){
		if($source instanceof EntityDamageByEntityEvent and $source->getDamager() instanceof Player){
			$this->angryUntil = microtime(true) + 30;
		}
		parent::attack($damage, $source);
	}

	public function getDrops(){
		$drops = [];
		if(mt_rand(0, 9) < 3){
			$drops[] = ItemItem::get(ItemItem::GOLDEN_SWORD, mt_rand(0, 30), 1);
		}
		if(mt_rand(0, 9) < 2){
			$drops[] = ItemItem::get(ItemItem::GOLD_INGOT, 0, 1);
		}
		return $drops;
	}
}
