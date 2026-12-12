<?php

namespace pocketmine\entity;

use pocketmine\item\Item as ItemItem;
use pocketmine\level\format\FullChunk;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\CompoundTag;

/**
 * 溺尸:僵尸变体,PE 借僵尸模型(32),Java 真身 drowned。
 * ZombieAI 以 NETWORK_ID 32 驱动近战;游泳追击与三叉戟投掷在 ai/DrownedAI。
 * 白天不燃烧(见 ZombieAI 燃烧判定)。NBT:HasTrident(byte,约15%生成时带)。
 */
class Drowned extends Zombie{

	public function __construct(FullChunk $chunk, CompoundTag $nbt){
		if(!isset($nbt->HasTrident)) $nbt->HasTrident = new ByteTag("HasTrident", mt_rand(1, 100) <= 15 ? 1 : 0);
		parent::__construct($chunk, $nbt);
	}

	public function getName() : string{
		return "Drowned";
	}

	public function hasTrident() : bool{
		return (int) $this->namedtag["HasTrident"] === 1;
	}

	public function getDrops(){
		$drops = parent::getDrops();
		if(mt_rand(1, 100) <= 11){
			$drops[] = ItemItem::get(ItemItem::GOLD_INGOT, 0, 1);
		}
		//带戟溺尸 25% 掉真三叉戟(canonical 1040,集成裁决替金锭替身)
		if($this->hasTrident() and mt_rand(1, 100) <= 25){
			$drops[] = ItemItem::get(ItemItem::TRIDENT, 0, 1);
		}
		return $drops;
	}
}
