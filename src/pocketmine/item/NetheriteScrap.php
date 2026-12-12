<?php

/*
 * PocketMine-iTX Genisys
 * @author PocketMine-iTX Team & iTX Technologies LLC.
 * @link http://mcper.cn
 *
*/

namespace pocketmine\item;


class NetheriteScrap extends Item{
	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::NETHERITE_SCRAP, 0, $count, "Netherite Scrap");
	}
}
