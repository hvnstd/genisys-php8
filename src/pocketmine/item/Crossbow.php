<?php
namespace pocketmine\item;

/*
 * 弩(回移植,1.14+ 内容)。canonical id 1013;PE 端借弓贴图+NBT 标记,
 * Java 端真身 crossbow。耐久 465。蓄力 1.25s 装填,装填状态存物品
 * NBT/标签 charged;多重射击/穿透/烟花弹药未实现。
 */
class Crossbow extends Tool{
	const MAX_DURABILITY = 465;
	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::CROSSBOW, $meta, $count, "Crossbow");
	}
}
