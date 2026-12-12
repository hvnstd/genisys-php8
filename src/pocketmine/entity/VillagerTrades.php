<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_)
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | |  __/_____| |  | |  __/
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
*/

namespace pocketmine\entity;

use pocketmine\item\enchantment\Enchantment;
use pocketmine\item\Item;

/**
 * 村民交易表(canonical 内容集,双端共用同一份定义)。
 *
 * 职业沿用 0.14 的 5 种外观职业,生成时固定(工作站绑定简化版:
 * 不做寻路认领工作站,职业名/工作站名仅用于展示)。每级解锁
 * 2 条交易,绿宝石为货币。交易条目格式:
 *   ["buy" => [id, meta, count], "buy2" => [id, meta, count]|null,
 *    "sell" => [id, meta, count], "ench" => [附魔id, 等级]|null,
 *    "maxUses" => int, "xp" => int(村民经验), "level" => 解锁等级]
 * sell 带 ench 时为附魔书(图书管理员),附魔在村民首次生成交易时
 * 随机抽定并存入村民 NBT,同一村民终身不变(与原版一致)。
 */
class VillagerTrades{

	const PROFESSION_NAMES = [
		Villager::PROFESSION_FARMER => "Farmer",
		Villager::PROFESSION_LIBRARIAN => "Librarian",
		Villager::PROFESSION_PRIEST => "Cleric",
		Villager::PROFESSION_BLACKSMITH => "Blacksmith",
		Villager::PROFESSION_BUTCHER => "Butcher",
	];

	/** 职业对应工作站(展示用;绑定为简化版,不做认领) */
	const WORKSTATIONS = [
		Villager::PROFESSION_FARMER => "Composter",
		Villager::PROFESSION_LIBRARIAN => "Lectern",
		Villager::PROFESSION_PRIEST => "Brewing Stand",
		Villager::PROFESSION_BLACKSMITH => "Smithing Table",
		Villager::PROFESSION_BUTCHER => "Smoker",
	];

	/** 等级 -> 升级所需累计村民经验(原版阈值) */
	const LEVEL_XP = [1 => 0, 2 => 10, 3 => 70, 4 => 150, 5 => 250];

	public static function levelForXp(int $xp) : int{
		$level = 1;
		foreach(self::LEVEL_XP as $l => $need){
			if($xp >= $need){
				$level = $l;
			}
		}
		return $level;
	}

	/**
	 * 图书管理员附魔书候选池:含宝藏附魔经验修补(TYPE_MENDING),
	 * 这是修补书的正规来源(图腾包遗留项)。权重:修补与其它同权,
	 * 高等级图书管理员(4 级起)池子更偏宝藏/高等级。
	 * 返回 [附魔id, 等级]。
	 */
	public static function randomBookEnchantment(bool $treasureBiased) : array{
		$pool = [
			Enchantment::TYPE_ARMOR_PROTECTION,
			Enchantment::TYPE_WEAPON_SHARPNESS,
			Enchantment::TYPE_MINING_EFFICIENCY,
			Enchantment::TYPE_MINING_DURABILITY,
			Enchantment::TYPE_BOW_POWER,
			Enchantment::TYPE_MENDING,
		];
		if($treasureBiased){
			$pool[] = Enchantment::TYPE_MENDING;
			$pool[] = Enchantment::TYPE_MINING_SILK_TOUCH;
			$pool[] = Enchantment::TYPE_WEAPON_LOOTING;
			$pool[] = Enchantment::TYPE_MINING_FORTUNE;
		}
		$id = $pool[mt_rand(0, count($pool) - 1)];
		$max = max(1, Enchantment::getEnchantMaxLevel($id));
		$lvl = $treasureBiased ? mt_rand(max(1, $max - 1), $max) : mt_rand(1, $max);
		return [$id, $lvl];
	}

