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
 * |_|   \___| \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|_|
 *
 * PE 0.14 (id,meta) ↔ Java 1.19.2 blockstate 完整翻译器。
 *
 * 状态 id 打包规则(经 1.19.2 全量数据实证,578/578 方块匹配):
 *  - 属性按 blocks.json states 数组顺序(字母序)
 *  - 首属性为最高位:idx = Σ valueIdx_i × Π_{j>i} numValues_j
 *  - 布尔属性枚举序 [true,false](true=0);enum/int 用 values 数组索引
 *
 * PE 侧 meta 语义取自本仓库 src/pocketmine/block/*.php(Genisys 0.14 源码):
 *  - 原木 17/162:树种=meta&3,轴=meta&0xC(0=y,4=x,8=z)
 *  - 树叶 18/161:树种=meta&3,持续位=0x4
 *  - 楼梯:meta&3(0=东,1=西,2=南,3=北),0x4=倒置
 *  - 台阶 44/158/182:类型=meta&7,0x8=上半;双台阶 43/157/181
 *  - 门 64/71/193-197:下半 meta=getDirection()(0=东,1=南,2=西,3=北),0x4=开;上半 0x8|铰链0x1(朝向/开闭在下半)
 *  - 活板门 96/167:meta&3(0=东,1=西,2=南,3=北),0x4=上半,0x8=开
 *  - 火把 50:0/5=落地,1=东,2=西,3=南,4=北
 *  - 梯子 65 / 熔炉 61/62 / 箱子 54/146 / 发射器 23 / 投掷器 125:面索引 2=北,3=南,4=西,5=东
 *  - 床 26:meta&3 头朝向(0=南,1=西,2=北,3=东),0x8=头
 *  - 栅栏门 107/183-187:meta&3(0=南,1=西,2=北,3=东),0x4=开
 *  - 可可豆 127 / 中继器 93/94:meta&3(0=北,1=东,2=南,3=西);中继器延迟=(meta>>2)+1
 *  - 按钮 77/143:meta&7=点击面索引(0=下/天花板,1=上/地面,2=北,3=南,4=西,5=东),0x8=按下
 *  - 铁砧 145 / 末地框架 120 / 绊线钩 131:meta&3 水平索引(0=南,1=西,2=北,3=东)
 *  - 藤蔓 106:1=南,2=西,4=北,8=东
 *  - 轨道 66:meta 0-9 与现代 shape 同序;27/28/126:0-5 + 0x8=充能
 *
 */

namespace pocketmine\network\java;

use pocketmine\Server;
use pocketmine\block\BlockCarrier;

class JavaBlockMap{

	/** @var bool */
	private static $initialized = false;
	/** @var int[] javaName => defaultStateId */
	private static $defaultStates = [];
	/** @var array javaName => [emitLight, filterLight, transparent](光照近似计算) */
	private static $blockLightProps = [];
	/** @var array peId => [emit, opaque] 快速表 */
	private static $peLightCache = [];
	/** @var int[] javaName => itemId(varint) */
	private static $itemIds = [];
	/** @var int itemId => javaName */
	private static $itemNames = [];
	/** javaName => [minState, states[] [propName, numValues, values|null]] */
	private static $stateData = [];
	/** @var string[] stateId => javaName(满表) */
	private static $stateOwner = [];
	/** @var array (id<<4|meta)[邻接掩码] => stateId 缓存 */
	private static $cache = [];

	//朝向工具表
	const FACE_BY_KEY = ["north" => 2, "south" => 3, "west" => 4, "east" => 5];
	const KEY_BY_FACE = [2 => "north", 3 => "south", 4 => "west", 5 => "east"];
	/** 楼梯 PE meta&3 → Java facing(0.14/PC 老约定) */
	const STAIR_FACE = ["east", "west", "south", "north"];
	/**
	 * 门 PE meta&3 → Java facing。
	 * Door::place() 直接 meta=getDirection();getDirection() 相对玩家朝向偏一位
	 * (朝南=1,西=2,北=3,东=0,已用楼梯/床 place() 校准),故 meta 0=东,1=南,2=西,3=北。
	 */
	const DOOR_FACE = ["east", "south", "west", "north"];
	/** 活板门 PE meta&3 → Java facing */
	const TRAPDOOR_FACE = ["east", "west", "south", "north"];
	/**
	 * 栅栏门 PE meta&3 → Java facing。
	 * FenceGate::place() meta=[3,0,1,2][getDirection()],玩家朝南→meta0,故 0=南,1=西,2=北,3=东。
	 */
	const GATE_FACE = ["south", "west", "north", "east"];
	/** 水平索引 meta&3 → Java facing(铁砧/末地框架/绊线钩:0=南,1=西,2=北,3=东) */
	const HORIZ_INDEX_FACE = ["south", "west", "north", "east"];
	/**
	 * 可可豆 PE meta&3 → Java facing(挂附面方向)。
	 * CocoaBlock::place() 点击面 2北→0,5东→1,3南→2,4西→3。
	 */
	const COCOA_FACE = ["north", "east", "south", "west"];
	/**
	 * 中继器 PE meta&3 → Java facing(信号流向=放置时玩家朝向)。
	 * PoweredRepeater::place() meta=(getDirection()+1)%4,玩家朝南→meta2,故 0=北,1=东,2=南,3=西。
	 */
	const REPEATER_FACE = ["north", "east", "south", "west"];
	/** 床 PE meta&3(头朝向) → Java facing */
	const BED_FACE = ["south", "west", "north", "east"];
	/** 水平 EnumFacing 索引(meta 2-5) → Java facing */
	const HORIZ_FACE = [2 => "north", 3 => "south", 4 => "west", 5 => "east"];
	/** 火把 PE meta → [墙朝向|落地] */
	const TORCH_FACE = [1 => "east", 2 => "west", 3 => "south", 4 => "north"];
	/** 火把 Java facing → PE meta(墙挂) */
	const TORCH_META = ["east" => 1, "west" => 2, "south" => 3, "north" => 4];

	public static function init(){
		self::initFromPath(Server::getInstance()->getFilePath());
	}

	/**
	 * worker 线程入口:静态表每线程一份,init 依赖 Server 实例定位资源,
	 * worker 里没有 Server(旧做法反射造 Server 壳塞静态 instance,污染该
	 * worker 后续所有 Server::getInstance())。改为显式传根路径。
	 * 加载成功后才置 initialized:旧实现先置位,资源读失败时该线程
	 * 后续翻译静默变空气且永不重试(毒化)。
	 */
	public static function initFromPath(string $rootPath){
		if(self::$initialized){
			return;
		}
		$base = $rootPath . "src/pocketmine/resources/java1.19.2/";
		$blocks = json_decode(file_get_contents($base . "blocks.json"), true);
		if(!is_array($blocks)){
			throw new \RuntimeException("JavaBlockMap: failed to load resources from $base");
		}
		foreach($blocks as $block){
			$name = $block["name"];
			self::$defaultStates[$name] = (int)$block["defaultState"];
			//光照属性(近似 skyLight/blockLight 计算用)
			self::$blockLightProps[$name] = [
				(int)($block["emitLight"] ?? 0),
				(int)($block["filterLight"] ?? 0),
				(bool)($block["transparent"] ?? false),
			];
			$states = [];
			foreach(($block["states"] ?? []) as $s){
				$vals = isset($s["values"]) ? array_map("strval", $s["values"]) : null;
				$states[] = [$s["name"], (int)$s["num_values"], $vals];
			}
			self::$stateData[$name] = [(int)$block["minStateId"], $states];
			$span = (int)$block["maxStateId"] - (int)$block["minStateId"];
			for($i = 0; $i <= $span; ++$i){ //单状态方块(span=0)也入表
				self::$stateOwner[(int)$block["minStateId"] + $i] = $name;
			}
		}
		$items = json_decode(file_get_contents($base . "items.json"), true);
		if(!is_array($items)){
			throw new \RuntimeException("JavaBlockMap: failed to load resources from $base");
		}
		foreach($items as $item){
			self::$itemIds[$item["name"]] = (int)$item["id"];
			self::$itemNames[(int)$item["id"]] = $item["name"];
		}
		self::$initialized = true;
	}

	/* ================================================================
	 * 状态 id 计算(属性打包:首属性最高位;bool true=0)
	 * ================================================================ */

	/**
	 * 属性值 → 打包索引
	 * @return int|null
	 */
	private static function valueIndex(array $state, $value){
		list(, $num, $vals) = $state;
		if($vals !== null){
			$key = (string)$value;
			$idx = array_search($key, $vals, true);
			if($idx !== false){
				return (int)$idx;
			}
			return null;
		}
		//bool:true=0,false=1
		if(is_bool($value)){
			return $value ? 0 : 1;
		}
		if($value === "true"){
			return 0;
		}
		if($value === "false"){
			return 1;
		}
		if(is_int($value) and $value >= 0 and $value < $num){
			return $value;
		}
		if(is_string($value) and is_numeric($value)){
			$v = (int)$value;
			if($v >= 0 and $v < $num){
				return $v;
			}
		}
		return null;
	}

	/**
	 * Java 方块名 + 属性 → 精确 state id;未知返回 null
	 *
	 * @param array $props name => bool|int|string(省略的属性取默认值)
	 */
	public static function stateId(string $name, array $props = []) : ?int{
		self::init();
		$data = self::$stateData[$name] ?? null;
		if($data === null){
			return self::$defaultStates[$name] ?? null;
		}
		list($min, $states) = $data;
		if(count($props) === 0){
			return self::$defaultStates[$name];
		}
		$idx = 0;
		foreach($states as $state){
			$pname = $state[0];
			$v = $props[$pname] ?? self::stateDefault($name, $pname);
			$vi = self::valueIndex($state, $v);
			if($vi === null){
				return null;
			}
			$idx = $idx * $state[1] + $vi;
		}
		return $min + $idx;
	}

	/** 单个属性的默认值(由 defaultState 反解,带缓存) */
	private static function stateDefault(string $name, string $prop){
		static $defCache = [];
		$k = $name . "|" . $prop;
		if(isset($defCache[$k])){
			return $defCache[$k];
		}
		$props = self::stateProps(self::$defaultStates[$name])["props"] ?? [];
		return $defCache[$k] = $props[$prop] ?? null;
	}

	/**
	 * state id → ["name" => 方块名, "props" => 属性数组];未知返回 null
	 */
	public static function stateProps(int $stateId) : ?array{
		self::init();
		$name = self::$stateOwner[$stateId] ?? null;
		if($name === null){
			return null;
		}
		$data = self::$stateData[$name];
		$offset = $stateId - $data[0];
		$props = [];
		$states = $data[1];
		for($i = count($states) - 1; $i >= 0; --$i){ //末属性最低位,逆序取模
			list($pname, $num, $vals) = $states[$i];
			$vi = $offset % $num;
			$offset = intdiv($offset, $num);
			$props[$pname] = $vals !== null ? $vals[$vi] : ($vi === 0);
		}
		return ["name" => $name, "props" => $props];
	}

	/* ================================================================
	 * PE → Java 主翻译(区块/方块更新用)
	 * ================================================================ */

	/** 基础映射:0.14 id => Java 方块名(取默认 blockstate) */
	const SIMPLE = [
		0 => "air",
		1 => "stone",
		2 => "grass_block",
		4 => "cobblestone",
		7 => "bedrock",
		12 => "sand",
		13 => "gravel",
		14 => "gold_ore",
		15 => "iron_ore",
		16 => "coal_ore",
		19 => "sponge",
		20 => "glass",
		21 => "lapis_ore",
		22 => "lapis_block",
		25 => "note_block",
		79 => "ice",
		80 => "snow_block",
		82 => "clay",
		87 => "netherrack",
		88 => "soul_sand",
		89 => "glowstone",
		129 => "emerald_ore",
		173 => "coal_block",
		30 => "cobweb",
		32 => "dead_bush",
		37 => "dandelion",
		38 => "poppy",
		39 => "brown_mushroom",
		40 => "red_mushroom",
		41 => "gold_block",
		42 => "iron_block",
		45 => "bricks",
		46 => "tnt",
		47 => "bookshelf",
		48 => "mossy_cobblestone",
		49 => "obsidian",
		52 => "spawner",
		56 => "diamond_ore",
		57 => "diamond_block",
		58 => "crafting_table",
		63 => "oak_sign",
		68 => "oak_wall_sign",
		103 => "melon",
		110 => "mycelium",
		111 => "lily_pad",
		112 => "nether_bricks",
		116 => "enchanting_table",
		117 => "brewing_stand",
		121 => "end_stone",
		133 => "emerald_block",
		140 => "flower_pot",
		144 => "skeleton_skull",
		152 => "redstone_block",
		153 => "nether_quartz_ore",
		165 => "slime_block",
		172 => "terracotta",
		174 => "packed_ice",
		198 => "dirt_path",
		243 => "podzol",
		245 => "stonecutter",
		246 => "crying_obsidian",
	];

