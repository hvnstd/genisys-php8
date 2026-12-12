<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_|  | | | | |  __/_____| |  | |  __/
 * |_|   \___| \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * PE 0.14 实体 NETWORK_ID → Java 1.19.2 entity type 注册表 id。
 * Java 注册表 id 惰性从 resources/java1.19.2/entities.json 的 internalId 解析。
 * 未映射的实体不同步(返回 null)。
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

	/** PE 0.14 NETWORK_ID => Java 1.19.2 entity type 名 */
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

	/**
	 * 变体实体(与本体共用 PE NETWORK_ID,按 id 为键的表装不下):
	 * 实体类短名 => Java 1.19.2 entity type 名。
	 * TODO(合并注意):JavaEntityMap 按实体类重构的包合并时,把这张表并入新键空间;
	 * 在此之前凋灵骷髅/流浪者/尸壳在 Java 端显示为骷髅/僵尸本体。
	 * 女巫 NETWORK_ID 45 独占,已在 PE_NETWORK 中(45 => witch),无需在此登记。
	 */
	const PE_CLASS_VARIANTS = [
		"WitherSkeleton" => "wither_skeleton",
		"Stray" => "stray",
		"Husk" => "husk",
	];

	public static function init(){
		if(self::$initialized){
			return;
		}
		self::$initialized = true;
		$file = Server::getInstance()->getFilePath() . "src/pocketmine/resources/java1.19.2/entities.json";
		$data = json_decode(file_get_contents($file), true);
		foreach($data as $e){
			if(isset($e["name"], $e["internalId"])){
				self::$javaIds[$e["name"]] = (int)$e["internalId"];
			}
		}
	}

	/**
	 * PE NETWORK_ID → Java 1.19.2 entity type 注册表 id;未映射返回 null
	 */
	public static function toJava(int $peNetworkId) : ?int{
		self::init();
		if(isset(self::$cache[$peNetworkId])){
			return self::$cache[$peNetworkId];
		}
		$name = self::PE_NETWORK[$peNetworkId] ?? null;
		$id = null;
		if($name !== null and isset(self::$javaIds[$name])){
			$id = self::$javaIds[$name];
		}
		return self::$cache[$peNetworkId] = $id;
	}
}
