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
 * 最小化 1.19.2 registry codec(自定义内容,vanilla 客户端按服务器 codec 解释):
 * - dimension_type 只含 minecraft:overworld,且 height=128/min_y=0 与 PE 0.14 世界一致
 *   → 客户端只向我们索要 8 个区块段而非 vanilla 的 24 段
 * - worldgen/biome 只含 minecraft:plains(全图单 biome,区块 palette 恒 0)
 * - chat_type 最小一条
 *
 */

namespace pocketmine\network\java;

class JavaCodec{

	/**
	 * PE 0.14 biome id => [Java 1.19.2 名, precipitation, temperature, downfall]
	 * 名称对照 PC 1.8 时代 biome id 语义;未知 id 兜底 plains
	 */
	const PE_BIOMES = [
		0 => ["ocean", "rain", 0.5, 0.5],
		1 => ["plains", "rain", 0.8, 0.4],
		2 => ["desert", "none", 2.0, 0.0],
		3 => ["windswept_hills", "rain", 0.2, 0.3],
		4 => ["forest", "rain", 0.7, 0.8],
		5 => ["taiga", "rain", 0.25, 0.8],
		6 => ["swamp", "rain", 0.8, 0.9],
		7 => ["river", "rain", 0.5, 0.5],
		8 => ["nether_wastes", "none", 2.0, 0.0],
		9 => ["the_end", "none", 0.5, 0.5],
		10 => ["frozen_ocean", "snow", 0.0, 0.5],
		11 => ["frozen_river", "snow", 0.0, 0.5],
		12 => ["snowy_plains", "snow", 0.0, 0.5],
		13 => ["snowy_plains", "snow", 0.0, 0.5],
		14 => ["mushroom_fields", "rain", 0.9, 1.0],
		15 => ["mushroom_fields", "rain", 0.9, 1.0],
		16 => ["beach", "rain", 0.8, 0.4],
		17 => ["desert", "none", 2.0, 0.0],
		18 => ["forest", "rain", 0.7, 0.8],
		19 => ["taiga", "rain", 0.25, 0.8],
		20 => ["windswept_hills", "rain", 0.2, 0.3],
		21 => ["jungle", "rain", 0.95, 0.9],
		22 => ["jungle", "rain", 0.95, 0.9],
		23 => ["jungle", "rain", 0.95, 0.9],
		24 => ["deep_ocean", "rain", 0.5, 0.5],
		25 => ["stony_shore", "rain", 0.2, 0.3],
		26 => ["snowy_beach", "snow", 0.05, 0.3],
		27 => ["birch_forest", "rain", 0.6, 0.6],
		28 => ["birch_forest", "rain", 0.6, 0.6],
		29 => ["dark_forest", "rain", 0.7, 0.8],
		30 => ["snowy_taiga", "snow", -0.5, 0.4],
		31 => ["snowy_taiga", "snow", -0.5, 0.4],
		32 => ["old_growth_pine_taiga", "rain", 0.3, 0.8],
		33 => ["old_growth_pine_taiga", "rain", 0.3, 0.8],
		34 => ["windswept_hills", "rain", 0.2, 0.3],
		35 => ["savanna", "none", 2.0, 0.0],
		36 => ["savanna_plateau", "none", 2.0, 0.0],
		37 => ["badlands", "none", 2.0, 0.0],
		38 => ["badlands", "none", 2.0, 0.0],
		39 => ["badlands", "none", 2.0, 0.0],
	];

	/** @var string[]|null 注册顺序(去重)的 Java biome 名,索引 = codec id */
	private static $biomeOrder = null;