	/** meta 细映射:0.14 id => [meta => Java 方块名] */
	const META = [
		5 => [ //planks
			0 => "oak_planks", 1 => "spruce_planks", 2 => "birch_planks",
			3 => "jungle_planks", 4 => "acacia_planks", 5 => "dark_oak_planks",
		],
		3 => [ //dirt
			0 => "dirt", 1 => "coarse_dirt", 2 => "podzol",
		],
		12 => [ //sand
			0 => "sand", 1 => "red_sand",
		],
		1 => [ //stone 变种
			0 => "stone", 1 => "granite", 2 => "polished_granite",
			3 => "diorite", 4 => "polished_diorite", 5 => "andesite", 6 => "polished_andesite",
		],
		98 => [ //stone bricks
			0 => "stone_bricks", 1 => "mossy_stone_bricks", 2 => "cracked_stone_bricks", 3 => "chiseled_stone_bricks",
		],
		35 => [ //wool 16色
			0 => "white_wool", 1 => "orange_wool", 2 => "magenta_wool", 3 => "light_blue_wool",
			4 => "yellow_wool", 5 => "lime_wool", 6 => "pink_wool", 7 => "gray_wool",
			8 => "light_gray_wool", 9 => "cyan_wool", 10 => "purple_wool", 11 => "blue_wool",
			12 => "brown_wool", 13 => "green_wool", 14 => "red_wool", 15 => "black_wool",
		],
		159 => [ //染色陶瓦 16色
			0 => "white_terracotta", 1 => "orange_terracotta", 2 => "magenta_terracotta", 3 => "light_blue_terracotta",
			4 => "yellow_terracotta", 5 => "lime_terracotta", 6 => "pink_terracotta", 7 => "gray_terracotta",
			8 => "light_gray_terracotta", 9 => "cyan_terracotta", 10 => "purple_terracotta", 11 => "blue_terracotta",
			12 => "brown_terracotta", 13 => "green_terracotta", 14 => "red_terracotta", 15 => "black_terracotta",
		],
		171 => [ //地毯 16色
			0 => "white_carpet", 1 => "orange_carpet", 2 => "magenta_carpet", 3 => "light_blue_carpet",
			4 => "yellow_carpet", 5 => "lime_carpet", 6 => "pink_carpet", 7 => "gray_carpet",
			8 => "light_gray_carpet", 9 => "cyan_carpet", 10 => "purple_carpet", 11 => "blue_carpet",
			12 => "brown_carpet", 13 => "green_carpet", 14 => "red_carpet", 15 => "black_carpet",
		],
		139 => [ //石墙
			0 => "cobblestone_wall", 1 => "mossy_cobblestone_wall",
		],
		//回移植载体:借空闲 meta,PE 看替身贴图,Java 看真身
		//(服务端行为分支在 block/Obsidian.php、Iron.php、Workbench.php)
		49 => [ //黑曜石载体
			0 => "obsidian", 1 => "ancient_debris",
		],
		42 => [ //铁块载体
			0 => "iron_block", 1 => "netherite_block",
		],
		58 => [ //工作台载体
			0 => "crafting_table", 1 => "smithing_table",
		],
	];

	/** 楼梯:peId => Java 名 */
	const STAIRS = [
		53 => "oak_stairs", 67 => "cobblestone_stairs", 108 => "brick_stairs",
		109 => "stone_brick_stairs", 114 => "nether_brick_stairs", 128 => "sandstone_stairs",
		134 => "spruce_stairs", 135 => "birch_stairs", 136 => "jungle_stairs",
		156 => "quartz_stairs", 163 => "acacia_stairs", 164 => "dark_oak_stairs",
		180 => "red_sandstone_stairs",
	];

	/** 石台阶:peId => [meta => Java 名] */
	const STONE_SLABS = [
		44 => [ //石台阶
			0 => "smooth_stone_slab", 1 => "sandstone_slab", 2 => "petrified_oak_slab",
			3 => "cobblestone_slab", 4 => "brick_slab", 5 => "stone_brick_slab",
			6 => "nether_brick_slab", 7 => "quartz_slab",
		],
		182 => [ //红砂岩台阶 type0;type1-7 为石材装饰台阶载体(见 BlockCarrier)
			0 => "red_sandstone_slab", 1 => "cobbled_deepslate_slab",
			2 => "polished_deepslate_slab", 3 => "deepslate_brick_slab",
			4 => "deepslate_tile_slab", 5 => "blackstone_slab",
			6 => "polished_blackstone_slab", 7 => "polished_blackstone_brick_slab",
		],
	];

	/** 双石台阶:peId => [meta => 完整方块名](现代双台阶=完整方块) */
	const DOUBLE_STONE_SLABS = [
		43 => [
			0 => "smooth_stone", 1 => "sandstone", 2 => "oak_planks", //旧"木"双石台 → 完整橡木板
			3 => "cobblestone", 4 => "bricks", 5 => "stone_bricks",
			6 => "nether_bricks", 7 => "quartz_block",
			8 => "smooth_stone", 9 => "smooth_sandstone", 15 => "smooth_quartz",
		],
	];

	/** 木台阶类型 */
	const WOOD_SLABS = ["oak_slab", "spruce_slab", "birch_slab", "jungle_slab", "acacia_slab", "dark_oak_slab", "crimson_slab", "warped_slab"]; //type6/7=绯红/诡异台阶载体;泥砖台阶载体在 157:7

	/** 门:peId => Java 名 */
	const DOORS = [
		64 => "oak_door", 71 => "iron_door", 193 => "spruce_door", 194 => "birch_door",
		195 => "jungle_door", 196 => "acacia_door", 197 => "dark_oak_door",
	];

	/** 双株植物:meta&7 → [Java 名, 掉落物品名] */
	const DOUBLE_PLANTS = [
		0 => ["sunflower", "sunflower"], 1 => ["lilac", "lilac"],
		2 => ["tall_grass", "wheat_seeds"], 3 => ["large_fern", "fern"],
		4 => ["rose_bush", "rose_bush"], 5 => ["peony", "peony"],
	];

	/** 需要邻居参与计算状态的钱包:peId => true */
	private static function isConnectionBlock(int $peId) : bool{
		switch($peId){
			case 85: //fence
			case 113: //nether brick fence
			case 101: //iron bars
			case 102: //glass pane
			case 106: //vine
			case 139: //wall
			case 54: case 146: //chest(type left/right)
			case 55: //redstone wire
			case 66: //rail
				return true;
		}
		return false;
	}

	/** 不与栅栏/玻璃板等连接的方块 id 集(植物/悬空类) */
	private static function nonSolid(int $peId) : bool{
		switch($peId){
			case 0: case 8: case 9: case 10: case 11: //空气/液体
			case 6: case 31: case 32: case 37: case 38: case 39: case 40: //苗/草/花/蘑菇
			case 50: case 51: case 65: case 63: case 68: case 75: case 76: //火把/火/梯子/牌
			case 55: case 66: case 27: case 28: case 126: //线/轨道
			case 70: case 72: case 77: case 143: case 147: case 148: //板/按钮
			case 78: case 104: case 105: case 106: case 111: case 115: case 127: //雪片/茎/藤/莲/疣/可可
			case 90: case 119: case 132: case 131: case 140: case 144: case 199: //门/绊线/盆/头/展示框
			case 26: case 92: case 93: case 94: //床/蛋糕/中继器
				return true;
		}
		return false;
	}

	/** 同族连接判断(栅栏接栅栏、玻璃板接玻璃板…) */
	private static function sameFamily(int $a, int $b) : bool{
		if($a === $b){
			return true;
		}
		$family = function(int $id){
			switch($id){
				case 85: case 107: case 113: case 139: return "fence"; //栅栏类互连
				case 101: return "bars";
				case 102: return "pane";
				case 20: return "pane"; //玻璃板连玻璃
			}
			return null;
		};
		$fa = $family($a);
		return $fa !== null and $fa === $family($b);
	}

	/**
	 * PE 0.14 (id,meta) → 1.19.2 blockstate runtime id
	 *
	 * @param callable|null $neighborAt function(int dx, int dy, int dz) : ?array{int,int}
	 *        相对本方块的邻居 PE (id,meta);不传时连接类方块用保守默认值
	 */
	public static function toJava(int $peId, int $peMeta, ?callable $neighborAt = null) : int{
		self::init();
		//邻居敏感且掩码不完备的方块绕过缓存(红石线 up 邻/箱子同朝向判断/轨道斜向),这些方块稀少可接受
		//门上半的 facing/open 取自下半 meta,缓存键不含下半状态,同样绕过
		static $noCacheIds = [55 => true, 66 => true, 54 => true, 146 => true, 132 => true,
			64 => true, 71 => true, 193 => true, 194 => true, 195 => true, 196 => true, 197 => true];
		if(isset($noCacheIds[$peId])){ //逐方块热路径:哈希查表代线性 in_array
			return self::translate($peId, $peMeta, $neighborAt);
		}
		$nbKey = 0;
		if($neighborAt !== null and self::isConnectionBlock($peId)){
			$nbKey = self::neighborMask($peId, $peMeta, $neighborAt);
		}
		//位拼:peId(10..17) | meta(6..9) | 邻居掩码(0..5),互不重叠
		$cacheKey = ($peId << 10) | (($peMeta & 0xf) << 6) | ($nbKey & 0x3F);
		if(isset(self::$cache[$cacheKey])){
			return self::$cache[$cacheKey];
		}
		$r = self::translate($peId, $peMeta, $neighborAt);
		return self::$cache[$cacheKey] = $r;
	}

	/** 4 水平邻居连接掩码(位:1=北(-z),2=东(+x),4=南(+z),8=西(-x)) */
	private static function neighborMask(int $peId, int $peMeta, callable $neighborAt) : int{
		$mask = 0;
		$dirs = [
			[0, -1, 1], //北
			[1, 0, 2], //东
			[0, 1, 4], //南
			[-1, 0, 8], //西
		];
		foreach($dirs as $d){
			$n = $neighborAt($d[0], 0, $d[1]);
			if($n === null){
				continue;
			}
			list($nid, $nmeta) = $n;
			if($peId === 106){ //vine:只连同族
				if($nid === 106){
					$mask |= $d[2];
				}
				continue;
			}
			if($peId === 66){ //rail
				if($nid === 66 or $nid === 27 or $nid === 28 or $nid === 126){
					$mask |= $d[2];
				}
				continue;
			}
			if(!self::nonSolid($nid) or self::sameFamily($peId, $nid) or isset(self::STAIRS[$nid]) or $nid === 44 or $nid === 158 or $nid === 107 or isset(self::DOORS[$nid])){
				$mask |= $d[2];
			}
		}
		if($peId === 66){ //rail:斜坡还取决于上下邻居,纳入缓存掩码
			$up = $neighborAt(0, 1, 0);
			$down = $neighborAt(0, -1, 0);
			foreach([$up, $down] as $i => $n){
				if($n !== null and ($n[0] === 66 or $n[0] === 27 or $n[0] === 28 or $n[0] === 126)){
					$mask |= (16 << $i);
				}
			}
		}
		return $mask;
	}

