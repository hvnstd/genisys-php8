<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 *
 *
*/

namespace pocketmine\inventory;

use pocketmine\math\Vector3;
use pocketmine\network\Network;
use pocketmine\network\protocol\ContainerClosePacket;
use pocketmine\network\protocol\ContainerOpenPacket;
use pocketmine\Player;

abstract class ContainerInventory extends BaseInventory{

	/**
	 * 库存变化通知邻近比较器重算(比较器读容器满度)。
	 * 比较器可直接贴容器,也可隔一格实心方块读,所以 1 格与 2 格邻居都通知;
	 * 只通知比较器本身(onUpdate NORMAL 会排 2 tick 重算),不惊动其它红石。
	 */
	public function onSlotChange($index, $before, $send){
		parent::onSlotChange($index, $before, $send);
		$holder = $this->getHolder();
		if(!($holder instanceof \pocketmine\level\Position) or $holder->getLevel() === null){
			return;
		}
		$level = $holder->getLevel();
		foreach([[1,0,0],[-1,0,0],[0,1,0],[0,-1,0],[0,0,1],[0,0,-1]] as $d){
			for($dist = 1; $dist <= 2; $dist++){
				$block = $level->getBlock(new Vector3($holder->x + $d[0] * $dist, $holder->y + $d[1] * $dist, $holder->z + $d[2] * $dist));
				if($block instanceof \pocketmine\block\Comparator){
					$block->onUpdate(\pocketmine\level\Level::BLOCK_UPDATE_NORMAL);
				}
			}
		}
	}

	public function onOpen(Player $who){
		parent::onOpen($who);
		$pk = new ContainerOpenPacket();
		$pk->windowid = $who->getWindowId($this);
		$pk->type = $this->getType()->getNetworkType();
		$pk->slots = $this->getSize();
		$holder = $this->getHolder();
		if($holder instanceof Vector3){
			$pk->x = $holder->getX();
			$pk->y = $holder->getY();
			$pk->z = $holder->getZ();
		}else{
			$pk->x = $pk->y = $pk->z = 0;
		}

		$who->dataPacket($pk);

		$this->sendContents($who);
	}

	public function onClose(Player $who){
		$pk = new ContainerClosePacket();
		$pk->windowid = $who->getWindowId($this);
		$who->dataPacket($pk);
		parent::onClose($who);
	}
}