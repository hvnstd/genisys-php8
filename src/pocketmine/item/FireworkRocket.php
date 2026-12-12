<?php

/*
 * PocketMine-iTX Genisys
 * @author PocketMine-iTX Team & iTX Technologies LLC.
 * @link http://mcper.cn
 *
*/

namespace pocketmine\item;

/**
 * 烟花火箭(canonical 1014,meta = 飞行时长 1-3)。
 * PE 端替身纸贴图+改名;右键:滑翔中加速(双端),地面放粒子烟花。
 * 爆炸效果/星形等原版 NBT 不做,只有 Flight。
 */
class FireworkRocket extends Item{

	public function __construct($meta = 1, $count = 1){
		parent::__construct(self::FIREWORK_ROCKET, max(1, min(3, (int)$meta)), $count, "Firework Rocket");
	}

	public function getFlight() : int{
		return max(1, min(3, (int)$this->getDamage()));
	}
}
