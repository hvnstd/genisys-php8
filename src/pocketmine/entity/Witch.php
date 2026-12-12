<?php

/*
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 *
 */

namespace pocketmine\entity;

use pocketmine\item\Item as ItemItem;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;

/**
 * 女巫:PE 0.14 原生 NETWORK_ID 45,Java 映射表已有 45 => witch(此前为死映射)。
 * 行为在 ai/WitchAI:远程投掷喷溅药水,受伤/着火时喝治疗/抗火药水。
 */
class Witch extends Monster{
	const NETWORK_ID = 45;

	public $width = 0.6;
	public $length = 0.6;
	public $height = 1.95;

	public $dropExp = [5, 5];

	public function getName() : string{
		return "Witch";
	}

	public function initEntity(){
		$this->setMaxHealth(26);
		parent::initEntity();
	}

	public function spawnTo(Player $player){
		$pk = new AddEntityPacket();
		$pk->eid = $this->getId();
		$pk->type = Witch::NETWORK_ID;
		$pk->x = $this->x;
		$pk->y = $this->y;
		$pk->z = $this->z;
		$pk->speedX = $this->motionX;
		$pk->speedY = $this->motionY;
		$pk->speedZ = $this->motionZ;
		$pk->yaw = $this->yaw;
		$pk->pitch = $this->pitch;
		$pk->metadata = $this->dataProperties;
		$player->dataPacket($pk);

		parent::spawnTo($player);
	}

	public function getDrops(){
		$drops = [];
		//原版:0-2 件随机炼药材料
		$pool = [
			ItemItem::GLASS_BOTTLE,
			ItemItem::GLOWSTONE_DUST,
			ItemItem::GUNPOWDER,
			ItemItem::REDSTONE,
			ItemItem::SPIDER_EYE,
			ItemItem::STICK,
			ItemItem::SUGAR,
		];
		$count = mt_rand(0, 2);
		for($i = 0; $i < $count; $i++){
			$drops[] = ItemItem::get($pool[mt_rand(0, count($pool) - 1)], 0, 1);
		}
		return $drops;
	}
}
