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

/*
 * PocketMine-iTX Genisys
 * @author PocketMine-iTX Team & iTX Technologies LLC.
 * @link http://mcper.cn
 *
*/

namespace pocketmine\item;


//下界合金甲:护甲值同钻石(3/8/6/3);1.19.2 的韧性 3/件、击退抗性 0.1/件暂无属性通道,见 Armor::TIER_NETHERITE 处 TODO。
class NetheriteChestplate extends Armor{
	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::NETHERITE_CHESTPLATE, $meta, $count, "Netherite Chestplate");
	}

	public function getArmorTier(){
		return Armor::TIER_NETHERITE;
	}

	public function getArmorType(){
		return Armor::TYPE_CHESTPLATE;
	}

	public function getMaxDurability(){
		return 592;
	}

	public function getArmorValue(){
		return 8;
	}

	public function isChestplate(){
		return true;
	}
}