	/** 主翻译 switch,返回 state id */
	private static function translate(int $peId, int $peMeta, ?callable $neighborAt) : int{
		$m = $peMeta & 0xf;

		//形状载体(楼梯/栅栏门借 bit3 作物种位,低 3 位是朝向/半/开关)
		$shape = BlockCarrier::shapeCarrierName($peId, $m);
		if($shape !== null){
			if(substr($shape, -5) === "_slab"){
				return (int)self::stateId($shape, ["type" => ($m & 8) !== 0 ? "top" : "bottom"]);
			}
			if(substr($shape, -7) === "_stairs"){
				return (int)self::stateId($shape, [
					"facing" => self::STAIR_FACE[$m & 3],
					"half" => ($m & 4) !== 0 ? "top" : "bottom",
				]);
			}
			return (int)self::stateId($shape, [
				"facing" => self::GATE_FACE[$m & 3],
				"open" => ($m & 4) !== 0,
				"in_wall" => false,
			]);
		}
		//灵魂墙火把:meta 7-10 编码朝向(载体表只登记 7)
		if($peId === 50 and $m >= 7 and $m <= 10){
			return (int)self::stateId("soul_wall_torch", ["facing" => ["east", "west", "south", "north"][$m - 7]]);
		}
		//泥砖/红树台阶载体特判:借双台阶 id 编码单台阶上下半/双台阶
		if($peId === 43 and ($m === 10 or $m === 11 or $m === 12)){
			return (int)self::stateId("mangrove_slab", ["type" => $m === 10 ? "bottom" : ($m === 11 ? "top" : "double")]);
		}
		if($peId === 157 and $m === 6){
			return (int)self::stateId("mud_brick_slab", ["type" => "double"]);
		}
		//方块载体:(id,meta) → 真身(混凝土/粉末等),优先于一切本体映射
		$carrier = BlockCarrier::byCarrier($peId, $m);
		if($carrier !== null){
			if(substr($carrier[0], -6) === "_fence"){
				return self::connectionState($carrier[0], $peId, $neighborAt);
			}
			if(substr($carrier[0], -5) === "_slab"){
				return (int)self::stateId($carrier[0], ["type" => ($m & 8) !== 0 ? "top" : "bottom"]);
			}
			if($carrier[0] === "azalea_leaves" or $carrier[0] === "flowering_azalea_leaves"){
				return (int)self::stateId($carrier[0], ["persistent" => ($m & 4) !== 0, "distance" => 7]);
			}
			return self::defaultStateOf($carrier[0]);
		}

		switch($peId){
			//--- 液体 ---
			case 8: case 9:
				return (int)self::stateId("water", ["level" => $m & 0x7]);
			case 10: case 11:
				return (int)self::stateId("lava", ["level" => $m & 0x7]);

			//--- 原木/树叶 ---
			case 17:
				return (int)self::stateId(["oak", "spruce", "birch", "jungle"][$m & 3] . "_log", ["axis" => [0 => "y", 4 => "x", 8 => "z"][$m & 0xC] ?? "y"]);
			case 162:
				$name = (($m & 1) === 0 ? "acacia" : "dark_oak") . "_log";
				return (int)self::stateId($name, ["axis" => [0 => "y", 4 => "x", 8 => "z"][$m & 0xC] ?? "y"]);
			case 18:
				return (int)self::stateId(["oak", "spruce", "birch", "jungle"][$m & 3] . "_leaves", ["persistent" => ($m & 4) !== 0, "distance" => 7]);
			case 161:
				return (int)self::stateId((($m & 1) === 0 ? "acacia" : "dark_oak") . "_leaves", ["persistent" => ($m & 4) !== 0, "distance" => 7]);

			//--- 楼梯 ---
			case 53: case 67: case 108: case 109: case 114: case 128:
			case 134: case 135: case 136: case 156: case 163: case 164: case 180:
				//meta bit3=石材装饰楼梯材质载体(见 BlockCarrier 形状条目)
				$stairShape = ($m & 8) !== 0 ? BlockCarrier::shapeByBlock($peId, $m) : null;
				return (int)self::stateId($stairShape !== null ? $stairShape[0] : self::STAIRS[$peId], [
					"facing" => self::STAIR_FACE[$m & 3],
					"half" => ($m & 4) !== 0 ? "top" : "bottom",
				]);

			//--- 台阶 ---
			case 44: case 182:
				$types = self::STONE_SLABS[$peId];
				$name = $types[$m & 7] ?? reset($types);
				return (int)self::stateId($name, ["type" => ($m & 8) !== 0 ? "top" : "bottom"]);
			case 43: //双石台阶=完整方块
				$name = self::DOUBLE_STONE_SLABS[43][$m] ?? null;
				if($name === null){
					//8-15:高半位=平滑变体;取低 3 位类型再试
					$name = self::DOUBLE_STONE_SLABS[43][$m & 7] ?? "smooth_stone";
				}
				return self::defaultStateOf($name);
			case 157: //双木台阶=完整木板;type6=双泥砖台阶=泥砖;type7=泥砖台阶载体
				if(($m & 7) === 7){
					return (int)self::stateId("mud_brick_slab", ["type" => ($m & 8) !== 0 ? "top" : "bottom"]);
				}
				if(($m & 7) === 6){
					return (int)self::stateId("mud_brick_slab", ["type" => "double"]);
				}
				return self::defaultStateOf(["oak_planks", "spruce_planks", "birch_planks", "jungle_planks", "acacia_planks", "dark_oak_planks"][$m & 7] ?? "oak_planks");
			case 158: //木台阶
				$name = self::WOOD_SLABS[$m & 7] ?? "oak_slab";
				return (int)self::stateId($name, ["type" => ($m & 8) !== 0 ? "top" : "bottom"]);

			//--- 门(上半/下半) ---
			case 64: case 71: case 193: case 194: case 195: case 196: case 197:
				$name = self::DOORS[$peId];
				if(($m & 8) !== 0){ //上半:facing/open 不在自身 meta 里,取正下方下半
					$facing = "north";
					$open = false;
					if($neighborAt !== null){
						$below = $neighborAt(0, -1, 0);
						if($below !== null and $below[0] === $peId and ($below[1] & 8) === 0){
							$facing = self::DOOR_FACE[$below[1] & 3];
							$open = ($below[1] & 4) !== 0;
						}
					}
					return (int)self::stateId($name, [
						"half" => "upper",
						"hinge" => ($m & 1) !== 0 ? "right" : "left",
						"facing" => $facing,
						"open" => $open,
					]);
				}
				return (int)self::stateId($name, [
					"half" => "lower",
					"facing" => self::DOOR_FACE[$m & 3],
					"open" => ($m & 4) !== 0,
				]);

			//--- 活板门 ---
			case 96: case 167:
				return (int)self::stateId($peId === 96 ? "oak_trapdoor" : "iron_trapdoor", [
					"facing" => self::TRAPDOOR_FACE[$m & 3],
					"half" => ($m & 4) !== 0 ? "top" : "bottom",
					"open" => ($m & 8) !== 0,
				]);

			//--- 火把 ---
			case 50:
				$face = self::TORCH_FACE[$m] ?? null;
				if($face === null){
					return self::defaultStateOf("torch");
				}
				return (int)self::stateId("wall_torch", ["facing" => $face]);
			case 75: case 76:
				$face = self::TORCH_FACE[$m] ?? null;
				$lit = $peId === 76;
				if($face === null){
					return (int)self::stateId("redstone_torch", ["lit" => $lit]);
				}
				return (int)self::stateId("redstone_wall_torch", ["facing" => $face, "lit" => $lit]);

			//--- 梯子/告示牌(墙牌) ---
			case 65:
				return (int)self::stateId("ladder", ["facing" => self::HORIZ_FACE[$m] ?? "north"]);
			case 68:
				return (int)self::stateId("oak_wall_sign", ["facing" => self::HORIZ_FACE[$m] ?? "north"]);
			case 63: //立牌旋转 0-15
				return (int)self::stateId("oak_sign", ["rotation" => $m]);

			//--- 炉/箱/发射器/投掷器 ---
			case 61: case 62:
				return (int)self::stateId("furnace", [
					"facing" => self::HORIZ_FACE[$m] ?? "north",
					"lit" => $peId === 62,
				]);
			case 54: case 146:
				$props = ["facing" => self::HORIZ_FACE[$m] ?? "north"];
				$props["type"] = self::chestType($peMeta, $neighborAt);
				return (int)self::stateId($peId === 54 ? "chest" : "trapped_chest", $props);
			case 23: case 125:
				return (int)self::stateId($peId === 23 ? "dispenser" : "dropper", [
					"facing" => self::dispenserFace($m),
					"triggered" => ($m & 0x8) !== 0,
				]);
			//发射器 PE→Java 见上;放置反推时 meta 0(下)是合法值,不能被 ?: 吞掉

			//--- 床 ---
			case 26:
				return (int)self::stateId("red_bed", [
					"facing" => self::BED_FACE[$m & 3],
					"part" => ($m & 8) !== 0 ? "head" : "foot",
					"occupied" => false,
				]);

			//--- 栅栏门 ---
			case 107: case 183: case 184: case 185: case 186: case 187:
				$names = [
					107 => "oak_fence_gate", 183 => "spruce_fence_gate", 184 => "birch_fence_gate",
					185 => "jungle_fence_gate", 186 => "dark_oak_fence_gate", 187 => "acacia_fence_gate",
				];
				return (int)self::stateId($names[$peId], [
					"facing" => self::GATE_FACE[$m & 3],
					"open" => ($m & 4) !== 0,
					"in_wall" => false,
				]);

			//--- 栅栏/铁栏杆/玻璃板/石墙(连接由邻居决定) ---
			case 85:
				return self::connectionState("oak_fence", $peId, $neighborAt);
			case 101:
				return self::connectionState("iron_bars", $peId, $neighborAt);
			case 102:
				return self::connectionState("glass_pane", $peId, $neighborAt);
			case 113:
				return self::connectionState("nether_brick_fence", $peId, $neighborAt);
			case 139:
				$wallShape = BlockCarrier::shapeByBlock($peId, $m);
				$base = $wallShape !== null ? $wallShape[0] : (($m === 1) ? "mossy_cobblestone_wall" : "cobblestone_wall");
				return self::wallState($base, $peId, $neighborAt);

			//--- 压力板(PE meta 无激活信息) ---
			case 70:
				return self::defaultStateOf("stone_pressure_plate");
			case 72:
				return self::defaultStateOf("oak_pressure_plate");
			case 147:
				return self::defaultStateOf("light_weighted_pressure_plate");
			case 148:
				return self::defaultStateOf("heavy_weighted_pressure_plate");

			//--- 红石矿石/红石灯(lit 由方块 id 决定) ---
			case 73: case 74:
				return (int)self::stateId($m === 1 ? "deepslate_redstone_ore" : "redstone_ore", ["lit" => $peId === 74]); //meta1 深层红石载体(含发光态74)
			case 123: case 124:
				return (int)self::stateId("redstone_lamp", ["lit" => $peId === 124]);

			//--- 双红砂岩台阶 = 完整方块;type1-7 为石材装饰双台阶=对应完整方块 ---
			case 181:
				return self::defaultStateOf([
					0 => "red_sandstone", 1 => "cobbled_deepslate", 2 => "polished_deepslate",
					3 => "deepslate_bricks", 4 => "deepslate_tiles", 5 => "blackstone",
					6 => "polished_blackstone", 7 => "polished_blackstone_bricks",
				][$m & 7] ?? "red_sandstone");

			//--- 藤蔓 ---
			case 106:
				return (int)self::stateId("vine", [
					"south" => ($m & 1) !== 0,
					"west" => ($m & 2) !== 0,
					"north" => ($m & 4) !== 0,
					"east" => ($m & 8) !== 0,
					"up" => false,
				]);

			//--- 红石线 ---
			case 55:
				return self::redstoneWire($m, $neighborAt);

			//--- 轨道 ---
			case 66:
				return self::railState("rail", $m, $neighborAt);
			case 27: case 28: case 126:
				$names = [27 => "powered_rail", 28 => "detector_rail", 126 => "activator_rail"];
				$shape = ["north_south", "east_west", "ascending_east", "ascending_west", "ascending_north", "ascending_south"][$m & 7] ?? "north_south";
				$props = ["shape" => $shape];
				if($peId !== 28){
					$props["powered"] = ($m & 8) !== 0;
				}
				return (int)self::stateId($names[$peId], $props);

			//--- 石英/砂岩/红砂岩 ---
			case 155:
				if($m === 1){
					return self::defaultStateOf("chiseled_quartz_block");
				}
				if($m >= 2 and $m <= 4){
					return (int)self::stateId("quartz_pillar", ["axis" => ["y", "x", "z"][$m - 2]]);
				}
				return self::defaultStateOf("quartz_block");
			case 24:
				if($m === 1){
					return self::defaultStateOf("chiseled_sandstone");
				}
				if($m === 2){
					return self::defaultStateOf("smooth_sandstone");
				}
				return self::defaultStateOf("sandstone");
			case 179:
				if($m === 1){
					return self::defaultStateOf("chiseled_red_sandstone");
				}
				if($m === 2){
					return self::defaultStateOf("smooth_red_sandstone");
				}
				return self::defaultStateOf("red_sandstone");

			//--- 铁砧 ---
			case 145:
				$names = ["anvil", "chipped_anvil", "damaged_anvil"];
				$idx = ($m >> 2) & 3;
				$name = $names[$idx >= 2 ? 2 : $idx] ?? "anvil";
				return (int)self::stateId($name, ["facing" => self::HORIZ_INDEX_FACE[$m & 3]]);

			//--- 作物/生长 ---
			case 6: //树苗:meta&7 种类,0x8 阶段
				$names = ["oak", "spruce", "birch", "jungle", "acacia", "dark_oak"];
				$sp = $names[$m & 7] ?? "oak";
				if(!isset(self::$defaultStates[$sp . "_sapling"])){
					$sp = "oak";
				}
				return (int)self::stateId($sp . "_sapling", ["stage" => ($m & 8) !== 0 ? 1 : 0]);
			case 31: //草丛
				if($m === 1){
					return self::defaultStateOf("fern");
				}
				if($m === 2){
					return self::defaultStateOf("dead_bush");
				}
				return self::defaultStateOf("grass");
			case 59:
				return (int)self::stateId("wheat", ["age" => min($m, 7)]);
			case 141:
				return (int)self::stateId("carrots", ["age" => min($m, 7)]);
			case 142:
				return (int)self::stateId("potatoes", ["age" => min($m, 7)]);
			case 244:
				return (int)self::stateId("beetroots", ["age" => min($m, 3)]);
			case 104:
				return (int)self::stateId("pumpkin_stem", ["age" => min($m, 7)]);
			case 105:
				return (int)self::stateId("melon_stem", ["age" => min($m, 7)]);
			case 115:
				return (int)self::stateId("nether_wart", ["age" => min($m, 3)]);
			case 60:
				return (int)self::stateId("farmland", ["moisture" => min($m, 7)]);
			case 92:
				return (int)self::stateId("cake", ["bites" => min($m, 6)]);
			case 51:
				return (int)self::stateId("fire", ["age" => min($m, 15)]);
			case 81:
				return (int)self::stateId("cactus", ["age" => min($m, 15)]);
			case 83:
				return (int)self::stateId("sugar_cane", ["age" => min($m, 15)]);
			case 78:
				return (int)self::stateId("snow", ["layers" => max(1, min($m + 1, 8))]);
			case 127:
				return (int)self::stateId("cocoa", [
					"age" => min((($m >> 2) & 3), 2),
					"facing" => self::COCOA_FACE[$m & 3],
				]);
			case 175: //双株植物
				list($name) = self::DOUBLE_PLANTS[$m & 7] ?? ["tall_grass"];
				return (int)self::stateId($name, ["half" => ($m & 8) !== 0 ? "upper" : "lower"]);

			//--- 干草/南瓜 ---
			case 170:
				return (int)self::stateId("hay_block", ["axis" => [0 => "y", 1 => "x", 2 => "z"][$m & 3] ?? "y"]);
			case 91:
				return (int)self::stateId("jack_o_lantern", ["facing" => self::HORIZ_FACE[$m] ?? "north"]);
			case 86:
				return self::defaultStateOf("pumpkin");

			//--- 传送门/框架 ---
			case 90:
				return (int)self::stateId("nether_portal", ["axis" => $m === 1 ? "x" : "z"]);
			case 119:
				return self::defaultStateOf("end_portal");
			case 120:
				return (int)self::stateId("end_portal_frame", [
					"facing" => self::HORIZ_INDEX_FACE[$m & 3],
					"eye" => ($m & 4) !== 0,
				]);

			//--- 活塞/漏斗/比较器/观察者 ---
			case 29: case 33:
				return (int)self::stateId($peId === 29 ? "sticky_piston" : "piston", [
					"facing" => self::dispenserFace($m & 0x7),
					"extended" => ($m & 0x8) !== 0,
				]);
			case 34:
				return (int)self::stateId("piston_head", [
					"facing" => self::dispenserFace($m & 0x7),
					"type" => ($m & 0x8) !== 0 ? "sticky" : "normal",
					"short" => false,
				]);
			case 154:
				return (int)self::stateId("hopper", [
					"facing" => self::dispenserFace($m & 0x7),
					"enabled" => ($m & 0x8) === 0,
				]);
			case 149: case 150:
				return (int)self::stateId("comparator", [
					"facing" => self::REPEATER_FACE[$m & 3],
					"mode" => ($m & 0x4) !== 0 ? "subtract" : "compare",
					"powered" => $peId === 150,
				]);
			case 218:
				return (int)self::stateId("observer", [
					"facing" => self::dispenserFace($m & 0x7),
					"powered" => ($m & 0x8) !== 0,
				]);
			case 45:
				if($m === 2){
					//标靶载体:power 由服务端静态表决定,区块序列化无坐标上下文,取 0
					return (int)self::stateId("target", ["power" => 0]);
				}
				return self::defaultStateOf("bricks");

			//--- 中继器/拉杆/按钮/绊线钩 ---
			case 93: case 94:
				return (int)self::stateId("repeater", [
					"facing" => self::REPEATER_FACE[$m & 3],
					"delay" => min((($m >> 2) & 3) + 1, 4),
					"powered" => $peId === 94,
					"locked" => false,
				]);
			case 69:
				return self::leverLike("lever", $m);
			case 77: case 143:
				return self::buttonLike($peId === 77 ? "stone_button" : "oak_button", $m);
			case 131:
				return (int)self::stateId("tripwire_hook", [
					"facing" => self::HORIZ_INDEX_FACE[$m & 3],
					"attached" => ($m & 4) !== 0,
					"powered" => ($m & 8) !== 0,
				]);
			case 132:
				return self::tripwire($m, $neighborAt);

			//--- 炼药锅(现代按水位拆方块) ---
			case 118:
				if($m >= 1 and $m <= 3){
					return (int)self::stateId("water_cauldron", ["level" => $m]);
				}
				return self::defaultStateOf("cauldron");

			//--- 探测器(1.19.2 无独立倒置方块,视觉相同) ---
			case 151: case 178:
				return self::defaultStateOf("daylight_detector");

			//--- 蘑菇块(简化:0=全皮,10=茎,其余全皮) ---
			case 99: case 100:
				$base = $peId === 99 ? "brown_mushroom_block" : "red_mushroom_block";
				if($m === 10){
					return self::defaultStateOf("mushroom_stem");
				}
				return (int)self::stateId($base, ["north" => true, "east" => true, "south" => true, "west" => true, "up" => true, "down" => true]);

			//--- 头颅/展示框/反应核/故障块 ---
			case 199:
				return self::defaultStateOf("air"); //Java 侧展示框是实体
			case 247: case 255: case 439:
				return self::defaultStateOf("stone");
		}

		//--- 通用路径 ---
		if(isset(self::META[$peId])){
			$metaTable = self::META[$peId];
			$name = isset($metaTable[$m]) ? $metaTable[$m] : reset($metaTable);
		}else{
			$name = self::SIMPLE[$peId] ?? null;
		}
		if($name === null or !isset(self::$defaultStates[$name])){
			$name = "stone"; //未知兜底,保证区块不出现非法 state
		}
		return self::$defaultStates[$name];
	}

