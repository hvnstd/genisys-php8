<?php

namespace pocketmine\item;

//回移植物品:canonical id 1023,PE 端借替身贴图+NBT 标记,Java 端真身。见 Item::PE_SUBSTITUTES。
use pocketmine\entity\Entity;
use pocketmine\math\Vector3;

class ChorusFruit extends Food{
	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::CHORUS_FRUIT, 0, $count, "Chorus Fruit");
	}
	public function getFoodRestore() : int{ return 4; }
	public function getSaturationRestore() : float{ return 2.4; }
	public function canBeConsumedBy(Entity $entity) : bool{ return true; } //满饥饿也能吃(传送)
	public function onConsume(Entity $human){
		parent::onConsume($human);
		//随机传送 ±8 格,找安全落点(脚下固体、头顶两格空气),最多试 16 次
		$level = $human->getLevel();
		if($level === null) return;
		for($i = 0; $i < 16; $i++){
			$x = (int)floor($human->x) + mt_rand(-8, 8);
			$z = (int)floor($human->z) + mt_rand(-8, 8);
			for($y = min(127, (int)$human->y + 8); $y > max(1, (int)$human->y - 8); $y--){
				if($level->getBlockIdAt($x, $y - 1, $z) !== 0
					and $level->getBlockIdAt($x, $y, $z) === 0
					and $level->getBlockIdAt($x, $y + 1, $z) === 0){
					$human->teleport(new Vector3($x + 0.5, $y, $z + 0.5));
					return;
				}
			}
		}
	}
}
