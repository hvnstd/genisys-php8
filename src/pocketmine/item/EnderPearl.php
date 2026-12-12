<?php

namespace pocketmine\item;

/**
 * 末影珍珠:canonical id 1013,PE 线缆替身为原生 368,Java 真身 ender_pearl。
 * 投掷传送未实现(无对应弹射物),当前为末影之眼合成材料/收藏品。
 */
class EnderPearl extends Item{
	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::ENDER_PEARL, 0, $count, "Ender Pearl");
	}
}
