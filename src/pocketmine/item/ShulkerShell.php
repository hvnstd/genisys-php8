<?php

/*
 * PocketMine-iTX Genisys
 * @author PocketMine-iTX Team & iTX Technologies LLC.
 * @link http://mcper.cn
 *
*/

namespace pocketmine\item;

//潜影壳(canonical 1015):潜影盒合成材料;潜影贝实体未实现,来源为创造/命令
class ShulkerShell extends Item{
	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::SHULKER_SHELL, $meta, $count, "Shulker Shell");
	}
}
