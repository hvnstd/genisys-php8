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

namespace pocketmine\item;

use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\CompoundTag;

/**
 * 不死图腾(回移植,1.11+ 内容,0.14 核心没有)。
 *
 * 载体设计(canonical = 服务器内容集,双端不同表示):
 * - PE 端:借金苹果贴图。物品 id 322 + meta 2(meta 0=金苹果,1=附魔金苹果,
 *   2 原版未用)+ NBT 标记 genisysTotem + 自定义名 "Totem of Undying"。
 *   meta 载体保证经过容器/掉落/存档/Java 槽位往返都不丢身份;
 *   NBT 标记是第二重身份(插件/命令可用),任一命中即视为图腾。
 * - Java 端:JavaBlockMap 把 (322, meta 2) 映射为 totem_of_undying 真身,
 *   反向写回 (322, 2)。见 JavaBlockMap::peItemName/javaNameToPeItem。
 *
 * 本类不是注册物品类(Item::$list[322] 仍是 GoldenApple,meta 2 的
 * 不可食用/堆叠上限 1 在 GoldenApple 里特判),只是工厂 + 身份判定。
 * 获取:/give <player> 322 1 2,或创造物品栏,或 TotemOfUndying::create()。
 */
class TotemOfUndying{

	/** 载体 meta(322 金苹果的未用 meta) */
	const META = 2;

	/** NBT 标记键名(ByteTag 1) */
	const MARKER = "genisysTotem";

	/** PE 端显示名 */
	const DISPLAY_NAME = "Totem of Undying";

	/**
	 * 造一个带标记与改名的图腾(PE 形态;Java 端经映射显示真身)
	 */
	public static function create(int $count = 1) : Item{
		$item = Item::get(Item::GOLDEN_APPLE, self::META, $count);
		$nbt = new CompoundTag("", []);
		$nbt->{self::MARKER} = new ByteTag(self::MARKER, 1);
		$item->setNamedTag($nbt);
		$item->setCustomName(self::DISPLAY_NAME);
		return $item;
	}

	/**
	 * 是否图腾:meta 载体或 NBT 标记任一命中。
	 * 注意普通金苹果改名成 "Totem of Undying" 不算(名字不是身份)。
	 */
	public static function isTotem(?Item $item) : bool{
		if($item === null or $item->getId() !== Item::GOLDEN_APPLE or $item->getCount() <= 0){
			return false;
		}
		if($item->getDamage() === self::META){
			return true;
		}
		$tag = $item->getNamedTagEntry(self::MARKER);
		return $tag !== null and (int)$tag->getValue() > 0;
	}
}
