<?php

/*
 * PocketMine-iTX Genisys
 * @author PocketMine-iTX Team & iTX Technologies LLC.
 * @link http://mcper.cn
 *
*/

namespace pocketmine\item;


//下界合金:canonical id 为内部 id(NETHERITE_AXE),PE 端借钻石贴图+NBT 标记显示,Java 端真身。见 Item::PE_SUBSTITUTES。
class NetheriteAxe extends Tool{
	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::NETHERITE_AXE, $meta, $count, "Netherite Axe");
	}

	public function isAxe(){
		return Tool::TIER_NETHERITE;
	}
}