	private static function defaultStateOf(string $name) : int{
		return self::$defaultStates[$name] ?? self::$defaultStates["stone"];
	}

	/** 发射器朝向:0=下,1=上,2=北,3=南,4=西,5=东 */
	private static function dispenserFace(int $m) : string{
		static $f = ["down", "up", "north", "south", "west", "east"];
		return $f[$m & 7] ?? "north";
	}

	/** 拉杆/按钮:位 0x8=激活;0-7 朝向组合 */
	private static function leverLike(string $name, int $m){
		$on = ($m & 8) !== 0;
		$base = $m & 7;
		//墙面:1=东,2=西,3=南,4=北;5/6=地面;0/7=天花板
		$wall = [1 => "east", 2 => "west", 3 => "south", 4 => "north"];
		if(isset($wall[$base])){
			return (int)self::stateId($name, ["face" => "wall", "facing" => $wall[$base], "powered" => $on]);
		}
		if($base === 5 or $base === 6){
			return (int)self::stateId($name, ["face" => "floor", "facing" => $base === 5 ? "east" : "north", "powered" => $on]);
		}
		//0/7:天花板
		return (int)self::stateId($name, ["face" => "ceiling", "facing" => $base === 0 ? "north" : "east", "powered" => $on]);
	}

	/**
	 * 按钮:meta&7 是点击面索引(WoodenButton::place() 直接 meta=$face),与拉杆编码完全不同;
	 * 位 0x8=按下。地面/天花板按钮 PE 不存朝向,facing 取 north 默认。
	 */
	private static function buttonLike(string $name, int $m){
		$on = ($m & 8) !== 0;
		$base = $m & 7;
		$wall = [2 => "north", 3 => "south", 4 => "west", 5 => "east"];
		if(isset($wall[$base])){
			return (int)self::stateId($name, ["face" => "wall", "facing" => $wall[$base], "powered" => $on]);
		}
		if($base === 1){
			return (int)self::stateId($name, ["face" => "floor", "facing" => "north", "powered" => $on]);
		}
		//0(天花板)及非法值
		return (int)self::stateId($name, ["face" => "ceiling", "facing" => "north", "powered" => $on]);
	}

	/** 双箱 type:同朝向相邻箱 → left/right */
	private static function chestType(int $peMeta, ?callable $neighborAt) : string{
		if($neighborAt === null){
			return "single";
		}
		$facing = self::HORIZ_FACE[$peMeta & 7] ?? null;
		if($facing === null){
			return "single";
		}
		//左 = facing 逆时针 90°(north→west,west→south,south→east,east→north)
		$leftOf = ["north" => [-1, 0], "west" => [0, 1], "south" => [1, 0], "east" => [0, -1]];
		$rightOf = ["north" => [1, 0], "east" => [0, 1], "south" => [-1, 0], "west" => [0, -1]];
		foreach([$leftOf[$facing], $rightOf[$facing]] as $i => $off){
			$n = $neighborAt($off[0], 0, $off[1]);
			if($n !== null and ($n[0] === 54 or $n[0] === 146) and ($n[1] & 7) === ($peMeta & 7)){
				return $i === 0 ? "left" : "right";
			}
		}
		return "single";
	}

	/** 红石线:power=meta,连接由邻居决定 */
	private static function redstoneWire(int $m, ?callable $neighborAt) : int{
		$props = ["power" => $m & 0xF];
		foreach(["north" => [0, -1], "south" => [0, 1], "east" => [1, 0], "west" => [-1, 0]] as $key => $off){
			$v = "none";
			if($neighborAt !== null){
				$n = $neighborAt($off[0], 0, $off[1]);
				$up = $neighborAt($off[0], 1, $off[1]);
				if($n !== null and $n[0] === 55){
					$v = "side";
				}
				if($up !== null and $up[0] === 55 and ($n === null or self::nonSolid($n[0]))){
					$v = "up";
				}
			}
			$props[$key] = $v;
		}
		return (int)self::stateId("redstone_wire", $props);
	}

	/** 栅栏/玻璃板/铁栏杆:四向连接布尔 */
	private static function connectionState(string $name, int $peId, ?callable $neighborAt) : int{
		$props = [];
		foreach(["north" => [0, -1], "east" => [1, 0], "south" => [0, 1], "west" => [-1, 0]] as $key => $off){
			$v = false;
			if($neighborAt !== null){
				$n = $neighborAt($off[0], 0, $off[1]);
				if($n !== null){
					$v = !self::nonSolid($n[0]) or self::sameFamily($peId, $n[0]) or isset(self::STAIRS[$n[0]]) or $n[0] === 44 or $n[0] === 158 or $n[0] === 107 or isset(self::DOORS[$n[0]]);
				}
			}
			$props[$key] = $v;
		}
		return (int)self::stateId($name, $props);
	}

	/** 墙:四向连接(none/low)+ up */
	private static function wallState(string $name, int $peId, ?callable $neighborAt) : int{
		$conn = ["north" => false, "east" => false, "south" => false, "west" => false];
		if($neighborAt !== null){
			foreach($conn as $key => $_){
				$off = ["north" => [0, -1], "east" => [1, 0], "south" => [0, 1], "west" => [-1, 0]][$key];
				$n = $neighborAt($off[0], 0, $off[1]);
				if($n !== null){
					$conn[$key] = !self::nonSolid($n[0]) or self::sameFamily($peId, $n[0]) or isset(self::STAIRS[$n[0]]) or $n[0] === 44 or $n[0] === 158 or $n[0] === 107 or isset(self::DOORS[$n[0]]);
				}
			}
		}
		//up:两向成直线且无转角时为 false,其余 true
		$lineNS = $conn["north"] and $conn["south"] and !$conn["east"] and !$conn["west"];
		$lineEW = $conn["east"] and $conn["west"] and !$conn["north"] and !$conn["south"];
		$props = [
			"north" => $conn["north"] ? "low" : "none",
			"east" => $conn["east"] ? "low" : "none",
			"south" => $conn["south"] ? "low" : "none",
			"west" => $conn["west"] ? "low" : "none",
			"up" => !($lineNS or $lineEW),
		];
		return (int)self::stateId($name, $props);
	}

	/** 轨道 shape:由相邻轨道推断直线/斜坡/弯道 */
	private static function railState(string $name, int $m, ?callable $neighborAt) : int{
		if($neighborAt === null){
			//无邻居上下文:按 meta 直译(0-5 直线/斜坡,6-9 弯道)
			if($m >= 6 and $m <= 9){
				$curves = ["south_east", "south_west", "north_west", "north_east"];
				return (int)self::stateId($name, ["shape" => $curves[$m - 6]]);
			}
			$straight = ["north_south", "east_west", "ascending_east", "ascending_west", "ascending_north", "ascending_south"];
			return (int)self::stateId($name, ["shape" => $straight[$m & 7] ?? "north_south"]);
		}
		//邻居感知:收集 4 邻轨道
		$isRail = function($n){
			return $n !== null and ($n[0] === 66 or $n[0] === 27 or $n[0] === 28 or $n[0] === 126);
		};
		$N = $isRail($neighborAt(0, 0, -1));
		$S = $isRail($neighborAt(0, 0, 1));
		$E = $isRail($neighborAt(1, 0, 0));
		$W = $isRail($neighborAt(-1, 0, 0));
		$upE = $isRail($neighborAt(1, 1, 0)); $downE = $isRail($neighborAt(1, -1, 0));
		$upW = $isRail($neighborAt(-1, 1, 0)); $downW = $isRail($neighborAt(-1, -1, 0));
		$upS = $isRail($neighborAt(0, 1, 1)); $downS = $isRail($neighborAt(0, -1, 1));
		$upN = $isRail($neighborAt(0, 1, -1)); $downN = $isRail($neighborAt(0, -1, -1));
		$shape = null;
		if(($upE and !$W) or ($downW and !$E)){
			$shape = "ascending_east";
		}elseif(($upW and !$E) or ($downE and !$W)){
			$shape = "ascending_west";
		}elseif(($upS and !$N) or ($downN and !$S)){
			$shape = "ascending_south";
		}elseif(($upN and !$S) or ($downS and !$N)){
			$shape = "ascending_north";
		}elseif($S and $E and !$N and !$W){
			$shape = "south_east";
		}elseif($S and $W and !$N and !$E){
			$shape = "south_west";
		}elseif($N and $W and !$S and !$E){
			$shape = "north_west";
		}elseif($N and $E and !$S and !$W){
			$shape = "north_east";
		}elseif(($N and $S) or ($E and $W) or ($N xor $S) or ($E xor $W)){
			$shape = ($N and $S) ? "north_south" : "east_west";
		}
		if($shape === null){
			$shape = "north_south";
		}
		return (int)self::stateId($name, ["shape" => $shape]);
	}

