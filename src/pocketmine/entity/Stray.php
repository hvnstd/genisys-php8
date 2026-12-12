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
use pocketmine\Player;

/**
 * 流浪者:骷髅变体。PE 端借骷髅模型(NETWORK_ID 34)+弓,
 * 射出的箭命中附加迟缓效果(见 ai/SkeletonAI 与 Projectile 的 hitEffect)。
 * Java 端真身 stray 需等 JavaEntityMap 按实体类重构后生效,
 * Java 端真身映射见 JavaEntityMap::CLASS_MAP(类为键)。
 */
class Stray extends Skeleton{

	public function getName() : string{
		return "Stray";
	}

	public function initEntity(){
		$this->setMaxHealth(20);
		parent::initEntity();
	}

	//spawnTo 沿用 Skeleton(骷髅模型+弓)

	public function getDrops(){
		$drops = [];
		if($this->lastDamageCause instanceof EntityDamageByEntityEvent and $this->lastDamageCause->getDamager() instanceof Player){
			$count = mt_rand(0, 2);
			if($count > 0){
				$drops[] = ItemItem::get(ItemItem::ARROW, 0, $count);
			}
			$count = mt_rand(0, 2);
			if($count > 0){
				$drops[] = ItemItem::get(ItemItem::BONE, 0, $count);
			}
			//原版掉迟缓之箭,核心无药箭物品,降级为普通箭(已在上方)
		}
		return $drops;
	}
}
