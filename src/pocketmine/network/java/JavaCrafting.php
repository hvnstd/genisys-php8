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
 * |  __/ (_) | (__|   <  __/ |_|  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|_|
 *
 * 1.19.2 合成表匹配(Java 物品 id 空间,不经过 PE Item 对象):
 *  - 只收录原版生存前期必需的配方(木板/木棍/工作台/木石工具/火把/箱子/熔炉/面包等)
 *  - 形状配方按去掉空行/空列后的包围盒匹配,支持 2x2 / 3x3
 *  - Java 物品 id 来自 resources/java1.19.2/items.json
 *
 */

namespace pocketmine\network\java;

class JavaCrafting{

	/** @var array[]|null */
	private static $compiled = null;

	/**
	 * @return array[] 编译后的配方列表
	 */
	private static function recipes() : array{
		if(self::$compiled !== null){
			return self::$compiled;
		}
		$planks = ["oak_planks", "spruce_planks", "birch_planks", "jungle_planks", "acacia_planks", "dark_oak_planks"];
		$logs = ["oak_log", "spruce_log", "birch_log", "jungle_log", "acacia_log", "dark_oak_log"];
		$stick = ["stick"];
		$defs = [
			//原木 -> 4 木板(同类)
			["shapeless" => true, "pattern" => ["L"], "key" => ["L" => $logs], "result" => ["oak_planks", 4]],
			["pattern" => ["##", "##"], "key" => ["#" => $planks], "result" => ["crafting_table", 1]],
			["pattern" => ["#", "#"], "key" => ["#" => $planks], "result" => ["stick", 4]],
			["pattern" => ["###", " # ", " # "], "key" => ["#" => $planks], "result" => ["wooden_pickaxe", 1]],
			["pattern" => ["###", "# #", "###"], "key" => ["#" => $planks], "result" => ["chest", 1]],
			["pattern" => ["###", "# #", "###"], "key" => ["#" => ["cobblestone"]], "result" => ["furnace", 1]],
			["pattern" => ["#", "S"], "key" => ["#" => ["coal", "charcoal"], "S" => $stick], "result" => ["torch", 4]],
			["pattern" => ["###"], "key" => ["#" => ["wheat"]], "result" => ["bread", 1]],
			["pattern" => ["# #", " # "], "key" => ["#" => $planks], "result" => ["bowl", 4]],
		];
		//木/石工具:统一按材料生成
		foreach([
			"wooden" => $planks,
			"stone" => ["cobblestone"],
		] as $tier => $material){
			$defs[] = ["pattern" => ["###", " S ", " S "], "key" => ["#" => $material, "S" => $stick], "result" => [$tier . "_pickaxe", 1]];
			$defs[] = ["pattern" => ["##", "#S", " S"], "key" => ["#" => $material, "S" => $stick], "result" => [$tier . "_axe", 1]];
			$defs[] = ["pattern" => ["#", "S", "S"], "key" => ["#" => $material, "S" => $stick], "result" => [$tier . "_shovel", 1]];
			$defs[] = ["pattern" => ["#", "#", "S"], "key" => ["#" => $material, "S" => $stick], "result" => [$tier . "_sword", 1]];
			$defs[] = ["pattern" => ["##", " S", " S"], "key" => ["#" => $material, "S" => $stick], "result" => [$tier . "_hoe", 1]];
		}

		//混凝土粉末:4 沙 + 4 沙砾 + 1 染料 → 8(载体方块,见 BlockCarrier)
		foreach(["white", "orange", "magenta", "light_blue", "yellow", "lime", "pink", "gray",
			"light_gray", "cyan", "purple", "blue", "brown", "green", "red", "black"] as $color){
			$defs[] = ["shapeless" => true, "pattern" => ["SSSS", "GGGG", "D"],
				"key" => ["S" => ["sand"], "G" => ["gravel"], "D" => [$color . "_dye"]],
				"result" => [$color . "_concrete_powder", 8]];
		}
		//下界合金:4 碎片 + 4 金锭 -> 合金锭;钻石装备 + 合金锭 -> 下界合金装备
		//(无锻造台,借无序合成实现升级;附魔/耐久不保留,与 PE 侧配方一致)
		$defs[] = ["shapeless" => true, "pattern" => ["SSS", "SGG", "GG "],
			"key" => ["S" => ["netherite_scrap"], "G" => ["gold_ingot"]],
			"result" => ["netherite_ingot", 1]];
		foreach(["sword", "shovel", "pickaxe", "axe", "hoe",
			"helmet", "chestplate", "leggings", "boots"] as $piece){
			$defs[] = ["shapeless" => true, "pattern" => ["DI"],
				"key" => ["D" => ["diamond_" . $piece], "I" => ["netherite_ingot"]],
				"result" => ["netherite_" . $piece, 1]];
		}

		//石材装饰整族(载体方块,见 BlockCarrier;与 CraftingManager::registerStoneDecor 一致)
		foreach([
			["cobbled_deepslate", "polished_deepslate"], ["polished_deepslate", "deepslate_bricks"],
			["deepslate_bricks", "deepslate_tiles"], ["blackstone", "polished_blackstone"],
			["polished_blackstone", "polished_blackstone_bricks"], ["packed_mud", "mud_bricks"],
			["basalt", "polished_basalt"],
		] as $pair){
			$defs[] = ["pattern" => ["XX", "XX"], "key" => ["X" => [$pair[0]]], "result" => [$pair[1], 4]];
		}
		$defs[] = ["pattern" => ["X", "X"], "key" => ["X" => ["deepslate_brick_slab"]], "result" => ["chiseled_deepslate", 1]];
		$defs[] = ["pattern" => ["X", "X"], "key" => ["X" => ["polished_blackstone_brick_slab"]], "result" => ["chiseled_polished_blackstone", 1]];
		$defs[] = ["pattern" => ["XX"], "key" => ["X" => ["moss_block"]], "result" => ["moss_carpet", 3]];
		$defs[] = ["shapeless" => true, "pattern" => ["MW"], "key" => ["M" => ["mud"], "W" => ["wheat"]], "result" => ["packed_mud", 1]];
		foreach([
			["cobbled_deepslate", "cobbled_deepslate"], ["polished_deepslate", "polished_deepslate"],
			["deepslate_bricks", "deepslate_brick"], ["deepslate_tiles", "deepslate_tile"],
			["blackstone", "blackstone"], ["polished_blackstone", "polished_blackstone"],
			["polished_blackstone_bricks", "polished_blackstone_brick"], ["mud_bricks", "mud_brick"],
		] as $family){
			$defs[] = ["pattern" => ["X  ", "XX ", "XXX"], "key" => ["X" => [$family[0]]], "result" => [$family[1] . "_stairs", 4]];
			$defs[] = ["pattern" => ["XXX"], "key" => ["X" => [$family[0]]], "result" => [$family[1] . "_slab", 6]];
			$defs[] = ["pattern" => ["XXX", "XXX"], "key" => ["X" => [$family[0]]], "result" => [$family[1] . "_wall", 6]];
		}
		//木材/植物装饰族(与 CraftingManager::registerDecorWood 同步)
		foreach([["crimson_stem", "crimson_planks"], ["warped_stem", "warped_planks"],
			["crimson_hyphae", "crimson_planks"], ["warped_hyphae", "warped_planks"],
			["mangrove_log", "mangrove_planks"], ["mangrove_wood", "mangrove_planks"],
			["stripped_crimson_stem", "crimson_planks"], ["stripped_warped_stem", "warped_planks"],
			["stripped_mangrove_log", "mangrove_planks"], ["stripped_mangrove_wood", "mangrove_planks"]] as $pair){
			$defs[] = ["shapeless" => true, "pattern" => ["L"], "key" => ["L" => [$pair[0]]], "result" => [$pair[1], 4]];
		}
		foreach(["crimson", "warped", "mangrove"] as $wood){
			$defs[] = ["pattern" => ["X  ", "XX ", "XXX"], "key" => ["X" => [$wood . "_planks"]], "result" => [$wood . "_stairs", 4]];
			$defs[] = ["pattern" => ["XXX"], "key" => ["X" => [$wood . "_planks"]], "result" => [$wood . "_slab", 6]];
			$defs[] = ["pattern" => ["XSX", "XSX"], "key" => ["X" => [$wood . "_planks"], "S" => $stick], "result" => [$wood . "_fence", 3]];
			$defs[] = ["pattern" => ["SXS", "SXS"], "key" => ["X" => [$wood . "_planks"], "S" => $stick], "result" => [$wood . "_fence_gate", 1]];
		}
		$defs[] = ["shapeless" => true, "pattern" => ["BB", "WW"], "key" => ["B" => ["nether_bricks"], "W" => ["nether_wart"]], "result" => ["red_nether_bricks", 1]];
		$defs[] = ["pattern" => ["X  ", "XX ", "XXX"], "key" => ["X" => ["red_nether_bricks"]], "result" => ["red_nether_brick_stairs", 4]];
		$defs[] = ["shapeless" => true, "pattern" => ["C", "S", "O"], "key" => ["C" => ["coal", "charcoal"], "S" => $stick, "O" => ["soul_sand", "soul_soil"]], "result" => ["soul_torch", 4]];
		$defs[] = ["shapeless" => true, "pattern" => ["I", "T"], "key" => ["I" => ["iron_ingot"], "T" => ["torch"]], "result" => ["lantern", 1]];
		$defs[] = ["shapeless" => true, "pattern" => ["I", "T"], "key" => ["I" => ["iron_ingot"], "T" => ["soul_torch"]], "result" => ["soul_lantern", 1]];
		$defs[] = ["pattern" => [" S ", "SCS", "LLL"], "key" => ["S" => $stick, "C" => ["coal", "charcoal"], "L" => array_merge($logs, ["crimson_stem", "warped_stem", "mangrove_log"])], "result" => ["campfire", 1]];
		$defs[] = ["pattern" => [" S ", "SCS", "LLL"], "key" => ["S" => $stick, "C" => ["soul_sand", "soul_soil"], "L" => array_merge($logs, ["crimson_stem", "warped_stem", "mangrove_log"])], "result" => ["soul_campfire", 1]];
		$defs[] = ["pattern" => ["XXX", "XXX", "XXX"], "key" => ["X" => ["bone_meal"]], "result" => ["bone_block", 1]];
		$defs[] = ["pattern" => ["B B", "BSB", "B B"], "key" => ["B" => ["bamboo"], "S" => ["string"]], "result" => ["scaffolding", 6]];
		$defs[] = ["shapeless" => true, "pattern" => ["BB"], "key" => ["B" => ["bamboo"]], "result" => ["stick", 1]];
		//潜影盒 + 烟花火箭(与 PE 侧 registerShulkerFirework 一致)
		$defs[] = ["pattern" => ["S", "C", "S"],
			"key" => ["S" => ["shulker_shell"], "C" => ["chest"]],
			"result" => ["shulker_box", 1]];
		$defs[] = ["shapeless" => true, "pattern" => ["PG"],
			"key" => ["P" => ["paper"], "G" => ["gunpowder"]],
			"result" => ["firework_rocket", 3]];
		//盾牌/弩(回移植;三叉戟无配方)
		$defs[] = ["pattern" => ["WIW", "WWW", " W "],
			"key" => ["W" => $planks, "I" => ["iron_ingot"]], "result" => ["shield", 1]];
		$defs[] = ["pattern" => ["SIS", "THT", " S "],
			"key" => ["S" => $stick, "I" => ["iron_ingot"], "T" => ["string"], "H" => ["tripwire_hook"]],
			"result" => ["crossbow", 1]];

		$out = [];
		foreach($defs as $def){
			$compiled = self::compile($def);
			if($compiled !== null){
				$out[] = $compiled;
			}
		}
		self::$compiled = $out;
		return $out;
	}

	/**
	 * 把名称配方编译成 item id 形式
	 */
	private static function compile(array $def) : ?array{
		$pattern = $def["pattern"];
		$rows = count($pattern);
		$cols = 0;
		foreach($pattern as $row){
			$cols = max($cols, strlen($row));
		}
		$grid = [];
		for($y = 0; $y < $rows; ++$y){
			for($x = 0; $x < $cols; ++$x){
				$ch = $x < strlen($pattern[$y]) ? $pattern[$y][$x] : " ";
				if($ch === " "){
					$grid[] = null;
					continue;
				}
				$names = $def["key"][$ch] ?? null;
				if($names === null){
					return null;
				}
				if(is_string($names)){
					$names = [$names];
				}
				$ids = [];
				foreach($names as $name){
					$id = JavaBlockMap::blockItemId($name);
					if($id !== null){
						$ids[] = $id;
					}
				}
				if(count($ids) === 0){
					return null;
				}
				$grid[] = $ids;
			}
		}
		$resultId = JavaBlockMap::blockItemId($def["result"][0]);
		if($resultId === null){
			return null;
		}
		return [
			"shapeless" => !empty($def["shapeless"]),
			"rows" => $rows,
			"cols" => $cols,
			"grid" => $grid,
			"result" => [$resultId, $def["result"][1]],
		];
	}

	/**
	 * 匹配合成网格
	 *
	 * @param array $grid 长度 size*size,元素 null 或 [itemId, count]
	 * @param int $size 2 或 3
	 * @return int[]|null [itemId, count]
	 */
	public static function match(array $grid, int $size) : ?array{
		$cells = [];
		for($y = 0; $y < $size; ++$y){
			for($x = 0; $x < $size; ++$x){
				$cell = $grid[$y * $size + $x] ?? null;
				$cells[] = $cell === null ? null : (int)$cell[0];
			}
		}
		foreach(self::recipes() as $recipe){
			if($recipe["rows"] > $size or $recipe["cols"] > $size){
				continue;
			}
			if($recipe["shapeless"]){
				if(self::matchShapeless($cells, $recipe["grid"])){
					return $recipe["result"];
				}
			}elseif(self::matchShaped($cells, $size, $recipe)){
				return $recipe["result"];
			}
		}
		return null;
	}

	private static function matchShapeless(array $cells, array $recipeGrid) : bool{
		$want = [];
		foreach($recipeGrid as $allowed){
			if($allowed !== null){
				$want[] = $allowed;
			}
		}
		$have = [];
		foreach($cells as $id){
			if($id !== null){
				$have[] = $id;
			}
		}
		if(count($want) !== count($have)){
			return false;
		}
		//每个输入格子必须能被某个未使用的配方项接受
		$used = [];
		foreach($have as $id){
			$found = false;
			foreach($want as $i => $allowed){
				if(isset($used[$i])){
					continue;
				}
				if(in_array($id, $allowed, true)){
					$used[$i] = true;
					$found = true;
					break;
				}
			}
			if(!$found){
				return false;
			}
		}
		return true;
	}

	private static function matchShaped(array $cells, int $size, array $recipe) : bool{
		$trimmed = self::trim($cells, $size);
		if($trimmed === null){
			return false;
		}
		list($gw, $gh, $g) = $trimmed;
		if($gw !== $recipe["cols"] or $gh !== $recipe["rows"]){
			return false;
		}
		for($i = 0; $i < count($g); ++$i){
			$allowed = $recipe["grid"][$i];
			if($allowed === null){
				if($g[$i] !== null){
					return false;
				}
			}elseif($g[$i] === null or !in_array($g[$i], $allowed, true)){
				return false;
			}
		}
		return true;
	}

	/**
	 * 去掉四周空行/空列,返回 [宽, 高, 扁平网格]
	 */
	private static function trim(array $cells, int $size) : ?array{
		$minX = $size; $maxX = -1; $minY = $size; $maxY = -1;
		for($y = 0; $y < $size; ++$y){
			for($x = 0; $x < $size; ++$x){
				if($cells[$y * $size + $x] !== null){
					$minX = min($minX, $x); $maxX = max($maxX, $x);
					$minY = min($minY, $y); $maxY = max($maxY, $y);
				}
			}
		}
		if($maxX < 0){
			return null;
		}
		$w = $maxX - $minX + 1;
		$h = $maxY - $minY + 1;
		$out = [];
		for($y = $minY; $y <= $maxY; ++$y){
			for($x = $minX; $x <= $maxX; ++$x){
				$out[] = $cells[$y * $size + $x];
			}
		}
		return [$w, $h, $out];
	}
}