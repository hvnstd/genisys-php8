<?php

namespace pocketmine\item;

//回移植物品:canonical id 1022,PE 端借替身贴图+NBT 标记,Java 端真身。见 Item::PE_SUBSTITUTES。
use pocketmine\entity\Effect;
use pocketmine\entity\Entity;

class HoneyBottle extends Food{
	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::HONEY_BOTTLE, 0, $count, "Honey Bottle");
	}
	public function getMaxStackSize() : int{ return 16; }
	public function getFoodRestore() : int{ return 6; }
	public function getSaturationRestore() : float{ return 1.2; }
	public function canBeConsumedBy(Entity $entity) : bool{ return true; } //满饥饿也能喝(解毒)
	public function getResidue(){
		if($this->getCount() === 1){
			return Item::get(Item::GLASS_BOTTLE, 0, 1);
		}
		$new = clone $this;
		$new->count--;
		return $new; //多瓶堆叠时空瓶由 onConsume 塞回背包
	}
	public function onConsume(Entity $human){
		parent::onConsume($human);
		if($this->getCount() > 1 and $human instanceof \pocketmine\Player){
			$human->getInventory()->addItem(Item::get(Item::GLASS_BOTTLE, 0, 1));
		}
		$human->removeEffect(Effect::POISON); //蜂蜜瓶清除中毒
	}
}
