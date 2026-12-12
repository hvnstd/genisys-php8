<?php

/*
 * PocketMine-iTX Genisys
 * @author PocketMine-iTX Team & iTX Technologies LLC.
 * @link http://mcper.cn
 *
*/

namespace pocketmine\item;


//下界合金:canonical id 为内部 id(NETHERITE_SHOVEL),PE 端借钻石贴图+NBT 标记显示,Java 端真身。见 Item::PE_SUBSTITUTES。
class NetheriteShovel extends Tool{
	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::NETHERITE_SHOVEL, $meta, $count, "Netherite Shovel");
	}

	public function isShovel(){
		return Tool::TIER_NETHERITE;
	}
}
