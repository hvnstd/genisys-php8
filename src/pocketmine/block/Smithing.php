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
use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\Player;

/**
 * 锻造台升级逻辑(回移植,1.16 锻造台的 0.14 降级形态)。
 *
 * PE 0.14 客户端没有锻造台界面,降级方案为右键交互:
 * 玩家手持钻石装备右键锻造台(Workbench meta 1),服务端从背包
 * 扣 1 个下界合金锭,把手持装备原地升级为下界合金装备。
 * 升级是同一 Item 对象加 NBT 标记 + 改名,因此附魔、耐久损耗、
 * 玩家自定义名全部保留(与原版锻造台一致)。
 *
 * 物品表示约定(与物品回移植包对齐的接口面,集中在本类常量):
 * - 下界合金锭 = 铁锭 id 265 + NBT ByteTag "netherite"=1
 *   (或自定义名为下界合金锭/Netherite Ingot,兼容只有改名的来源)
 * - 下界合金装备 = 对应钻石装备 id + 同一 NBT 标记 + 改名
 * 若物品包采用不同约定,只改本类 INGOT_ID / MARKER_TAG / 名称表即可。
 */
class Smithing{

	/** NBT 标记键:ByteTag 1 = 下界合金真身 */
	const MARKER_TAG = "netherite";

	/** 下界合金锭借用的 PE 物品 id(铁锭贴图) */
	const INGOT_ID = Item::IRON_INGOT;

	/** 可升级的钻石装备:PE id => 升级后显示名 */
	const UPGRADES = [
		Item::DIAMOND_SWORD => "下界合金剑",
		Item::DIAMOND_SHOVEL => "下界合金锹",
		Item::DIAMOND_PICKAXE => "下界合金镐",
		Item::DIAMOND_AXE => "下界合金斧",
		Item::DIAMOND_HOE => "下界合金锄",
		Item::DIAMOND_HELMET => "下界合金头盔",
		Item::DIAMOND_CHESTPLATE => "下界合金胸甲",
		Item::DIAMOND_LEGGINGS => "下界合金护腿",
		Item::DIAMOND_BOOTS => "下界合金靴子",
	];

	/** 下界合金锭的认可自定义名(无 NBT 标记时的兼容识别) */
	const INGOT_NAMES = ["下界合金锭", "Netherite Ingot"];

	public static function hasMarker(Item $item) : bool{
		$tag = $item->getNamedTagEntry(self::MARKER_TAG);
		return $tag instanceof ByteTag and $tag->getValue() !== 0;
	}

	public static function isNetheriteIngot(Item $item) : bool{
		if($item->getId() !== self::INGOT_ID or $item->getCount() <= 0){
			return false;
		}
		return self::hasMarker($item)
			or in_array($item->getCustomName(), self::INGOT_NAMES, true);
	}

	public static function isUpgradable(Item $item) : bool{
		return isset(self::UPGRADES[$item->getId()]) and !self::hasMarker($item);
	}

	/**
	 * 把一件钻石装备原地升级为下界合金装备(保留附魔/耐久/自定义名)。
	 * 调用前应先 isUpgradable() 检查;本方法不扣材料。
	 */
	public static function upgradeItem(Item $item) : Item{
		$tag = $item->getNamedTag();
		if(!($tag instanceof CompoundTag)){
			$tag = new CompoundTag("", []);
		}
		$tag->{self::MARKER_TAG} = new ByteTag(self::MARKER_TAG, 1);
		$item->setNamedTag($tag);
		//玩家自己改过名的装备保留原名(原版锻造台行为),否则换下界合金名
		if(!$item->hasCustomName()){
			$item->setCustomName(self::UPGRADES[$item->getId()] ?? "下界合金装备");
		}
		return $item;
	}

	/**
	 * 右键锻造台入口:手持钻石装备 + 背包有下界合金锭 → 升级。
	 * 返回是否成功升级;失败原因直接提示玩家。
	 */
	public static function tryUpgrade(Player $player) : bool{
		$inventory = $player->getInventory();
		$held = $inventory->getItemInHand();

		if(!isset(self::UPGRADES[$held->getId()])){
			$player->sendMessage("§e锻造台:手持钻石装备右键,消耗 1 个下界合金锭升级为下界合金装备");
			return false;
		}
		if(self::hasMarker($held)){
			$player->sendMessage("§e这件装备已经是下界合金了");
			return false;
		}

		//找下界合金锭所在槽位(手持槽是钻石装备,不会误扣)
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

		$inventory->setItemInHand(self::upgradeItem(clone $held));
		$player->sendMessage("§a升级成功:" . self::UPGRADES[$held->getId()]);
		return true;
	}
}