	/**
	 * @return string 完整 registry codec 的网络 NBT 字节
	 */
	public static function build() : string{
		$biomeEntries = [];
		foreach(self::biomeOrder() as $i => $name){
			$def = self::biomeDef($name);
			$biomeEntries[] = self::entry("minecraft:" . $name, $i, self::biomeElement($name, $def[1], $def[2], $def[3]));
		}
		return JavaNbt::writeRoot([
			"minecraft:dimension_type" => self::registry("minecraft:dimension_type", [
				self::entry("minecraft:overworld", 0, self::dimensionOverworld()),
				self::entry("minecraft:the_end", 1, self::dimensionEnd()),
				self::entry("minecraft:the_nether", 2, self::dimensionNether()),
			]),
			"minecraft:worldgen/biome" => self::registry("minecraft:worldgen/biome", $biomeEntries),
			"minecraft:chat_type" => self::registry("minecraft:chat_type", [
				self::entry("minecraft:text", 0, self::chatText()),
			]),
		]);
	}

	/** @return string[] 去重后的 biome 注册顺序 */
	private static function biomeOrder() : array{
		if(self::$biomeOrder !== null){
			return self::$biomeOrder;
		}
		$out = [];
		foreach(self::PE_BIOMES as $def){
			if(!in_array($def[0], $out, true)){
				$out[] = $def[0];
			}
		}
		if(!in_array("plains", $out, true)){
			array_unshift($out, "plains");
		}
		return self::$biomeOrder = $out;
	}

	/** biome 名 => [precipitation, temperature, downfall](注册表里第一次出现时的定义) */
	private static function biomeDef(string $name) : array{
		foreach(self::PE_BIOMES as $def){
			if($def[0] === $name){
				return $def;
			}
		}
		return ["plains", "rain", 0.8, 0.4];
	}

	/**
	 * PE biome id → codec 注册表索引(区块 biome palette 的值)
	 */
	public static function biomeIndexOfPe(int $peBiomeId) : int{
		static $cache = [];
		if(isset($cache[$peBiomeId])){
			return $cache[$peBiomeId];
		}
		$def = self::PE_BIOMES[$peBiomeId] ?? ["plains", "rain", 0.8, 0.4];
		$idx = array_search($def[0], self::biomeOrder(), true);
		return $cache[$peBiomeId] = ($idx === false ? 0 : (int)$idx);
	}

	private static function registry(string $type, array $entries) : array{
		return [
			"type" => JavaNbt::str($type),
			"value" => JavaNbt::lst(JavaNbt::T_COMPOUND, $entries),
		];
	}

	private static function entry(string $name, int $id, array $element) : array{
		return [
			"name" => JavaNbt::str($name),
			"id" => JavaNbt::i($id),
			"element" => $element,
		];
	}

	private static function dimensionOverworld() : array{
return [
				"ultrawarm" => JavaNbt::b(0),
				"natural" => JavaNbt::b(1),
				"coordinate_scale" => JavaNbt::d(1.0),
				"has_skylight" => JavaNbt::b(1),
				"has_ceiling" => JavaNbt::b(0),
				"ambient_light" => JavaNbt::f(0.0),
				//1.18.2+ DimensionType codec 的必填字段,缺失会导致客户端解析 Join Game 直接断开
				"monster_spawn_light_level" => [
					"type" => JavaNbt::str("minecraft:uniform"),
					"value" => [
						"min_inclusive" => JavaNbt::i(0),
						"max_inclusive" => JavaNbt::i(7),
					],
				],
				"monster_spawn_block_light_limit" => JavaNbt::i(0),
				"piglin_safe" => JavaNbt::b(0),
			"bed_works" => JavaNbt::b(1),
			"respawn_anchor_works" => JavaNbt::b(0),
			"has_raids" => JavaNbt::b(1),
			"logical_height" => JavaNbt::i(128),
			"min_y" => JavaNbt::i(0),
			"height" => JavaNbt::i(128),
			"infiniburn" => JavaNbt::str("#minecraft:infiniburn_overworld"),
			"effects" => JavaNbt::str("minecraft:overworld"),
		];
	}

