<?php
namespace pocketmine\item;

/*
 * 三叉戟(回移植,1.13+ 内容)。canonical id 1014;PE 端借钻石剑贴图+NBT
 * 标记,Java 端真身 trident。耐久 250,近战 9,投掷 8。无合成配方
 * (原版溺尸掉落,溺尸未实现,暂靠创造栏/命令获取)。
 * 激流/引雷/穿刺未实现;忠诚回收简化为命中后自动回手(见 entity\Trident)。
 */
class Trident extends Tool{
	const MAX_DURABILITY = 250;
	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::TRIDENT, $meta, $count, "Trident");
	}
}
