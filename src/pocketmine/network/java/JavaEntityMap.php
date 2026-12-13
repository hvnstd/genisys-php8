<?php

/*
 * Java Edition interop layer.
 *
 * Architecture adapted from BigBrother by shoghicp (Shoghi Cervantes),
 * a PocketMine plugin that lets Java Edition clients join PocketMine
 * servers, licensed under the GNU Lesser General Public License v3
 * (LGPL-3.0). This implementation is a rewrite for Genisys (MCPE 0.14)
 * targeting Java Edition 1.19.2 (protocol 760); protocol fields were
 * cross-checked against BigBrother and minecraft-data. See README.md
 * in this directory for the full attribution notice.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_|  | | | | |  __/_____| |  | |  __/
 * |_|   \___| \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * PE 0.14 实体 → Java 1.19.2 entity type 注册表 id。
 * 主键是实体类(CLASS_MAP):新实体在 PE 端借已有模型(复用 NETWORK_ID)时,
 * Java 端按类映射到真身,不受借的 id 影响。未注册类依次兜底:
 * NETWORK_ID 表(PE_NETWORK)→ 父类注册。都查不到则不同步(返回 null)。
 * PE_NETWORK 同时是刷怪蛋 meta(=NETWORK_ID)与 Java 生物名的对照表。
 * Java 注册表 id 惰性从 resources/java1.19.2/entities.json 的 internalId 解析。
 *
 */

namespace pocketmine\network\java;

use pocketmine\Server;

class JavaEntityMap{

	/** @var bool */
	private static $initialized = false;
	/** @var int[] javaName => internalId */
	private static $javaIds = [];
	/** @var int[] peNetworkId => stateId */
	private static $cache = [];
	/** @var string[] 运行时注册的实体类 => Java 名(覆盖 CLASS_MAP) */
	private static $classMap = [];