	/** 绊线:连接由同绊线邻居决定 */
	private static function tripwire(int $m, ?callable $neighborAt) : int{
		$props = ["powered" => ($m & 4) !== 0, "attached" => ($m & 8) !== 0];
		foreach(["north" => [0, -1], "south" => [0, 1], "east" => [1, 0], "west" => [-1, 0]] as $key => $off){
			$v = false;
			if($neighborAt !== null){
				$n = $neighborAt($off[0], 0, $off[1]);
				$v = $n !== null and ($n[0] === 132 or $n[0] === 131);
			}
			$props[$key] = $v;
		}
		return (int)self::stateId("tripwire", $props);
	}

	/* ================================================================
	 * Java → PE 反向翻译(放置方块用)
	 * ================================================================ */

	/** 未知 Java 方块 → PE 回退族(按后缀) */
	private static function fallbackPe(string $name) : ?array{
		foreach([
			"_stairs" => [53, 0],
			"_slab" => [44, 0],
			"_wall" => [139, 0],
			"_fence_gate" => [107, 0],
			"_fence" => [85, 0],
			"_door" => [64, 0],
			"_trapdoor" => [96, 0],
			"_button" => [77, 0],
			"_pressure_plate" => [70, 0],
			"_sign" => [63, 0],
			"_bed" => [26, 0],
			"_anvil" => [145, 0],
			"_banner" => null,
			"_carpet" => [171, 0],
			"_terracotta" => [159, 0],
			"_stained_glass" => [20, 0],
			"_log" => [17, 0],
			"_wood" => [17, 0],
			"_leaves" => [18, 0],
			"_planks" => [5, 0],
			"_sapling" => [6, 0],
			"_ore" => [1, 0],
			"_wool" => [35, 0],
			"_candle" => null,
			"deepslate" => [1, 0],
			"copper" => [1, 0],
			"_copper" => [1, 0],
		] as $suffix => $pe){
			if($pe === null){
				//显式拒绝的族(旗帜/蜡烛等 PE 无对应物):返回 null,不许再落到石头兜底
				if(substr($name, -strlen($suffix)) === $suffix){
					return null;
				}
				continue;
			}
			if($suffix === "deepslate" or $suffix === "copper"){
				if(strpos($name, $suffix) !== false){
					return $pe;
				}
				continue;
			}
			if(substr($name, -strlen($suffix)) === $suffix){
				return $pe;
			}
		}
		//未知方块返回 null:调用方应放弃放置,而不是静默在世界里生成一块石头
		return null;
	}

	/** Java facing(字符串) → PE 楼梯 meta&3 */
	private static function facingToStairMeta(string $facing) : int{
		$flip = array_flip(self::STAIR_FACE); //east=0,west=1,south=2,north=3
		return $flip[$facing] ?? 0;
	}

	/** Java 放置时的水平朝向(从 yaw):yaw 0=南,90=西,180=北,270=东 */
	private static function yawFacing(float $yaw) : string{
		$dirs = ["south", "west", "north", "east"];
		$idx = (int)floor((fmod($yaw, 360) + 360) % 360 / 90 + 0.5) % 4;
		return $dirs[$idx];
	}

	/**
	 * Java state id → PE (id, meta) 放置翻译
	 *
	 * @return array[] 格子列表 [[dx,dy,dz,peId,peMeta], ...];无法翻译返回空数组(调用方放弃放置)
	 */
	public static function peFromState(int $stateId, float $yaw) : array{
		self::init();
		$info = self::stateProps($stateId);
		if($info === null){
			return [];
		}
		$name = $info["name"];
		$p = $info["props"];
		$facing = $p["facing"] ?? self::yawFacing($yaw); //多数方块放置朝向=玩家朝向

		//形状载体楼梯/栅栏门:物种位 bit3 + 低位朝向
		$shapeCarrier = BlockCarrier::shapeCarrierFor($name);
		if($shapeCarrier !== null){
			if(substr($name, -7) === "_stairs"){
				return [[0, 0, 0, $shapeCarrier[0], 8 | self::facingToStairMeta($facing) | (($p["half"] ?? "bottom") === "top" ? 4 : 0)]];
			}
			$f = array_search($facing, self::GATE_FACE, true);
			return [[0, 0, 0, $shapeCarrier[0], 8 | ($f === false ? 0 : $f) | (($p["open"] ?? false) ? 4 : 0)]];
		}
		//普通载体优先于后缀族开关(_log/_leaves 等会把新木种吞成橡木)
		$carrier = BlockCarrier::carrierFor($name);
		if($carrier !== null){
			$meta = $carrier[1];
			if($name === "mangrove_slab"){
				$meta = ($p["type"] ?? "bottom") === "top" ? 11 : ((($p["type"] ?? "bottom") === "double") ? 12 : 10);
			}elseif($name === "mud_brick_slab" and ($p["type"] ?? "bottom") === "double"){
				$meta = 6;
			}elseif(substr($name, -5) === "_slab" and ($p["type"] ?? "bottom") === "top"){
				$meta |= 8;
			}elseif($name === "soul_wall_torch"){
				$meta = 7 + (array_search($facing, ["east", "west", "south", "north"], true) ?: 0);
			}elseif(($name === "azalea_leaves" or $name === "flowering_azalea_leaves") and !empty($p["persistent"])){
				$meta |= 4;
			}
			return [[0, 0, 0, $carrier[0], $meta]];
		}

		switch(true){
			//--- 原木(树种低2位 + 轴高2位)/树叶(树种低2位 + 持续0x4) ---
			case substr($name, -4) === "_log":
				$species = substr($name, 0, -4);
				$id = isset(self::LOG_SPECIES[$species]) ? self::LOG_SPECIES[$species][0] : 17;
				$sm = isset(self::LOG_SPECIES[$species]) ? self::LOG_SPECIES[$species][1] : 0;
				$axis = ["y" => 0, "x" => 4, "z" => 8][$p["axis"] ?? "y"] ?? 0;
				return [[0, 0, 0, $id, $sm | $axis]];
			case substr($name, -7) === "_leaves":
				$species = substr($name, 0, -7);
				$id = isset(self::LOG_SPECIES[$species]) ? self::LOG_SPECIES[$species][2] : 18;
				$sm = isset(self::LOG_SPECIES[$species]) ? self::LOG_SPECIES[$species][3] : 0;
				$pers = !empty($p["persistent"]) ? 4 : 0;
				return [[0, 0, 0, $id, $sm | $pers]];

			//--- 楼梯 ---
			case isset(self::STAIRS_FLIP[$name]):
				//楼梯 facing=踏步面朝向;PE meta 按同族直译,载体材质位(bit3)叠加
				$flip = self::STAIRS_FLIP[$name];
				$stairId = is_array($flip) ? $flip[0] : $flip;
				$variantBit = is_array($flip) ? $flip[1] : 0;
				return [[0, 0, 0, $stairId, $variantBit | self::facingToStairMeta($facing) | (($p["half"] ?? "bottom") === "top" ? 4 : 0)]];

			//--- 门(双格) ---
			case isset(self::DOORS_FLIP[$name]):
				$id = self::DOORS_FLIP[$name];
				$f = array_search($facing, self::DOOR_FACE, true);
				$hinge = ($p["hinge"] ?? "left") === "right" ? 1 : 0;
				if(($p["half"] ?? "lower") === "upper"){
					return [[0, 0, 0, $id, 0x8 | $hinge]];
				}
				$open = ($p["open"] ?? false) ? 4 : 0;
				return [
					[0, 0, 0, $id, $f | $open],
					[0, 1, 0, $id, 0x8 | $hinge],
				];

			//--- 床(双格) ---
			case $name === "red_bed":
				$f = array_search($facing, self::BED_FACE, true);
				if(($p["part"] ?? "foot") === "head"){
					return [[0, 0, 0, 26, $f | 0x8]];
				}
				$opp = ["north" => [0, -1], "south" => [0, 1], "west" => [-1, 0], "east" => [1, 0]][$facing] ?? [0, -1];
				return [
					[0, 0, 0, 26, $f],
					[$opp[0], 0, $opp[1], 26, $f | 0x8],
				];

			//--- 台阶 ---
			case isset(self::SLAB_FLIP[$name]):
				list($id, $type) = self::SLAB_FLIP[$name];
				return [[0, 0, 0, $id, $type | (($p["type"] ?? "bottom") === "top" ? 8 : 0)]];

			//--- 活板门 ---
			case $name === "oak_trapdoor" or $name === "iron_trapdoor":
				$f = array_search($facing, self::TRAPDOOR_FACE, true);
				$meta = $f | (($p["half"] ?? "bottom") === "top" ? 4 : 0) | (($p["open"] ?? false) ? 8 : 0);
				return [[0, 0, 0, $name === "iron_trapdoor" ? 167 : 96, $meta]];

			//--- 火把 ---
			case $name === "torch":
				return [[0, 0, 0, 50, 0]];
			case $name === "wall_torch" or $name === "soul_wall_torch" or $name === "redstone_wall_torch":
				if($name === "redstone_wall_torch"){
					return [[0, 0, 0, 75, self::TORCH_META[$facing] ?? 0]];
				}
				return [[0, 0, 0, 50, self::TORCH_META[$facing] ?? 0]];
			case $name === "redstone_torch":
				return [[0, 0, 0, 76, 0]];

			//--- 梯子/告示牌 ---
			case $name === "ladder":
				return [[0, 0, 0, 65, self::FACE_BY_KEY[$facing] ?? 2]];
			case $name === "oak_wall_sign" or substr($name, -9) === "_wall_sign":
				return [[0, 0, 0, 68, self::FACE_BY_KEY[$facing] ?? 2]];
			case substr($name, -5) === "_sign":
				return [[0, 0, 0, 63, (int)($p["rotation"] ?? 0)]];

			//--- 容器/功能方块(facing 2-5) ---
			case $name === "furnace" or $name === "blast_furnace":
				return [[0, 0, 0, 61, self::FACE_BY_KEY[$facing] ?? 2]];
			case $name === "chest" or $name === "trapped_chest" or $name === "ender_chest":
				return [[0, 0, 0, $name === "trapped_chest" ? 146 : 54, self::FACE_BY_KEY[$facing] ?? 2]];
			case $name === "dispenser":
				$i = array_search($facing, ["down", "up", "north", "south", "west", "east"], true);
				return [[0, 0, 0, 23, $i === false ? 2 : (int)$i]];
			case $name === "dropper":
				$i = array_search($facing, ["down", "up", "north", "south", "west", "east"], true);
				return [[0, 0, 0, 125, $i === false ? 2 : (int)$i]];

			//--- 栅栏门 ---
			case isset(self::GATE_FLIP[$name]):
				$f = array_search($facing, self::GATE_FACE, true);
				return [[0, 0, 0, self::GATE_FLIP[$name], $f | (($p["open"] ?? false) ? 4 : 0)]];

			//--- 藤蔓 ---
			case $name === "vine":
				$meta = (($p["south"] ?? false) ? 1 : 0) | (($p["west"] ?? false) ? 2 : 0) | (($p["north"] ?? false) ? 4 : 0) | (($p["east"] ?? false) ? 8 : 0);
				return [[0, 0, 0, 106, $meta]];

			//--- 雪/蛋糕/耕地/作物 ---
			case $name === "snow":
				return [[0, 0, 0, 78, max(0, min(((int)($p["layers"] ?? 1)) - 1, 7))]];
			case $name === "cake":
				return [[0, 0, 0, 92, (int)($p["bites"] ?? 0)]];
			case $name === "farmland":
				return [[0, 0, 0, 60, (int)($p["moisture"] ?? 0)]];
			case $name === "wheat":
				return [[0, 0, 0, 59, (int)($p["age"] ?? 0)]];
			case $name === "carrots":
				return [[0, 0, 0, 141, (int)($p["age"] ?? 0)]];
			case $name === "potatoes":
				return [[0, 0, 0, 142, (int)($p["age"] ?? 0)]];
			case $name === "beetroots":
				return [[0, 0, 0, 244, (int)($p["age"] ?? 0)]];
			case $name === "nether_wart":
				return [[0, 0, 0, 115, (int)($p["age"] ?? 0)]];
			case $name === "sugar_cane":
				return [[0, 0, 0, 83, 0]];
			case $name === "cactus":
				return [[0, 0, 0, 81, 0]];
			case $name === "grass":
				return [[0, 0, 0, 31, 0]];
			case $name === "fern":
				return [[0, 0, 0, 31, 1]];
			case $name === "dead_bush":
				return [[0, 0, 0, 32, 0]];

			//--- 双株植物(双格) ---
			case isset(self::DOUBLE_PLANTS_FLIP[$name]):
				$m = self::DOUBLE_PLANTS_FLIP[$name];
				if(($p["half"] ?? "lower") === "upper"){
					return [[0, 0, 0, 175, $m | 0x8]];
				}
				return [
					[0, 0, 0, 175, $m],
					[0, 1, 0, 175, $m | 0x8],
				];

			//--- 石英/砂岩/干草/铁砧/传送门 ---
			case $name === "quartz_pillar":
				return [[0, 0, 0, 155, ["y" => 2, "x" => 3, "z" => 4][$p["axis"] ?? "y"]]];
			case $name === "chiseled_quartz_block":
				return [[0, 0, 0, 155, 1]];
			case $name === "quartz_block":
				return [[0, 0, 0, 155, 0]];
			case $name === "smooth_sandstone":
				return [[0, 0, 0, 24, 2]];
			case $name === "chiseled_sandstone":
				return [[0, 0, 0, 24, 1]];
			case $name === "sandstone":
				return [[0, 0, 0, 24, 0]];
			case $name === "smooth_red_sandstone":
				return [[0, 0, 0, 179, 2]];
			case $name === "chiseled_red_sandstone":
				return [[0, 0, 0, 179, 1]];
			case $name === "red_sandstone":
				return [[0, 0, 0, 179, 0]];
			case $name === "hay_block":
				return [[0, 0, 0, 170, ["y" => 0, "x" => 1, "z" => 2][$p["axis"] ?? "y"]]];
			case $name === "anvil" or $name === "chipped_anvil" or $name === "damaged_anvil":
				$dmg = $name === "anvil" ? 0 : ($name === "chipped_anvil" ? 1 : 2);
				$f = array_search($facing, self::HORIZ_INDEX_FACE, true);
				return [[0, 0, 0, 145, $f | ($dmg << 2)]];
			case $name === "nether_portal":
				return [[0, 0, 0, 90, ($p["axis"] ?? "z") === "x" ? 1 : 0]];

			//--- 水/岩浆 ---
			case $name === "water":
				return [[0, 0, 0, 9, 0]];
			case $name === "lava":
				return [[0, 0, 0, 11, 0]];

			//--- 炼药锅/中继器/侦测器 ---
			case $name === "cauldron" or $name === "water_cauldron":
				$lvl = $name === "cauldron" ? 0 : (int)($p["level"] ?? 1);
				return [[0, 0, 0, 118, $lvl]];
			case $name === "piston" or $name === "sticky_piston":
				$i = array_search($facing, ["down", "up", "north", "south", "west", "east"], true);
				return [[0, 0, 0, $name === "sticky_piston" ? 29 : 33, ($i === false ? 2 : (int)$i) | (($p["extended"] ?? false) ? 8 : 0)]];
			case $name === "hopper":
				$i = array_search($facing, ["down", "up", "north", "south", "west", "east"], true);
				return [[0, 0, 0, 154, ($i === false ? 0 : (int)$i) | (($p["enabled"] ?? true) ? 0 : 8)]];
			case $name === "comparator":
				$f = array_search($facing, self::REPEATER_FACE, true);
				return [[0, 0, 0, ($p["powered"] ?? false) ? 150 : 149, ($f === false ? 0 : (int)$f) | (($p["mode"] ?? "compare") === "subtract" ? 4 : 0)]];
			case $name === "observer":
				$i = array_search($facing, ["down", "up", "north", "south", "west", "east"], true);
				return [[0, 0, 0, 218, ($i === false ? 2 : (int)$i) | (($p["powered"] ?? false) ? 8 : 0)]];
			case $name === "repeater":
				$f = array_search($facing, self::REPEATER_FACE, true);
				$delay = max(1, min((int)($p["delay"] ?? 1), 4));
				return [[0, 0, 0, ($p["powered"] ?? false) ? 94 : 93, $f | (($delay - 1) << 2)]];
			case $name === "daylight_detector":
				return [[0, 0, 0, 151, 0]];
			case $name === "daylight_detector_inverted":
				return [[0, 0, 0, 178, 0]];

			//--- 头颅/花盆/切石机 ---
			case $name === "skeleton_skull" or substr($name, -5) === "_head" or substr($name, -5) === "_skull":
				return [[0, 0, 0, 144, 0]];
			case $name === "flower_pot" or substr($name, 0, 10) === "potted_":
				return [[0, 0, 0, 140, 0]];
			case $name === "stonecutter":
				return [[0, 0, 0, 245, 0]];
			case $name === "crying_obsidian":
				return [[0, 0, 0, 246, 0]];
			case $name === "obsidian":
				return [[0, 0, 0, 49, 0]];
			case $name === "cobweb":
				return [[0, 0, 0, 30, 0]];
			case $name === "lily_pad":
				return [[0, 0, 0, 111, 0]];
			case $name === "enchanting_table":
				return [[0, 0, 0, 116, 0]];
			case $name === "brewing_stand":
				return [[0, 0, 0, 117, 0]];
			case $name === "tripwire_hook":
				$f = array_search($facing, self::HORIZ_INDEX_FACE, true);
				return [[0, 0, 0, 131, $f]];
			case $name === "cocoa":
				$f = array_search($facing, self::COCOA_FACE, true);
				$age = max(0, min((int)($p["age"] ?? 0), 2));
				return [[0, 0, 0, 127, $f | ($age << 2)]];
			case $name === "lever":
				$face = $p["face"] ?? "wall";
				if($face === "wall"){
					$meta = ["east" => 1, "west" => 2, "south" => 3, "north" => 4][$facing] ?? 3;
				}elseif($face === "floor"){
					$meta = ($facing === "east" or $facing === "west") ? 5 : 6;
				}else{ //ceiling
					$meta = ($facing === "east" or $facing === "west") ? 7 : 0;
				}
				return [[0, 0, 0, 69, $meta | (($p["powered"] ?? false) ? 8 : 0)]];
			case $name === "stone_button" or $name === "oak_button" or substr($name, -7) === "_button":
				$face = $p["face"] ?? "wall";
				if($face === "wall"){
					$meta = self::FACE_BY_KEY[$facing] ?? 2;
				}elseif($face === "floor"){
					$meta = 1;
				}else{ //ceiling
					$meta = 0;
				}
				return [[0, 0, 0, $name === "stone_button" ? 77 : 143, $meta | (($p["powered"] ?? false) ? 8 : 0)]];
			case $name === "air":
				return [[0, 0, 0, 0, 0]];
		}

		//--- 名称直反查(SIMPLE/META 中的普通方块) ---
		$pe = self::nameToPe($name);
		if($pe !== null){
			return [[0, 0, 0, $pe[0], $pe[1]]];
		}
		$pe = self::fallbackPe($name);
		if($pe === null){
			return [];
		}
		return [[0, 0, 0, $pe[0], $pe[1]]];
	}