	private static function dimensionEnd() : array{
		$d = self::dimensionOverworld();
		$d["has_skylight"] = JavaNbt::b(0);
		$d["bed_works"] = JavaNbt::b(0);
		$d["has_raids"] = JavaNbt::b(0);
		$d["infiniburn"] = JavaNbt::str("#minecraft:infiniburn_end");
		$d["effects"] = JavaNbt::str("minecraft:the_end");
		$d["fixed_time"] = JavaNbt::l(6000);
		return $d;
	}

	private static function dimensionNether() : array{
		$d = self::dimensionOverworld();
		$d["ultrawarm"] = JavaNbt::b(1);
		$d["natural"] = JavaNbt::b(0);
		$d["coordinate_scale"] = JavaNbt::d(8.0);
		$d["has_skylight"] = JavaNbt::b(0);
		$d["has_ceiling"] = JavaNbt::b(1);
		$d["ambient_light"] = JavaNbt::f(0.1);
		$d["piglin_safe"] = JavaNbt::b(1);
		$d["bed_works"] = JavaNbt::b(0);
		$d["respawn_anchor_works"] = JavaNbt::b(1);
		$d["has_raids"] = JavaNbt::b(0);
		$d["infiniburn"] = JavaNbt::str("#minecraft:infiniburn_nether");
		$d["effects"] = JavaNbt::str("minecraft:the_nether");
		$d["fixed_time"] = JavaNbt::l(18000);
		return $d;
	}

	private static function biomeElement(string $name, string $precipitation, float $temperature, float $downfall) : array{
		$emptyCompoundList = JavaNbt::lst(JavaNbt::T_COMPOUND, []);
		$emptyStringList = JavaNbt::lst(JavaNbt::T_STRING, []);
		return [
			//1.19.2 的 Biome codec 字段名是 precipitation,取值 none/rain/snow;
			//has_precipitation 是 1.19.4+ 才改的,写成 has_precipitation 客户端会丢整个 biome codec
			"precipitation" => JavaNbt::str($precipitation),
			"temperature" => JavaNbt::f($temperature),
			"downfall" => JavaNbt::f($downfall),
			"effects" => [
				"fog_color" => JavaNbt::i(12638463),
				"sky_color" => JavaNbt::i(7842047),
				"water_color" => JavaNbt::i(4159204),
				"water_fog_color" => JavaNbt::i(329011),
				"mood_sound" => [
					"sound" => JavaNbt::str("minecraft:ambient.cave"),
					"tick_delay" => JavaNbt::i(8000),
					"block_search_extent" => JavaNbt::i(8),
					"offset" => JavaNbt::d(0.2),
				],
			],
			"spawners" => [
				//MobSpawnSettings codec 在 1.19.2 必须有 creature_spawn_probability(float)
				"creature_spawn_probability" => JavaNbt::f(0.1),
				"monster" => $emptyCompoundList,
				"creature" => $emptyCompoundList,
				"ambient" => $emptyCompoundList,
				"axolotls" => $emptyCompoundList,
				"underground_water_creature" => $emptyCompoundList,
				"water_creature" => $emptyCompoundList,
				"water_ambient" => $emptyCompoundList,
				"misc" => $emptyCompoundList,
			],
			"spawn_costs" => [],
			"carvers" => [
				"air" => $emptyStringList,
				"liquid" => $emptyStringList,
			],
			"features" => JavaNbt::lst(JavaNbt::T_LIST, []),
		];
	}

	private static function chatText() : array{
		//1.19.2 的 ChatTypeDecoration codec 是 translation_key + parameters(必填),不是 1.16 的 translation
		return [
			"chat" => [
				"translation_key" => JavaNbt::str("chat.type.text"),
				"parameters" => JavaNbt::lst(JavaNbt::T_STRING, ["sender", "content"]),
			],
			"narration" => [
				"translation_key" => JavaNbt::str("chat.type.text.narrate"),
				"parameters" => JavaNbt::lst(JavaNbt::T_STRING, ["sender", "content"]),
			],
		];
	}
}
