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

use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\item\Item as ItemItem;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\network\protocol\MobEquipmentPacket;
use pocketmine\Player;

/**
 * 凋灵骷髅:骷髅变体。PE 端借骷髅模型(NETWORK_ID 34),手持石剑近战,
 * 命中附加凋零效果(见 ai/SkeletonAI 的近战分支)。
 * Java 端真身 wither_skeleton 需等 JavaEntityMap 按实体类重构后生效,
 * Java 端真身映射见 JavaEntityMap::CLASS_MAP(类为键)。
 */
class WitherSkeleton extends Skeleton{

	public $height = 2.4;

	public function getName() : string{
		return "Wither Skeleton";
	}

	public function initEntity(){
		$this->setMaxHealth(20);
		parent::initEntity();
	}

	public function spawnTo(Player $player){
		$pk = new AddEntityPacket();
		$pk->eid = $this->getId();
		$pk->type = Skeleton::NETWORK_ID;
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

		//跳过 Skeleton::spawnTo 的弓,改发石剑;直接走 Living/Entity 的 spawnTo
		Monster::spawnTo($player);

		$pk = new MobEquipmentPacket();
		$pk->eid = $this->getId();
		$pk->item = new ItemItem(ItemItem::STONE_SWORD);
		$pk->slot = 0;
		$pk->selectedSlot = 0;
		$player->dataPacket($pk);
	}

	public function getDrops(){
		$drops = [];
		if($this->lastDamageCause instanceof EntityDamageByEntityEvent and $this->lastDamageCause->getDamager() instanceof Player){
			$count = mt_rand(0, 1);
			if($count > 0){
				$drops[] = ItemItem::get(ItemItem::COAL, 0, $count);
			}
			$count = mt_rand(0, 2);
			if($count > 0){
				$drops[] = ItemItem::get(ItemItem::BONE, 0, $count);
			}
			if(mt_rand(0, 39) === 0){ //原版 2.5% 掉凋灵骷髅头(meta 1)
				$drops[] = ItemItem::get(ItemItem::SKULL, 1, 1);
			}
			if(mt_rand(0, 11) === 0){ //原版 8.5% 掉石剑(此处不带耐久损耗)
				$drops[] = ItemItem::get(ItemItem::STONE_SWORD, 0, 1);
			}
		}
		return $drops;
	}
}