	/**
	 * 实体类 => Java 1.19.2 entity type 名(主键表)。
	 * 新增实体(哪怕 PE 端借模型)在此加一行,或运行时 registerClass()。
	 */
	const CLASS_MAP = [
		"pocketmine\\entity\\Chicken" => "chicken",
		"pocketmine\\entity\\Cow" => "cow",
		"pocketmine\\entity\\Pig" => "pig",
		"pocketmine\\entity\\Sheep" => "sheep",
		"pocketmine\\entity\\Wolf" => "wolf",
		"pocketmine\\entity\\Villager" => "villager",
		"pocketmine\\entity\\Mooshroom" => "mooshroom",
		"pocketmine\\entity\\Squid" => "squid",
		"pocketmine\\entity\\Rabbit" => "rabbit",
		"pocketmine\\entity\\Bat" => "bat",
		"pocketmine\\entity\\IronGolem" => "iron_golem",
		"pocketmine\\entity\\SnowGolem" => "snow_golem",
		"pocketmine\\entity\\Ocelot" => "ocelot",
		"pocketmine\\entity\\Zombie" => "zombie",
		"pocketmine\\entity\\Creeper" => "creeper",
		"pocketmine\\entity\\Skeleton" => "skeleton",
		"pocketmine\\entity\\Spider" => "spider",
		"pocketmine\\entity\\PigZombie" => "zombified_piglin",
		"pocketmine\\entity\\Slime" => "slime",
		"pocketmine\\entity\\Enderman" => "enderman",
		"pocketmine\\entity\\Silverfish" => "silverfish",
		"pocketmine\\entity\\CaveSpider" => "cave_spider",
		"pocketmine\\entity\\Ghast" => "ghast",
		"pocketmine\\entity\\EnderDragon" => "ender_dragon",
		"pocketmine\\entity\\EndCrystal" => "end_crystal",
		"pocketmine\\entity\\LavaSlime" => "magma_cube",
		"pocketmine\\entity\\Blaze" => "blaze",
		"pocketmine\\entity\\ZombieVillager" => "zombie_villager",
		"pocketmine\\entity\\Item" => "item",
		"pocketmine\\entity\\PrimedTNT" => "tnt",
		"pocketmine\\entity\\FallingSand" => "falling_block",
		"pocketmine\\entity\\ThrownExpBottle" => "experience_bottle",
		"pocketmine\\entity\\XPOrb" => "experience_orb",
		"pocketmine\\entity\\FishingHook" => "fishing_bobber",
		"pocketmine\\entity\\Arrow" => "arrow",
		"pocketmine\\entity\\Snowball" => "snowball",
		"pocketmine\\entity\\Egg" => "egg",
		"pocketmine\\entity\\ThrownEnderPearl" => "ender_pearl",
		"pocketmine\\entity\\Painting" => "painting",
		"pocketmine\\entity\\Minecart" => "minecart",
		"pocketmine\\entity\\ThrownPotion" => "potion",
		"pocketmine\\entity\\Boat" => "boat",
		"pocketmine\\entity\\Lightning" => "lightning_bolt",
		"pocketmine\\entity\\MinecartHopper" => "hopper_minecart",
		"pocketmine\\entity\\MinecartTNT" => "tnt_minecart",
		"pocketmine\\entity\\MinecartChest" => "chest_minecart",
		//变体实体(与本体共用 PE NETWORK_ID,靠类为键区分真身)
		"pocketmine\\entity\\Witch" => "witch",
		"pocketmine\\entity\\AreaEffectCloud" => "area_effect_cloud",
		"pocketmine\\entity\\WitherSkeleton" => "wither_skeleton",
		"pocketmine\\entity\\Stray" => "stray",
		"pocketmine\\entity\\Husk" => "husk",
		//实体第二批(借模型,类为键显示真身)
		"pocketmine\\entity\\Horse" => "horse",
		"pocketmine\\entity\\Donkey" => "donkey",
		"pocketmine\\entity\\Mule" => "mule",
		"pocketmine\\entity\\ArmorStand" => "armor_stand",
		"pocketmine\\entity\\ItemFrame" => "item_frame",
		"pocketmine\\entity\\Phantom" => "phantom",
		"pocketmine\\entity\\Drowned" => "drowned",
		"pocketmine\\entity\\WanderingTrader" => "wandering_trader",
		"pocketmine\\entity\\Piglin" => "piglin",
		"pocketmine\\entity\\PiglinBrute" => "piglin_brute",
		"pocketmine\\entity\\Hoglin" => "hoglin",
		"pocketmine\\entity\\Strider" => "strider",
		"pocketmine\\entity\\Wither" => "wither",
		"pocketmine\\entity\\WitherSkull" => "wither_skull",
		"pocketmine\\entity\\Trident" => "trident",
		//实体第三批(氛围/海洋/末地,借模型)
		"pocketmine\\entity\\Shulker" => "shulker",
		"pocketmine\\entity\\ShulkerBullet" => "shulker_bullet",
		"pocketmine\\entity\\Bee" => "bee",
		"pocketmine\\entity\\Fox" => "fox",
		"pocketmine\\entity\\Cat" => "cat",
		"pocketmine\\entity\\Panda" => "panda",
		"pocketmine\\entity\\Parrot" => "parrot",
		"pocketmine\\entity\\PolarBear" => "polar_bear",
		"pocketmine\\entity\\Goat" => "goat",
		"pocketmine\\entity\\Axolotl" => "axolotl",
		"pocketmine\\entity\\Frog" => "frog",
		"pocketmine\\entity\\Tadpole" => "tadpole",
		"pocketmine\\entity\\Allay" => "allay",
		"pocketmine\\entity\\GlowSquid" => "glow_squid",
		"pocketmine\\entity\\Dolphin" => "dolphin",
		"pocketmine\\entity\\Turtle" => "turtle",
		"pocketmine\\entity\\Cod" => "cod",
		"pocketmine\\entity\\Salmon" => "salmon",
		"pocketmine\\entity\\Pufferfish" => "pufferfish",
		"pocketmine\\entity\\TropicalFish" => "tropical_fish",
		"pocketmine\\entity\\Endermite" => "endermite",
		"pocketmine\\entity\\Pillager" => "pillager",
		"pocketmine\\entity\\Vindicator" => "vindicator",
		"pocketmine\\entity\\Evoker" => "evoker",
		"pocketmine\\entity\\Ravager" => "ravager",
		"pocketmine\\entity\\Vex" => "vex",
		"pocketmine\\entity\\Warden" => "warden",
		"pocketmine\\entity\\Guardian" => "guardian",
		"pocketmine\\entity\\ElderGuardian" => "elder_guardian",
	];

