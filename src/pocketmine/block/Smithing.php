<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_|
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___| \__|_|  |_|_|_| |_|\___|     |_|  |_|_|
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

namespace pocketmine\block;

use pocketmine\item\Item;
use pocketmine\Player;

/**
 * 锻造台升级逻辑(回移植,1.16 锻造台的 0.14 降级形态)。
 *
 * PE 0.14 客户端没有锻造台界面,降级方案为右键交互:
 * 玩家手持钻石装备右键锻造台(Workbench meta 1),服务端从背包
 * 扣 1 个下界合金锭,把手持装备升级为下界合金装备。
 *
 * 物品身份以 canonical ID 为唯一真相(见 Item::PE_SUBSTITUTES):
 * 合金锭 = Item::NETHERITE_INGOT(1001),装备 = 1003-1011。
 * 升级产出 canonical 物品并搬运原 NBT(附魔/自定义名保留)与
 * 耐久损耗(meta),与原版锻造台一致;PE 端显示由
 * BinaryStream::putSlot 替身收口,Java 端走真身映射。
 * 无序合成升级(CraftingManager::registerNetherite)是另一条
 * 降级路径,不保留附魔/耐久;锻造台是保留属性的正规路径。
 */
class Smithing{

	/** 可升级的钻石装备:PE id => [canonical id, 显示名] */
	const UPGRADES = [
		Item::DIAMOND_SWORD => [Item::NETHERITE_SWORD, "下界合金剑"],
		Item::DIAMOND_SHOVEL => [Item::NETHERITE_SHOVEL, "下界合金锹"],
		Item::DIAMOND_PICKAXE => [Item::NETHERITE_PICKAXE, "下界合金镐"],
		Item::DIAMOND_AXE => [Item::NETHERITE_AXE, "下界合金斧"],
		Item::DIAMOND_HOE => [Item::NETHERITE_HOE, "下界合金锄"],
		Item::DIAMOND_HELMET => [Item::NETHERITE_HELMET, "下界合金头盔"],
		Item::DIAMOND_CHESTPLATE => [Item::NETHERITE_CHESTPLATE, "下界合金胸甲"],
		Item::DIAMOND_LEGGINGS => [Item::NETHERITE_LEGGINGS, "下界合金护腿"],
		Item::DIAMOND_BOOTS => [Item::NETHERITE_BOOTS, "下界合金靴子"],
	];

	public static function isNetheriteIngot(Item $item) : bool{
		return $item->getId() === Item::NETHERITE_INGOT and $item->getCount() > 0;
	}

	public static function isUpgradable(Item $item) : bool{
		return isset(self::UPGRADES[$item->getId()]);
	}

	public static function isNetheriteGear(Item $item) : bool{
		foreach(self::UPGRADES as $upgrade){
			if($upgrade[0] === $item->getId()){
				return true;
			}
		}
		return false;
	}

	/**
	 * 把一件钻石装备升级为 canonical 下界合金装备,
	 * 保留耐久损耗(meta)、附魔与自定义名(NBT 整体搬运)。
	 * 调用前应先 isUpgradable() 检查;本方法不扣材料。
	 */
	public static function upgradeItem(Item $item) : Item{
		$upgrade = self::UPGRADES[$item->getId()];
		$result = Item::get($upgrade[0], $item->getDamage(), $item->getCount());
		if($item->hasCompoundTag()){
			$result->setNamedTag(clone $item->getNamedTag());
		}
		return $result;
	}

	/**
	 * 右键锻造台入口(PE Player):手持钻石装备 + 背包有下界合金锭 → 升级。
	 * 返回是否成功升级;失败原因直接提示玩家。
	 */
	public static function tryUpgrade(Player $player) : bool{
		$inventory = $player->getInventory();
		$held = $inventory->getItemInHand();

		if(self::isNetheriteGear($held)){
			$player->sendMessage("§e这件装备已经是下界合金了");
			return false;
		}
		if(!self::isUpgradable($held)){
			$player->sendMessage("§e锻造台:手持钻石装备右键,消耗 1 个下界合金锭升级为下界合金装备");
			return false;
		}

		$ingotSlot = null;
		foreach($inventory->getContents() as $slot => $item){
			if(self::isNetheriteIngot($item)){
				$ingotSlot = $slot;
				break;
			}
		}
		if($ingotSlot === null and !$player->isCreative()){
			$player->sendMessage("§c背包里没有下界合金锭");
			return false;
		}

		if($ingotSlot !== null and !$player->isCreative()){
			$ingot = $inventory->getItem($ingotSlot);
			$ingot->setCount($ingot->getCount() - 1);
			$inventory->setItem($ingotSlot, $ingot);
		}

		$inventory->setItemInHand(self::upgradeItem($held));
		$player->sendMessage("§a升级成功:" . self::UPGRADES[$held->getId()][1]);
		return true;
	}
}
