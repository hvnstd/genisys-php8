<?php

namespace pocketmine\entity;

use pocketmine\item\Item as ItemItem;
use pocketmine\Player;

/**
 * 流浪商人:村民变体,PE 借村民模型(15),Java 真身 wandering_trader。
 * 交易系统未实现(村民交易整体缺失),右键给提示;约 40 分钟后消失(原版)。
 * 漫游由 CowAI 驱动(见 CowAI 条件)。
 */
class WanderingTrader extends Villager{

	public function getName() : string{
		return "Wandering Trader";
	}

	public function initEntity(){
		parent::initEntity();
		$this->setMaxHealth(20);
	}

	public function onUpdate($currentTick){
		if($this->age > 20 * 60 * 40){
			$this->close();
			return false;
		}
		return parent::onUpdate($currentTick);
	}

	public function interact(Player $player, ItemItem $item) : bool{
		$player->sendMessage("流浪商人:交易系统尚未实现");
		return true;
	}

	public function getDrops(){
		return [];
	}
}
