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

/**
 * 尸壳:僵尸变体。PE 端借僵尸模型(NETWORK_ID 32),
 * 白天不燃烧,命中附加饥饿效果(见 ai/ZombieAI)。
 * ZombieAI 以 NETWORK_ID == 32 识别目标,尸壳自动被其驱动。
 * Java 端真身 husk 需等 JavaEntityMap 按实体类重构后生效,
 * Java 端真身映射见 JavaEntityMap::CLASS_MAP(类为键)。
 */
class Husk extends Zombie{

	public function getName() : string{
		return "Husk";
	}

	//spawnTo / getDrops 沿用 Zombie(僵尸模型,腐肉等掉落与原版一致)
}