	/** PE 0.14 NETWORK_ID => Java 1.19.2 entity type 名(兜底表 + 刷怪蛋 meta 对照) */
	const PE_NETWORK = [
		10 => "chicken",
		11 => "cow",
		12 => "pig",
		13 => "sheep",
		14 => "wolf",
		15 => "villager",
		16 => "mooshroom",
		17 => "squid",
		18 => "rabbit",
		19 => "bat",
		20 => "iron_golem",
		21 => "snow_golem",
		22 => "ocelot",
		32 => "zombie",
		33 => "creeper",
		34 => "skeleton",
		35 => "spider",
		36 => "zombified_piglin",
		37 => "slime",
		38 => "enderman",
		39 => "silverfish",
		40 => "cave_spider",
		41 => "ghast",
		42 => "magma_cube",
		43 => "blaze",
		44 => "zombie_villager",
		45 => "witch",
		64 => "item",
		65 => "tnt",
		66 => "falling_block",
		68 => "experience_bottle",
		69 => "experience_orb",
		77 => "fishing_bobber",
		80 => "arrow",
		81 => "snowball",
		82 => "egg",
		83 => "painting",
		84 => "minecart",
		86 => "potion",
		90 => "boat",
		93 => "lightning_bolt",
		96 => "hopper_minecart",
		97 => "tnt_minecart",
		98 => "chest_minecart",
	];


	public static function init(){
		if(self::$initialized){
			return;
		}
		$file = Server::getInstance()->getFilePath() . "src/pocketmine/resources/java1.19.2/entities.json";
		$data = json_decode(file_get_contents($file), true);
		if(!is_array($data)){
			throw new \RuntimeException("JavaEntityMap: failed to load $file");
		}
		self::$initialized = true;
		foreach($data as $e){
			if(isset($e["name"], $e["internalId"])){
				self::$javaIds[$e["name"]] = (int)$e["internalId"];
			}
		}
	}

	/**
	 * 运行时注册实体类 → Java 名(插件/新实体用,覆盖 CLASS_MAP 同名项)。
	 * $class 为全限定类名(不带前导反斜杠)。
	 */
	public static function registerClass(string $class, string $javaName){
		self::$classMap[ltrim($class, "\\")] = $javaName;
	}

	/**
	 * 实体 → Java entity type 名;未映射返回 null。
	 * 顺序:本类注册 → NETWORK_ID 兜底(借模型时 PE 端看到的那个)
	 * → 父类注册(子类未注册时继承父类真身)。
	 */
	public static function nameForEntity($entity) : ?string{
		$class = get_class($entity);
		$name = self::$classMap[$class] ?? self::CLASS_MAP[$class] ?? null;
		if($name !== null){
			return $name;
		}
		$name = self::PE_NETWORK[$entity::NETWORK_ID] ?? null;
		if($name !== null){
			return $name;
		}
		$parent = get_parent_class($class);
		while($parent !== false){
			$name = self::$classMap[$parent] ?? self::CLASS_MAP[$parent] ?? null;
			if($name !== null){
				return $name;
			}
			$parent = get_parent_class($parent);
		}
		return null;
	}

	/**
	 * 实体 → Java 1.19.2 entity type 注册表 id;未映射返回 null
	 */
	public static function toJavaForEntity($entity) : ?int{
		$name = self::nameForEntity($entity);
		return $name === null ? null : self::javaIdForName($name);
	}

	/**
	 * Java entity type 名 → 注册表 id;entities.json 没有返回 null
	 */
	public static function javaIdForName(string $javaName) : ?int{
		self::init();
		return self::$javaIds[$javaName] ?? null;
	}

	/**
	 * PE NETWORK_ID → Java entity type 名(刷怪蛋 meta 对照用);未映射返回 null
	 */
	public static function nameForNetworkId(int $peNetworkId) : ?string{
		return self::PE_NETWORK[$peNetworkId] ?? null;
	}

	/**
	 * Java entity type 名 → PE NETWORK_ID(刷怪蛋 meta 对照用);未映射返回 null。
	 * 注意:借模型的新实体不在此表,蛋的 meta 仍是被借 id 的原主人。
	 */
	public static function networkIdForName(string $javaName) : ?int{
		$networkId = array_search($javaName, self::PE_NETWORK, true);
		return $networkId === false ? null : (int)$networkId;
	}

	/**
	 * PE NETWORK_ID → Java 1.19.2 entity type 注册表 id;未映射返回 null。
	 * 保留给只有 id 没有实体对象的调用方;有实体对象请用 toJavaForEntity()。
	 */
	public static function toJava(int $peNetworkId) : ?int{
		if(array_key_exists($peNetworkId, self::$cache)){
			return self::$cache[$peNetworkId];
		}
		$name = self::PE_NETWORK[$peNetworkId] ?? null;
		$id = $name === null ? null : self::javaIdForName($name);
		return self::$cache[$peNetworkId] = $id;
	}
}