	/** PE (id,meta) → Java 名(掉落物品/合成用) */
	public static function javaName(int $peId, int $peMeta) : string{
		self::init();
		$m = $peMeta & 0xf;
		//楼梯/台阶/门/墙等复用翻译 switch,把 state 名剥出来
		$stateId = self::toJava($peId, $peMeta);
		$info = self::stateProps($stateId);
		if($info !== null){
			return $info["name"];
		}
		return "stone";
	}

	/**
	 * Java 方块名 → PE (id, meta)(默认朝向);未知返回 null,调用方自行兜底
	 * @return int[]|null
	 */
	public static function nameToPe(string $javaName) : ?array{
		self::init();
		self::buildReverse();
		if(isset(self::$reverse[$javaName])){
			return self::$reverse[$javaName];
		}
		return null;
	}

	/** @var array javaName => [peId, peMeta] */
	private static $reverse = [];

	/** 反向表:SIMPLE/META/楼梯/台阶/门 等 → PE (id, meta) */
	private static function buildReverse(){
		if(self::$reverse !== []){
			return;
		}
		foreach(BlockCarrier::allEntries() as $name => $e){ //含形状载体物品形态
			self::$reverse[$name] = [$e[0], $e[1]];
		}
		foreach(BlockCarrier::SHAPE_CARRIERS as $name => $e){
			self::$reverse[$name] = [$e[0], 8];
		}
		foreach(self::SIMPLE as $peId => $name){
			if($peId !== 0 and !isset(self::$reverse[$name])){
				self::$reverse[$name] = [$peId, 0];
			}
		}
		foreach(self::META as $peId => $metas){
			foreach($metas as $meta => $name){
				if(!isset(self::$reverse[$name])){
					self::$reverse[$name] = [$peId, (int)$meta];
				}
			}
		}
		foreach(self::STAIRS as $peId => $name){
			if(!isset(self::$reverse[$name])){
				self::$reverse[$name] = [$peId, 0];
			}
		}
		foreach(self::DOORS as $peId => $name){
			if(!isset(self::$reverse[$name])){
				self::$reverse[$name] = [$peId, 0];
			}
		}
		foreach(self::STONE_SLABS as $peId => $types){
			foreach($types as $meta => $name){
				if(!isset(self::$reverse[$name])){
					self::$reverse[$name] = [$peId, (int)$meta];
				}
			}
		}
		foreach(self::WOOD_SLABS as $meta => $name){
			if(!isset(self::$reverse[$name])){
				self::$reverse[$name] = [158, $meta];
			}
		}
		foreach([
			"oak_trapdoor" => 96, "iron_trapdoor" => 167,
			"oak_fence_gate" => 107, "spruce_fence_gate" => 183, "birch_fence_gate" => 184,
			"jungle_fence_gate" => 185, "dark_oak_fence_gate" => 186, "acacia_fence_gate" => 187,
			"oak_fence" => 85, "cobblestone_wall" => 139, "mossy_cobblestone_wall" => 139,
			"ladder" => 65, "torch" => 50, "redstone_torch" => 76, "wall_torch" => 50,
			"crafting_table" => 58, "furnace" => 61, "chest" => 54, "trapped_chest" => 146,
			"dispenser" => 23, "dropper" => 125, "red_bed" => 26, "cake" => 92,
			"cauldron" => 118, "water_cauldron" => 118, "enchanting_table" => 116,
			"brewing_stand" => 117, "stonecutter" => 245, "crying_obsidian" => 246,
			"dirt_path" => 198, "podzol" => 243, "mycelium" => 110, "lily_pad" => 111,
			"hay_block" => 170, "slime_block" => 165, "terracotta" => 172,
			"cobweb" => 30, "note_block" => 25, "daylight_detector" => 151,
			"daylight_detector_inverted" => 178, "tripwire_hook" => 131,
			"flower_pot" => 140, "skeleton_skull" => 144, "anvil" => 145,
			"sunflower" => 175, "lilac" => 175, "tall_grass" => 175,
			"large_fern" => 175, "rose_bush" => 175, "peony" => 175,
			"obsidian" => 49, "vine" => 106, "nether_portal" => 90,
			"end_portal" => 119, "end_portal_frame" => 120,
			"water" => 9, "lava" => 11, "sand" => 12, "red_sand" => 12,
			"oak_sapling" => 6, "spruce_sapling" => 6, "birch_sapling" => 6, "jungle_sapling" => 6,
		] as $name => $peId){
			if(!isset(self::$reverse[$name])){
				self::$reverse[$name] = [$peId, 0];
			}
		}
		//原木/树叶按树种
		foreach(["oak" => 0, "spruce" => 1, "birch" => 2, "jungle" => 3] as $sp => $meta){
			if(!isset(self::$reverse[$sp . "_log"])){
				self::$reverse[$sp . "_log"] = [17, $meta];
			}
			if(!isset(self::$reverse[$sp . "_leaves"])){
				self::$reverse[$sp . "_leaves"] = [18, $meta];
			}
		}
		self::$reverse["acacia_log"] = [162, 0];
		self::$reverse["dark_oak_log"] = [162, 1];
		self::$reverse["acacia_leaves"] = [161, 0];
		self::$reverse["dark_oak_leaves"] = [161, 1];
	}

	/* peFromState 用到的反向表(静态,随类加载) */
	/** 树种 => [原木peId, 原木meta, 树叶peId, 树叶meta] */
	const LOG_SPECIES = [
		"oak" => [17, 0, 18, 0], "spruce" => [17, 1, 18, 1], "birch" => [17, 2, 18, 2],
		"jungle" => [17, 3, 18, 3], "acacia" => [162, 0, 161, 0], "dark_oak" => [162, 1, 161, 1],
	];
	/** 楼梯名 => peId,或 [peId, 材质位 meta](石材装饰载体,bit3) */
	const STAIRS_FLIP = [
		"oak_stairs" => 53, "cobblestone_stairs" => 67, "brick_stairs" => 108,
		"stone_brick_stairs" => 109, "nether_brick_stairs" => 114, "sandstone_stairs" => 128,
		"spruce_stairs" => 134, "birch_stairs" => 135, "jungle_stairs" => 136,
		"quartz_stairs" => 156, "acacia_stairs" => 163, "dark_oak_stairs" => 164,
		"red_sandstone_stairs" => 180,
		"cobbled_deepslate_stairs" => [67, 8], "polished_deepslate_stairs" => [156, 8],
		"deepslate_brick_stairs" => [109, 8], "deepslate_tile_stairs" => [128, 8],
		"blackstone_stairs" => [114, 8], "polished_blackstone_stairs" => [180, 8],
		"polished_blackstone_brick_stairs" => [53, 8], "mud_brick_stairs" => [108, 8],
	];
	const DOORS_FLIP = [
		"oak_door" => 64, "iron_door" => 71, "spruce_door" => 193, "birch_door" => 194,
		"jungle_door" => 195, "acacia_door" => 196, "dark_oak_door" => 197,
	];
	const GATE_FLIP = [
		"oak_fence_gate" => 107, "spruce_fence_gate" => 183, "birch_fence_gate" => 184,
		"jungle_fence_gate" => 185, "dark_oak_fence_gate" => 186, "acacia_fence_gate" => 187,
	];
	const DOUBLE_PLANTS_FLIP = [
		"sunflower" => 0, "lilac" => 1, "tall_grass" => 2, "large_fern" => 3, "rose_bush" => 4, "peony" => 5,
	];
	const SLAB_FLIP = [
		"smooth_stone_slab" => [44, 0], "sandstone_slab" => [44, 1], "petrified_oak_slab" => [44, 2],
		"cobblestone_slab" => [44, 3], "brick_slab" => [44, 4], "stone_brick_slab" => [44, 5],
		"nether_brick_slab" => [44, 6], "quartz_slab" => [44, 7],
		"red_sandstone_slab" => [182, 0],
		"cobbled_deepslate_slab" => [182, 1], "polished_deepslate_slab" => [182, 2],
		"deepslate_brick_slab" => [182, 3], "deepslate_tile_slab" => [182, 4],
		"blackstone_slab" => [182, 5], "polished_blackstone_slab" => [182, 6],
		"polished_blackstone_brick_slab" => [182, 7], "mud_brick_slab" => [157, 7], "mangrove_slab" => [43, 10],
		"oak_slab" => [158, 0], "spruce_slab" => [158, 1], "birch_slab" => [158, 2],
		"jungle_slab" => [158, 3], "acacia_slab" => [158, 4], "dark_oak_slab" => [158, 5],
	];

