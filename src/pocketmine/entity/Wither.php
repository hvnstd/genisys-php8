<?php

namespace pocketmine\entity;

use pocketmine\item\Item as ItemItem;

/**
 * 凋灵 Boss:PE 端借恶魂模型(NETWORK_ID 41,体型偏大属预期降级),
 * Java 端真身 wither + Boss 血条(JavaSession::tickBossBars,本包自带最小实现)。
 * 血量 300,飞行+凋零头弹幕+半血阶段(加速/近战冲撞/箭矢减伤)在 ai/NetherAI。
 * 下界之星无对应物品(信标未实现),掉落暂以钻石+经验代替并注明。
 */
class Wither extends Ghast{

	public $width = 0.9;
	public $length = 0.9;
	public $height = 3.5;

	public $dropExp = [50, 50];

	public function getName() : string{
		return "Wither";
	}

	public function initEntity(){
		$this->setMaxHealth(300);
		parent::initEntity();
	}

	public function getDrops(){
		//TODO 下界之星 canonical 物品落地后替换
		return [
			ItemItem::get(ItemItem::DIAMOND, 0, 1),
		];
	}
}