	/**
	 * 某职业全部交易(1-5 级)。$bookEnch 为该村民抽定的附魔书
	 * [[id,lvl] 1级书, [id,lvl] 4级书],由 Villager 持久化传入。
	 */
	public static function offersFor(int $profession, array $bookEnch) : array{
		$E = Item::EMERALD;
		$book1 = $bookEnch[0] ?? [Enchantment::TYPE_MENDING, 1];
		$book4 = $bookEnch[1] ?? [Enchantment::TYPE_MENDING, 1];
		switch($profession){
			case Villager::PROFESSION_FARMER:
				return [
					self::t([Item::WHEAT, 0, 20], null, [$E, 0, 1], 16, 2, 1),
					self::t([$E, 0, 1], null, [Item::BREAD, 0, 6], 16, 1, 1),
					self::t([Item::POTATO, 0, 26], null, [$E, 0, 1], 16, 5, 2),
					self::t([$E, 0, 1], null, [Item::PUMPKIN_PIE, 0, 4], 12, 5, 2),
					self::t([Item::CARROT, 0, 22], null, [$E, 0, 1], 16, 10, 3),
					self::t([$E, 0, 1], null, [Item::COOKIE, 0, 18], 12, 10, 3),
					self::t([Item::PUMPKIN, 0, 6], null, [$E, 0, 1], 12, 15, 4),
					self::t([$E, 0, 3], null, [Item::CAKE, 0, 1], 12, 15, 4),
					self::t([Item::MELON_BLOCK, 0, 4], null, [$E, 0, 1], 12, 30, 5),
					self::t([$E, 0, 3], null, [Item::GOLDEN_CARROT, 0, 3], 12, 30, 5),
				];
			case Villager::PROFESSION_LIBRARIAN:
				return [
					self::t([Item::PAPER, 0, 24], null, [$E, 0, 1], 16, 2, 1),
					self::t([$E, 0, 5], [Item::BOOK, 0, 1], [Item::ENCHANTED_BOOK, 0, 1], 12, 5, 1, $book1),
					self::t([Item::BOOK, 0, 4], null, [$E, 0, 1], 12, 5, 2),
					self::t([$E, 0, 9], null, [Item::BOOKSHELF, 0, 1], 12, 5, 2),
					self::t([Item::GLASS, 0, 4], null, [$E, 0, 1], 16, 10, 3),
					self::t([$E, 0, 4], null, [Item::COMPASS, 0, 1], 12, 10, 3),
					self::t([$E, 0, 8], [Item::BOOK, 0, 1], [Item::ENCHANTED_BOOK, 0, 1], 12, 15, 4, $book4),
					self::t([$E, 0, 5], null, [Item::CLOCK, 0, 1], 12, 15, 4),
					self::t([$E, 0, 20], null, [Item::ENCHANTED_BOOK, 0, 1], 3, 30, 5, [Enchantment::TYPE_MENDING, 1]),
					self::t([$E, 0, 1], null, [Item::BOOK, 0, 1], 12, 30, 5),
				];
			case Villager::PROFESSION_PRIEST:
				return [
					self::t([Item::ROTTEN_FLESH, 0, 32], null, [$E, 0, 1], 16, 2, 1),
					self::t([$E, 0, 1], null, [Item::REDSTONE, 0, 2], 12, 1, 1),
					self::t([Item::GOLD_INGOT, 0, 3], null, [$E, 0, 1], 12, 5, 2),
					self::t([$E, 0, 1], null, [Item::DYE, 4, 1], 12, 5, 2), //青金石
					self::t([Item::RABBIT_FOOT, 0, 1], null, [$E, 0, 1], 12, 10, 3),
					self::t([$E, 0, 4], null, [Item::GLOWSTONE, 0, 1], 12, 10, 3),
					self::t([Item::GLASS, 0, 4], null, [$E, 0, 1], 16, 15, 4),
					self::t([$E, 0, 5], null, [Item::BOTTLE_O_ENCHANTING, 0, 1], 12, 15, 4),
					self::t([$E, 0, 4], null, [Item::GOLDEN_CARROT, 0, 3], 12, 30, 5),
					self::t([$E, 0, 6], null, [Item::GLISTERING_MELON, 0, 3], 12, 30, 5),
				];
			case Villager::PROFESSION_BLACKSMITH:
				return [
					self::t([Item::COAL, 0, 15], null, [$E, 0, 1], 16, 2, 1),
					self::t([$E, 0, 1], null, [Item::IRON_AXE, 0, 1], 12, 1, 1),
					self::t([Item::IRON_INGOT, 0, 4], null, [$E, 0, 1], 12, 5, 2),
					self::t([$E, 0, 7], null, [Item::IRON_SWORD, 0, 1], 12, 5, 2),
					self::t([Item::FLINT, 0, 24], null, [$E, 0, 1], 16, 10, 3),
					self::t([$E, 0, 4], null, [Item::CHAIN_CHESTPLATE, 0, 1], 12, 10, 3),
					self::t([Item::DIAMOND, 0, 1], null, [$E, 0, 1], 12, 15, 4),
					self::t([$E, 0, 13], null, [Item::DIAMOND_PICKAXE, 0, 1], 3, 15, 4),
					self::t([$E, 0, 21], null, [Item::DIAMOND_CHESTPLATE, 0, 1], 3, 30, 5),
					self::t([$E, 0, 8], null, [Item::IRON_HOE, 0, 1], 12, 30, 5),
				];
			case Villager::PROFESSION_BUTCHER:
			default:
				return [
					self::t([Item::RAW_CHICKEN, 0, 14], null, [$E, 0, 1], 16, 2, 1),
					self::t([$E, 0, 1], null, [Item::COOKED_PORKCHOP, 0, 5], 16, 1, 1),
					self::t([Item::RAW_PORKCHOP, 0, 7], null, [$E, 0, 1], 16, 5, 2),
					self::t([$E, 0, 1], null, [Item::COOKED_CHICKEN, 0, 8], 16, 5, 2),
					self::t([Item::RAW_BEEF, 0, 10], null, [$E, 0, 1], 16, 10, 3),
					self::t([$E, 0, 1], null, [Item::STEAK, 0, 5], 16, 10, 3),
					self::t([Item::LEATHER, 0, 6], null, [$E, 0, 1], 12, 15, 4),
					self::t([$E, 0, 1], null, [Item::COOKED_RABBIT, 0, 3], 12, 15, 4),
					self::t([Item::RAW_RABBIT, 0, 4], null, [$E, 0, 1], 12, 30, 5),
					self::t([$E, 0, 2], null, [Item::EGG, 0, 16], 12, 30, 5),
				];
		}
	}