	/**
	 * 0.14 方块被挖掘后的原版掉落(Java 物品名 + 数量);null 表示无掉落
	 * @return array|null [string name, int count]
	 */
	public static function dropFor(int $peId, int $peMeta) : ?array{
		$m = $peMeta & 0xf;
		//泥砖/红树双台阶掉 2 个自身单台阶(旧逻辑按双台阶通用规则掉诡异/砖台阶,复制变形)
		if($peId === 157 and $m === 6){
			return ["mud_brick_slab", 2];
		}
		if($peId === 43 and $m === 12){
			return ["mangrove_slab", 2];
		}
		$shape = BlockCarrier::shapeCarrierName($peId, $m);
		if($shape !== null){
			return [$shape, 1];
		}
		$carrier = BlockCarrier::byCarrier($peId, $m);
		if($carrier !== null){
			if($carrier[3] === false){
				return null; //如强化深板岩无掉落
			}
			if($carrier[3] !== null){
				return $carrier[3]; //矿石等指定掉落
			}
			switch($carrier[0]){
				case "amethyst_cluster":
					return ["amethyst_shard", 4];
				case "budding_amethyst":
				case "small_amethyst_bud":
				case "medium_amethyst_bud":
				case "large_amethyst_bud":
					return null; //无精准采集不掉(PE 侧同理)
				case "crimson_nylium":
				case "warped_nylium":
					return ["netherrack", 1];
				case "bamboo_sapling":
					return ["bamboo", 1];
				case "soul_wall_torch":
					return ["soul_torch", 1];
			}
			return [$carrier[0], 1]; //载体方块掉真身物品
		}
		$shape = BlockCarrier::shapeByBlock($peId, $m);
		if($shape !== null){
			return [$shape[0], 1]; //形状载体(楼梯/台阶/墙)掉真身物品
		}
		switch($peId){
			case 8: case 9: case 10: case 11: case 7: case 90: case 119:
			case 20: case 79: case 52: case 51: case 132: case 199: case 439:
				return null; //液体/基岩/传送门/玻璃/冰/刷怪笼/火/绊线不可拾取
			case 1: return ["cobblestone", 1];
			case 2: return ["dirt", 1];
			case 3: return ["dirt", 1];
			case 13: return ["gravel", 1];
			case 14: return ["raw_gold", 1];
			case 15: return ["raw_iron", 1];
			case 16: return ["coal", 1];
			case 18: case 161:
				$r = mt_rand(1, 100);
				if($r <= 5){
					return [($peId === 161 and ($m & 1) === 1 ? "dark_oak" : "oak") . "_sapling", 1];
				}
				if($r <= 6){
					return ["apple", 1];
				}
				return null;
			case 21: return ["lapis_lazuli", mt_rand(4, 8)];
			case 31: return $m === 0 ? ["wheat_seeds", 1] : null;
			case 30: return ["string", 1];
			case 47: return ["book", 3];
			case 56: return ["diamond", 1];
			case 59: return $m >= 7 ? ["wheat", 1] : ["wheat_seeds", 1];
			case 60: return ["dirt", 1];
			case 73: case 74: return ["redstone", mt_rand(4, 5)];
			case 78: return ["snowball", 1];
			case 82: return ["clay_ball", 4];
			case 86: case 91: return ["pumpkin", 1];
			case 103: return ["melon_slice", mt_rand(3, 7)];
			case 104: case 105: return ["wheat_seeds", 1];
			case 110: case 198: case 243: return ["dirt", 1];
			case 111: return ["lily_pad", 1];
			case 116: return ["enchanting_table", 1];
			case 117: return ["brewing_stand", 1];
			case 118: return ["cauldron", 1];
			case 127: return ["cocoa_beans", ($m >> 2) + 1];
			case 129: return ["emerald", 1];
			case 130: return ["ender_chest", 1];
			case 139: return $m === 1 ? ["mossy_cobblestone_wall", 1] : ["cobblestone_wall", 1];
			case 140: return ["flower_pot", 1];
			case 144: return ["skeleton_skull", 1];
			case 145: return ["anvil", 1];
			case 151: case 178: return ["daylight_detector", 1];
			case 153: return ["quartz", 1];
			case 175: //双株:上半掉花
				list(, $drop) = self::DOUBLE_PLANTS[$m & 7] ?? ["", "wheat_seeds"];
				return [$drop, 1];
			case 170: return ["hay_block", 1];
			case 245: return ["stonecutter", 1];
			case 246: return ["obsidian", 1];
			case 26: return ["red_bed", 1];
			case 43: case 157: //双台阶掉 2 个
				$one = self::dropFor($peId === 43 ? 44 : 158, $m);
				if($one === null){
					return null;
				}
				return [$one[0], 2];
		}
		//其余按 javaName 给物品(空气/液体已在上面拦掉)
		$name = self::javaName($peId, $peMeta);
		if($name === "air" or $name === "water" or $name === "lava"){
			return null;
		}
		if($name === "fire"){
			return null;
		}
		//楼梯等朝向方块掉自身
		if(self::$itemIds[$name] ?? false){
			return [$name, 1];
		}
		//物品表里没有的方块名(如 redstone_wire)不掉
		return null;
	}

	/**
	 * Java 方块名 → 物品 id;无对应物品返回 null
	 */
	public static function blockItemId(string $javaName) : ?int{
		self::init();
		return self::$itemIds[$javaName] ?? null;
	}

	/**
	 * 物品 id → Java 名(放置方块时反查)
	 */
	public static function itemIdToName(int $itemId) : ?string{
		self::init();
		return self::$itemNames[$itemId] ?? null;
	}

	/**
	 * Java 方块名 → 默认 state id(供物品/更新方块等使用)
	 */
	public static function defaultState(string $javaName) : ?int{
		self::init();
		return self::$defaultStates[$javaName] ?? null;
	}

	/**
	 * PE 方块 id → [emitLight, opaque(是否阻挡天空光)];未知方块 [0, true]
	 * @return int[] [int, int(0/1)]
	 */
	public static function peLightProps(int $peId) : array{
		self::init();
		if(isset(self::$peLightCache[$peId])){
			return self::$peLightCache[$peId];
		}
		$emit = 0;
		$opaque = true;
		//PE 发光方块直查(与 javaName 解耦,避免未映射 id 兜底 stone 的误差)
		static $emitTable = [
			10 => 15, 11 => 15, //岩浆
			50 => 14, //火把
			89 => 15, //萤石
			91 => 15, //杰克灯
			124 => 15, //亮着的红石灯
			62 => 13, //燃烧的熔炉
			90 => 11, //下界传送门
			119 => 15, //末地传送门
			117 => 1, //酿造台
			74 => 3, //发光的红石矿
			245 => 0,
		];
		if(isset($emitTable[$peId])){
			$emit = $emitTable[$peId];
		}
		$name = self::SIMPLE[$peId] ?? null;
		if($name === null and isset(self::META[$peId])){
			$metaTable = self::META[$peId];
			$name = reset($metaTable);
		}
		if($name !== null and isset(self::$blockLightProps[$name])){
			list(, $filter, $transparent) = self::$blockLightProps[$name];
			$opaque = !$transparent or $filter >= 15;
			if($emit === 0){
				$emit = self::$blockLightProps[$name][0];
			}
		}
		//水/植物/悬空类不挡光(否则水下全黑、火把/花草投全黑光柱)
		if($peId === 0 or self::nonSolid($peId)){
			$opaque = false;
		}
		return self::$peLightCache[$peId] = [$emit, $opaque ? 1 : 0];
	}

	/* ================================================================
	 * PE 0.14 物品 id → Java 1.19.2 物品名(物品实体/装备同步用)
	 * ================================================================ */

	/** 纯物品(PE 256+),方块物品走 javaName */
	const PE_ITEMS = [
		256 => "iron_shovel", 257 => "iron_pickaxe", 258 => "iron_axe", 259 => "flint_and_steel",
		260 => "apple", 261 => "bow", 262 => "arrow", 263 => "coal", 264 => "diamond",
		265 => "iron_ingot", 266 => "gold_ingot", 267 => "iron_sword", 268 => "wooden_sword",
		269 => "wooden_shovel", 270 => "wooden_pickaxe", 271 => "wooden_axe", 272 => "stone_sword",
		273 => "stone_shovel", 274 => "stone_pickaxe", 275 => "stone_axe", 276 => "diamond_sword",
		277 => "diamond_shovel", 278 => "diamond_pickaxe", 279 => "diamond_axe", 280 => "stick",
		281 => "bowl", 282 => "mushroom_stew", 283 => "golden_sword", 284 => "golden_shovel",
		285 => "golden_pickaxe", 286 => "golden_axe", 287 => "string", 288 => "feather",
		289 => "gunpowder", 290 => "wooden_hoe", 291 => "stone_hoe", 292 => "iron_hoe",
		293 => "diamond_hoe", 294 => "golden_hoe", 295 => "wheat_seeds", 296 => "wheat",
		297 => "bread", 298 => "leather_helmet", 299 => "leather_chestplate", 300 => "leather_leggings",
		301 => "leather_boots", 302 => "chainmail_helmet", 303 => "chainmail_chestplate",
		304 => "chainmail_leggings", 305 => "chainmail_boots", 306 => "iron_helmet",
		307 => "iron_chestplate", 308 => "iron_leggings", 309 => "iron_boots",
		310 => "diamond_helmet", 311 => "diamond_chestplate", 312 => "diamond_leggings",
		313 => "diamond_boots", 314 => "golden_helmet", 315 => "golden_chestplate",
		316 => "golden_leggings", 317 => "golden_boots", 318 => "flint", 319 => "porkchop",
		320 => "cooked_porkchop", 321 => "painting", 322 => "golden_apple", 323 => "oak_sign",
		324 => "oak_door", 325 => "bucket", 326 => "water_bucket", 327 => "lava_bucket",
		328 => "minecart", 329 => "saddle", 330 => "iron_door", 331 => "redstone",
		332 => "snowball", 333 => "oak_boat", 334 => "leather", 335 => "milk_bucket",
		336 => "brick", 337 => "clay_ball", 338 => "sugar_cane", 339 => "paper", 340 => "book",
		341 => "slime_ball", 342 => "chest_minecart", 343 => "furnace_minecart", 344 => "egg",
		345 => "compass", 346 => "fishing_rod", 347 => "clock", 348 => "glowstone_dust",
		349 => "cod", 350 => "cooked_cod", 352 => "bone", 353 => "sugar", 354 => "cake",
		355 => "red_bed", 356 => "repeater", 357 => "cookie", 358 => "filled_map",
		359 => "shears", 360 => "melon_slice", 361 => "pumpkin_seeds", 362 => "melon_seeds",
		363 => "beef", 364 => "cooked_beef", 365 => "chicken", 366 => "cooked_chicken",
		367 => "rotten_flesh", 368 => "ender_pearl", 369 => "blaze_rod", 370 => "ghast_tear",
		371 => "gold_nugget", 372 => "nether_wart", 374 => "glass_bottle", 375 => "spider_eye",
		376 => "fermented_spider_eye", 377 => "blaze_powder", 378 => "magma_cream",
		373 => "potion", 379 => "brewing_stand", 380 => "cauldron",
		382 => "glistering_melon_slice", 384 => "experience_bottle",
		388 => "emerald", 389 => "item_frame", 390 => "flower_pot",
		391 => "carrot", 392 => "potato", 393 => "baked_potato",
		394 => "poisonous_potato", 395 => "map", 396 => "golden_carrot", 398 => "carrot_on_a_stick",
		397 => "skeleton_skull", 399 => "nether_star", 400 => "pumpkin_pie",
		403 => "enchanted_book", 404 => "comparator", 405 => "nether_brick",
		29 => "sticky_piston", 33 => "piston", 154 => "hopper", 218 => "observer",
		406 => "quartz", 409 => "prismarine_shard", 410 => "prismarine_crystals",
		411 => "rabbit", 412 => "cooked_rabbit", 413 => "rabbit_stew", 414 => "rabbit_foot",
		415 => "rabbit_hide", 416 => "armor_stand", 417 => "iron_horse_armor",
		427 => "spruce_door", 428 => "birch_door", 429 => "jungle_door",
		430 => "acacia_door", 431 => "dark_oak_door", 438 => "splash_potion",
		444 => "spruce_boat", 445 => "birch_boat", 446 => "jungle_boat",
		447 => "acacia_boat", 448 => "dark_oak_boat",
		457 => "beetroot", 458 => "beetroot_seeds", 459 => "beetroot_soup",
		//回移植物品 canonical 内部 id(Item::PE_SUBSTITUTES):Java 端真身,
		//javaNameToPeItem 反查自动得到 canonical id 写回容器
		1001 => "netherite_ingot", 1002 => "netherite_scrap", 1041 => "ender_eye", 1042 => "ender_pearl",
		1003 => "netherite_sword", 1004 => "netherite_shovel",
		1005 => "netherite_pickaxe", 1006 => "netherite_axe", 1007 => "netherite_hoe",
		1008 => "netherite_helmet", 1009 => "netherite_chestplate",
		1010 => "netherite_leggings", 1011 => "netherite_boots",
		1038 => "shield", 1039 => "crossbow", 1040 => "trident",
		1034 => "shulker_box", 1035 => "elytra", 1036 => "firework_rocket", 1037 => "shulker_shell",
		1043 => "nether_star", 1044 => "phantom_membrane",
		1012 => "copper_ingot", 1013 => "raw_copper", 1014 => "raw_iron",
		1015 => "raw_gold", 1016 => "iron_nugget", 1017 => "sweet_berries",
		1018 => "glow_berries", 1019 => "dried_kelp", 1020 => "mutton",
		1021 => "cooked_mutton", 1022 => "honey_bottle", 1023 => "chorus_fruit",
		1024 => "lingering_potion", 1025 => "tipped_arrow", 1026 => "spectral_arrow",
		1027 => "name_tag", 1028 => "lead", 1029 => "spyglass", 1030 => "goat_horn",
		1031 => "lodestone_compass", 1032 => "honeycomb", 1033 => "amethyst_shard",
	];

	/** 染料 351:meta → 1.19.2 拆分后的物品名(rose_red→red_dye,cactus_green→green_dye) */
	const PE_DYES = [
		0 => "ink_sac", 1 => "red_dye", 2 => "green_dye", 3 => "cocoa_beans",
		4 => "lapis_lazuli", 5 => "purple_dye", 6 => "cyan_dye", 7 => "light_gray_dye",
		8 => "gray_dye", 9 => "pink_dye", 10 => "lime_dye", 11 => "yellow_dye",
		12 => "light_blue_dye", 13 => "magenta_dye", 14 => "orange_dye", 15 => "bone_meal",
	];

	/** 头颅物品 397:meta → Java 名(0骷髅,1凋灵骷髅,2僵尸,3玩家,4苦力怕,5末影龙) */
	const PE_SKULLS = [
		0 => "skeleton_skull", 1 => "wither_skeleton_skull", 2 => "zombie_head",
		3 => "player_head", 4 => "creeper_head", 5 => "dragon_head",
	];

	/**
	 * PE (itemId, meta) → Java 物品名;未知返回 null
	 */
	public static function peItemName(int $peItemId, int $peMeta = 0) : ?string{
		self::init();
		if($peItemId < 256){
			if($peItemId === 0){
				return null;
			}
			//方块 id 以物品形态持有时,物品名与方块名不一致的逐项归一
			switch($peItemId){
				case 8: case 9: case 10: case 11: //液体无物品形态
				case 51: //fire
				case 90: //nether_portal
				case 119: //end_portal
					return null;
				case 55: //redstone_wire → 红石粉
					return "redstone";
				case 68: //oak_wall_sign → 告示牌物品
					return "oak_sign";
				case 104: //pumpkin_stem
					return "pumpkin_seeds";
				case 105: //melon_stem
					return "melon_seeds";
				case 127: //cocoa 方块 → 可可豆
					return "cocoa_beans";
				case 132: //tripwire → 线
					return "string";
				case 141: //carrots 作物 → 胡萝卜
					return "carrot";
				case 142: //potatoes 作物 → 土豆
					return "potato";
				case 175: //双株植物 → 其掉落/物品形态
					$plant = self::DOUBLE_PLANTS[$peMeta & 7] ?? null;
					return $plant !== null ? $plant[1] : null;
				case 199: //展示框方块 → 展示框物品
					return "item_frame";
				case 244: //beetroots 作物 → 甜菜根
					return "beetroot";
				case 43: //双石台阶 → 单台阶物品形态
					return self::javaName(44, $peMeta & 7);
				case 157: //双木台阶
					return self::javaName(158, $peMeta & 7);
				case 181: //双红砂岩台阶/石材装饰双台阶 → 单台阶物品形态
					return self::javaName(182, $peMeta & 7);
			}
			$name = self::javaName($peItemId, $peMeta);
			if($name === "air"){
				return null;
			}
			if($name === "stone" and $peItemId !== 1){
				return null; //未知方块 id 被 translate 兜底成石头,不能偷换成石头物品
			}
			//墙挂形态归一到物品名(wall_torch→torch 等)
			if($name === "wall_torch"){
				return "torch";
			}
			if($name === "redstone_wall_torch"){
				return "redstone_torch";
			}
			if($name === "soul_wall_torch"){
				return "soul_torch";
			}
			if($name === "bamboo_sapling"){
				return "bamboo";
			}
			if(!isset(self::$itemIds[$name])){
				return null; //无对应物品的方块名(如 redstone_wire)不可用
			}
			return $name;
		}
		if($peItemId === 1034){ //潜影盒 meta=颜色
			return \pocketmine\item\ShulkerBox::javaName($peMeta);
		}
		if($peItemId === 351){
			return self::PE_DYES[$peMeta & 0xf] ?? null;
		}
		//meta 变体:同一 id 不同 meta 是不同 Java 物品
		switch($peItemId){
			case 263: //coal:meta1=木炭
				return $peMeta === 1 ? "charcoal" : "coal";
			case 322: //golden_apple:meta1=附魔金苹果,meta2=不死图腾载体(TotemOfUndying.php)
				return $peMeta === 1 ? "enchanted_golden_apple" : ($peMeta === 2 ? "totem_of_undying" : "golden_apple");
			case 349: //raw fish:0鳕鱼,1鲑鱼,2热带鱼,3河豚(Fish.php)
				return [0 => "cod", 1 => "salmon", 2 => "tropical_fish", 3 => "pufferfish"][$peMeta] ?? "cod";
			case 350: //cooked fish:meta1=熟鲑鱼
				return $peMeta === 1 ? "cooked_salmon" : "cooked_cod";
			case 383: //spawn egg:meta=实体 NETWORK_ID(SpawnEgg.php),Java 按生物拆物品
				$entity = JavaEntityMap::nameForNetworkId($peMeta);
				if($entity === null){
					return null;
				}
				$egg = $entity . "_spawn_egg";
				return isset(self::$itemIds[$egg]) ? $egg : null; //铁傀儡/雪傀儡等无刷怪蛋
			case 397: //skull
				return self::PE_SKULLS[$peMeta] ?? "skeleton_skull";
		}
		if($peItemId === 1031){ //磁石指南针:Java 无独立物品,是 compass+Lodestone NBT
			return "compass";
		}
		$name = self::PE_ITEMS[$peItemId] ?? null;
		if($name === null or !isset(self::$itemIds[$name])){
			return null; //items.json 没有的名字(改名/移除)不可用
		}
		return $name;
	}

	/**
	 * Java 物品名 → 物品 id(别名 blockItemId)
	 */
	public static function javaItemId(string $javaName) : ?int{
		return self::blockItemId($javaName);
	}

	/** PE 0.14 附魔 id(与 Java 同编号) → Java 附魔 id 字符串 */
	const ENCH_PE_TO_JAVA = [
		0 => "minecraft:protection", 1 => "minecraft:fire_protection", 2 => "minecraft:feather_falling",
		3 => "minecraft:blast_protection", 4 => "minecraft:projectile_protection", 5 => "minecraft:thorns",
		6 => "minecraft:respiration", 7 => "minecraft:depth_strider", 8 => "minecraft:aqua_affinity",
		9 => "minecraft:sharpness", 10 => "minecraft:smite", 11 => "minecraft:bane_of_arthropods",
		12 => "minecraft:knockback", 13 => "minecraft:fire_aspect", 14 => "minecraft:looting",
		15 => "minecraft:efficiency", 16 => "minecraft:silk_touch", 17 => "minecraft:unbreaking",
		18 => "minecraft:fortune", 19 => "minecraft:power", 20 => "minecraft:punch",
		21 => "minecraft:flame", 22 => "minecraft:infinity", 23 => "minecraft:luck_of_the_sea",
		24 => "minecraft:lure", 26 => "minecraft:mending", 27 => "minecraft:binding_curse", 28 => "minecraft:vanishing_curse",
	];

	/**
	 * Java 附魔 id → PE 附魔 id;未知返回 null
	 */
	public static function javaEnchToPe(string $javaEnchId) : ?int{
		static $flip = null;
		if($flip === null){
			$flip = array_flip(self::ENCH_PE_TO_JAVA);
		}
		return $flip[$javaEnchId] ?? null;
	}

	/**
	 * Java 纯物品名 → PE (itemId, meta)(写回 PE 容器用);非纯物品(方块)返回 null
	 * @return int[]|null
	 */
	public static function javaNameToPeItem(string $javaName) : ?array{
		self::init();
		//方块载体物品:写回 (载体 id, meta),与放置/掉落同形态
		$carrier = BlockCarrier::carrierFor($javaName);
		if($carrier !== null){
			return $carrier;
		}
		$shapeCarrier = BlockCarrier::shapeCarrierFor($javaName);
		if($shapeCarrier !== null){
			return $shapeCarrier;
		}
		if($javaName === "amethyst_shard"){
			//碎片无独立 PE 物品,借紫水晶簇载体形态持有(放置即簇,已知降级)
			return BlockCarrier::carrierFor("amethyst_cluster");
		}
		//染料拆分物品 → 351+meta(含不带 _dye 后缀的四种:墨囊/可可豆/青金石/骨粉)
		static $dyeMeta = [
			"ink_sac" => [351, 0], "black_dye" => [351, 0],
			"red_dye" => [351, 1], "green_dye" => [351, 2],
			"cocoa_beans" => [351, 3], "brown_dye" => [351, 3],
			"lapis_lazuli" => [351, 4], "blue_dye" => [351, 4],
			"purple_dye" => [351, 5], "cyan_dye" => [351, 6], "light_gray_dye" => [351, 7],
			"gray_dye" => [351, 8], "pink_dye" => [351, 9], "lime_dye" => [351, 10],
			"yellow_dye" => [351, 11], "light_blue_dye" => [351, 12], "magenta_dye" => [351, 13],
			"orange_dye" => [351, 14], "bone_meal" => [351, 15], "white_dye" => [351, 15],
		];
		if(isset($dyeMeta[$javaName])){
			return $dyeMeta[$javaName];
		}
		//meta 变体反查(与 peItemName 对称)
		static $metaVariants = [
			"charcoal" => [263, 1],
			"enchanted_golden_apple" => [322, 1], "totem_of_undying" => [322, 2],
			"salmon" => [349, 1], "tropical_fish" => [349, 2], "pufferfish" => [349, 3],
			"cooked_salmon" => [350, 1],
			"wither_skeleton_skull" => [397, 1], "zombie_head" => [397, 2],
			"player_head" => [397, 3], "creeper_head" => [397, 4], "dragon_head" => [397, 5],
		];
		if(isset($metaVariants[$javaName])){
			return $metaVariants[$javaName];
		}
		//彩色潜影盒 → canonical 1034+颜色 meta
		$shulkerMeta = \pocketmine\item\ShulkerBox::metaFromJavaName($javaName);
		if($shulkerMeta !== null){
			return [1034, $shulkerMeta];
		}
		//刷怪蛋:Java 按生物拆名 → 383+实体 NETWORK_ID
		if(substr($javaName, -10) === "_spawn_egg"){
			$entity = substr($javaName, 0, -10);
			$networkId = JavaEntityMap::networkIdForName($entity);
			if($networkId !== null){
				return [383, $networkId];
			}
			return null;
		}
		//非橡木告示牌 PE 无分木种物品,统一 323(oak_sign 走 PE_ITEMS 反查亦为 323)
		if(substr($javaName, -5) === "_sign" or substr($javaName, -10) === "_wall_sign"){
			return [323, 0];
		}
		//PE_ITEMS 表反查:含门(324/330/427-431 分木种)、床 355、蛋糕 354、小麦 296、
		//炼药锅 380、花盆 390、酿造台 379、展示框 389 等与方块同名的物品形态,
		//调用方写回容器时应优先用本表,不要先走 peFromState 拿到方块形态 id
		static $flip = null;
		if($flip === null){
			$flip = array_flip(self::PE_ITEMS);
		}
		if(isset($flip[$javaName])){
			return [$flip[$javaName], 0];
		}
		return null;
	}
}