	private static function t(array $buy, ?array $buy2, array $sell, int $maxUses, int $xp, int $level, ?array $ench = null) : array{
		return [
			"buy" => $buy, "buy2" => $buy2, "sell" => $sell,
			"ench" => $ench, "maxUses" => $maxUses, "xp" => $xp, "level" => $level,
		];
	}

	/** 交易条目 -> PE Item(sell 附魔书带 ench NBT) */
	public static function sellItem(array $offer) : Item{
		$s = $offer["sell"];
		$item = Item::get($s[0], $s[1], $s[2]);
		if(!empty($offer["ench"])){
			$ench = Enchantment::getEnchantment((int)$offer["ench"][0]);
			if($ench !== null){
				$ench->setLevel((int)$offer["ench"][1]);
				$item->addEnchantment($ench);
			}
		}
		return $item;
	}

	public static function itemLabel(array $spec, ?array $ench = null) : string{
		$item = Item::get($spec[0], $spec[1], 1);
		$name = $item->getName();
		if($ench !== null){
			$name .= " (" . self::enchLabel((int)$ench[0], (int)$ench[1]) . ")";
		}
		return $spec[2] . "x " . $name;
	}

	public static function enchLabel(int $id, int $lvl) : string{
		$names = [
			Enchantment::TYPE_ARMOR_PROTECTION => "Protection",
			Enchantment::TYPE_WEAPON_SHARPNESS => "Sharpness",
			Enchantment::TYPE_WEAPON_LOOTING => "Looting",
			Enchantment::TYPE_MINING_EFFICIENCY => "Efficiency",
			Enchantment::TYPE_MINING_SILK_TOUCH => "Silk Touch",
			Enchantment::TYPE_MINING_DURABILITY => "Unbreaking",
			Enchantment::TYPE_MINING_FORTUNE => "Fortune",
			Enchantment::TYPE_BOW_POWER => "Power",
			Enchantment::TYPE_MENDING => "Mending",
		];
		return ($names[$id] ?? ("Enchant#" . $id)) . " " . $lvl;
	}
}
