<?php

namespace pocketmine\block;

use pocketmine\math\Vector3;

/**
 * 方块载体注册表(Block Carrier Registry)
 *
 * 背景:世界存储是 PE 0.14 的 (id 字节 + meta 半字节),1.19.2 的新方块
 * 没有原生 id。载体 = 借现有方块 id 的空闲 meta 存放新方块:
 *  - PE 端:看到载体方块的贴图,名字由本表给出(见各载体方块类 getName)
 *  - Java 端:JavaBlockMap 查本表,(id,meta) → 真身 blockstate
 *  - 掉落/物品/合成:物品形态就是 (载体 id, meta),名字随方块类走
 *
 * 分配规则(改分配 = 破坏已有存档,只能追加不能改):
 *  - meta 0 永远留给载体方块本体
 *  - 只借 meta 被原版忽略的整方块(圆石/砖块/沙砾)与已确认空闲的 meta 段
 *  - PE 客户端对借用 meta 的渲染未经真机验证,清单见 docs/block-carrier-probe.md
 *
 * 已分配:
 *  - 混凝土 16 色:圆石(4) meta 1-15 = 白..红(色序 0-14),砖块(45) meta 1 = 黑
 *  - 混凝土粉末 16 色:沙砾(13) meta 1-15 = 白..红,沙子(12) meta 2 = 黑
 *    (粉末载体选 Fallable 方块,重力行为现成;沙子 meta 1 是红沙,故用 2)
 *  - 石材装饰整族(2026-12-12 第二批,分配表见 build() 内注释):
 *    深板岩系占石头(1) meta 7-15;黑石/凝灰岩/方解石/玄武岩/滴水石占石砖(98) meta 4-15;
 *    泥砖占砖块(45) meta 2;泥巴/泥坯/苔藓块占泥土(3) meta 3-5;苔藓地毯占雪层(78) meta 8;
 *    深层矿石占各自矿石 id meta 1(铜矿/深层铜矿占铁矿石(15) meta 2/3,PE 无铜矿石贴图)
 *  - 形状载体(shape 条目,meta 带朝向/上下位,不能用精确 meta 查):
 *    楼梯借现有楼梯 id 的未用 bit3(meta+8)区分材质,朝向/上下仍走低 3 位;
 *    台阶借红砂岩台阶(182)空闲 type 1-7 与木台阶(158)空闲 type 6,type=meta&7、上下=bit3;
 *    墙借石墙(139)空闲 meta 2-9
 *
 * 预留(未分配,供后续装饰族使用,分配前先真机探活):
 *  - 泥土(3) meta 6-15、木板(5) meta 6-15、沙子(12) meta 3-15
 *  - 砂岩(24) meta 3-15、砖块(45) meta 3-15、石墙(139) meta 10-15
 *  - 石头(1)/石砖(98)/圆石/沙砾已满
 *  - 未用 id(95/160/168/169/188-192/29/33/154/149/150 等)探活成功后另行登记
 */
class BlockCarrier{

	/** 16 色色序(与羊毛/陶瓦 meta 序一致) */
	const COLORS = [
		"white", "orange", "magenta", "light_blue",
		"yellow", "lime", "pink", "gray",
		"light_gray", "cyan", "purple", "blue",
		"brown", "green", "red", "black",
	];

	const COLOR_NAMES = [
		"White", "Orange", "Magenta", "Light Blue",
		"Yellow", "Lime", "Pink", "Gray",
		"Light Gray", "Cyan", "Purple", "Blue",
		"Brown", "Green", "Red", "Black",
	];

	/** @var array|null javaName => [peId, peMeta, displayName, hardness|null, drop|null|false]
	 *  drop: null=掉自身真身物品;false=无掉落;[javaName,count]=指定掉落(矿石) */
	private static $byName = null;
	/** @var array|null "peId:peMeta" => [javaName, displayName, hardness|null, drop|null|false] */
	private static $byCarrier = null;
	/** @var array|null javaName => [peId, itemMeta, matchMeta, matchMask, displayName, hardness]
	 *  形状载体:放置后 meta=(朝向/上下位)|材质位,按 (meta&matchMask)===matchMeta 识别;
	 *  itemMeta 为物品形态 meta(楼梯 8=材质位,台阶 type,墙 meta) */
	private static $shapes = null;

	private static function build(){
		if(self::$byName !== null){
			return;
		}
		self::$byName = [];
		self::$byCarrier = [];
		foreach(self::COLORS as $i => $color){
			//混凝土:圆石 meta 1-15(色 0-14)+ 砖块 meta 1(黑)
			if($i < 15){
				self::add($color . "_concrete", 4 /*COBBLESTONE*/, $i + 1, self::COLOR_NAMES[$i] . " Concrete");
			}else{
				self::add($color . "_concrete", 45 /*BRICKS_BLOCK*/, 1, self::COLOR_NAMES[$i] . " Concrete");
			}
			//混凝土粉末:沙砾 meta 1-15(色 0-14)+ 沙子 meta 2(黑)
			if($i < 15){
				self::add($color . "_concrete_powder", 13 /*GRAVEL*/, $i + 1, self::COLOR_NAMES[$i] . " Concrete Powder");
			}else{
				self::add($color . "_concrete_powder", 12 /*SAND*/, 2, self::COLOR_NAMES[$i] . " Concrete Powder");
			}
		}
		self::buildStoneDecor();
	}

	/**
	 * 石材装饰整族(第二批):深板岩/黑石/凝灰岩/方解石/玄武岩/泥巴/苔藓/滴水石
	 * + 深层矿石变体 + 楼梯/台阶/墙形状载体。硬度取 1.19.2 原版值。
	 * 分配只追加不改;宿主方块类的 getName/getHardness/getDrops 分支见各 block/*.php。
	 */
	private static function buildStoneDecor(){
		//深板岩系:石头(1) meta 7-15(PE 看石头贴图)
		self::add("deepslate", 1, 7, "Deepslate", 3.0, ["cobbled_deepslate", 1]);
		self::add("cobbled_deepslate", 1, 8, "Cobbled Deepslate", 3.5);
		self::add("polished_deepslate", 1, 9, "Polished Deepslate", 3.5);
		self::add("deepslate_bricks", 1, 10, "Deepslate Bricks", 3.5);
		self::add("deepslate_tiles", 1, 11, "Deepslate Tiles", 3.5);
		self::add("cracked_deepslate_bricks", 1, 12, "Cracked Deepslate Bricks", 3.5);
		self::add("cracked_deepslate_tiles", 1, 13, "Cracked Deepslate Tiles", 3.5);
		self::add("chiseled_deepslate", 1, 14, "Chiseled Deepslate", 3.5);
		self::add("reinforced_deepslate", 1, 15, "Reinforced Deepslate", 55.0, false);
		//黑石系+凝灰岩/方解石/玄武岩/滴水石:石砖(98) meta 4-15(PE 看石砖贴图)
		self::add("blackstone", 98, 4, "Blackstone", 1.5);
		self::add("polished_blackstone", 98, 5, "Polished Blackstone", 2.0);
		self::add("polished_blackstone_bricks", 98, 6, "Polished Blackstone Bricks", 1.5);
		self::add("cracked_polished_blackstone_bricks", 98, 7, "Cracked Polished Blackstone Bricks", 1.5);
		self::add("chiseled_polished_blackstone", 98, 8, "Chiseled Polished Blackstone", 1.5);
		self::add("gilded_blackstone", 98, 9, "Gilded Blackstone", 1.5);
		self::add("tuff", 98, 10, "Tuff", 1.5);
		self::add("calcite", 98, 11, "Calcite", 0.75);
		self::add("basalt", 98, 12, "Basalt", 1.25);
		self::add("polished_basalt", 98, 13, "Polished Basalt", 1.25);
		self::add("smooth_basalt", 98, 14, "Smooth Basalt", 1.25);
		self::add("dripstone_block", 98, 15, "Dripstone Block", 1.5);
		//泥砖:砖块(45) meta 2;泥巴系+苔藓块:泥土(3) meta 3-5;苔藓地毯:雪层(78) meta 8
		self::add("mud_bricks", 45, 2, "Mud Bricks", 1.5);
		self::add("mud", 3, 3, "Mud", 0.5);
		self::add("packed_mud", 3, 4, "Packed Mud", 1.0);
		self::add("moss_block", 3, 5, "Moss Block", 0.1);
		self::add("moss_carpet", 78, 8, "Moss Carpet", 0.1);
		//深层矿石:占各自矿石 id meta 1(PE 看原矿石贴图,掉落与原矿石一致);
		//铜矿/深层铜矿 PE 无对应矿石,借铁矿石(15) meta 2/3
		self::add("deepslate_coal_ore", 16, 1, "Deepslate Coal Ore", 4.5, ["coal", 1]);
		self::add("deepslate_iron_ore", 15, 1, "Deepslate Iron Ore", 4.5, ["raw_iron", 1]);
		self::add("copper_ore", 15, 2, "Copper Ore", 3.0, ["raw_copper", 3]);
		self::add("deepslate_copper_ore", 15, 3, "Deepslate Copper Ore", 4.5, ["raw_copper", 3]);
		self::add("deepslate_gold_ore", 14, 1, "Deepslate Gold Ore", 4.5, ["raw_gold", 1]);
		self::add("deepslate_redstone_ore", 73, 1, "Deepslate Redstone Ore", 4.5, ["redstone", 5]);
		self::add("deepslate_lapis_ore", 21, 1, "Deepslate Lapis Lazuli Ore", 4.5, ["lapis_lazuli", 6]);
		self::add("deepslate_emerald_ore", 129, 1, "Deepslate Emerald Ore", 4.5, ["emerald", 1]);
		self::add("deepslate_diamond_ore", 56, 1, "Deepslate Diamond Ore", 4.5, ["diamond", 1]);

		//形状载体:楼梯借现有楼梯 id 的 bit3(meta+8)区分材质
		self::$shapes = [];
		self::addShape("cobbled_deepslate_stairs", 67, 8, 8, 8, "Cobbled Deepslate Stairs", 3.5);
		self::addShape("polished_deepslate_stairs", 156, 8, 8, 8, "Polished Deepslate Stairs", 3.5);
		self::addShape("deepslate_brick_stairs", 109, 8, 8, 8, "Deepslate Brick Stairs", 3.5);
		self::addShape("deepslate_tile_stairs", 128, 8, 8, 8, "Deepslate Tile Stairs", 3.5);
		self::addShape("blackstone_stairs", 114, 8, 8, 8, "Blackstone Stairs", 1.5);
		self::addShape("polished_blackstone_stairs", 180, 8, 8, 8, "Polished Blackstone Stairs", 2.0);
		self::addShape("polished_blackstone_brick_stairs", 53, 8, 8, 8, "Polished Blackstone Brick Stairs", 1.5);
		self::addShape("mud_brick_stairs", 108, 8, 8, 8, "Mud Brick Stairs", 1.5);
		//台阶:红砂岩台阶(182)空闲 type 1-7 + 木台阶(158)空闲 type 6
		self::addShape("cobbled_deepslate_slab", 182, 1, 1, 7, "Cobbled Deepslate Slab", 3.5);
		self::addShape("polished_deepslate_slab", 182, 2, 2, 7, "Polished Deepslate Slab", 3.5);
		self::addShape("deepslate_brick_slab", 182, 3, 3, 7, "Deepslate Brick Slab", 3.5);
		self::addShape("deepslate_tile_slab", 182, 4, 4, 7, "Deepslate Tile Slab", 3.5);
		self::addShape("blackstone_slab", 182, 5, 5, 7, "Blackstone Slab", 1.5);
		self::addShape("polished_blackstone_slab", 182, 6, 6, 7, "Polished Blackstone Slab", 2.0);
		self::addShape("polished_blackstone_brick_slab", 182, 7, 7, 7, "Polished Blackstone Brick Slab", 1.5);
		self::addShape("mud_brick_slab", 158, 6, 6, 7, "Mud Brick Slab", 1.5);
		//墙:石墙(139)空闲 meta 2-9
		self::addShape("cobbled_deepslate_wall", 139, 2, 2, 15, "Cobbled Deepslate Wall", 3.5);
		self::addShape("polished_deepslate_wall", 139, 3, 3, 15, "Polished Deepslate Wall", 3.5);
		self::addShape("deepslate_brick_wall", 139, 4, 4, 15, "Deepslate Brick Wall", 3.5);
		self::addShape("deepslate_tile_wall", 139, 5, 5, 15, "Deepslate Tile Wall", 3.5);
		self::addShape("blackstone_wall", 139, 6, 6, 15, "Blackstone Wall", 1.5);
		self::addShape("polished_blackstone_wall", 139, 7, 7, 15, "Polished Blackstone Wall", 2.0);
		self::addShape("polished_blackstone_brick_wall", 139, 8, 8, 15, "Polished Blackstone Brick Wall", 1.5);
		self::addShape("mud_brick_wall", 139, 9, 9, 15, "Mud Brick Wall", 1.5);
	}

	private static function add(string $javaName, int $peId, int $peMeta, string $displayName, ?float $hardness = null, $drop = null){
		self::$byName[$javaName] = [$peId, $peMeta, $displayName, $hardness, $drop];
		self::$byCarrier[$peId . ":" . $peMeta] = [$javaName, $displayName, $hardness, $drop];
	}

	private static function addShape(string $javaName, int $peId, int $itemMeta, int $matchMeta, int $matchMask, string $displayName, float $hardness){
		self::$shapes[$javaName] = [$peId, $itemMeta, $matchMeta, $matchMask, $displayName, $hardness];
	}

	/** 全部载体条目:javaName => [peId, peMeta, displayName] */
	public static function entries() : array{
		self::build();
		return self::$byName;
	}

	/** Java 方块名 → [peId, peMeta];非载体方块返回 null */
	public static function carrierFor(string $javaName) : ?array{
		self::build();
		$e = self::$byName[$javaName] ?? null;
		if($e !== null){
			return [$e[0], $e[1]];
		}
		$sh = self::$shapes[$javaName] ?? null;
		return $sh === null ? null : [$sh[0], $sh[1]]; //形状载体物品形态 meta
	}

	/** 全部条目(含形状载体,物品形态):javaName => [peId, peMeta, displayName] */
	public static function allEntries() : array{
		self::build();
		$out = self::$byName;
		foreach(self::$shapes as $name => $sh){
			$out[$name] = [$sh[0], $sh[1], $sh[4]];
		}
		return $out;
	}

	/** 形状载体识别:(peId, 放置后 meta) → [javaName, displayName, hardness];非形状载体返回 null */
	public static function shapeByBlock(int $peId, ?int $peMeta) : ?array{
		self::build();
		$m = ($peMeta ?? 0) & 0xf;
		foreach(self::$shapes as $name => $sh){
			if($sh[0] === $peId and ($m & $sh[3]) === $sh[2]){
				return [$name, $sh[4], $sh[5]];
			}
		}
		return null;
	}

	/** 载体硬度(整方块精确条目或形状条目);未登记返回 null,宿主类用自身硬度 */
	public static function hardness(int $peId, ?int $peMeta) : ?float{
		$e = self::byCarrier($peId, $peMeta);
		if($e !== null and $e[2] !== null){
			return $e[2];
		}
		$sh = self::shapeByBlock($peId, $peMeta);
		return $sh === null ? null : $sh[2];
	}

	/** (peId, peMeta) → [javaName, displayName];非载体返回 null */
	public static function byCarrier(int $peId, ?int $peMeta) : ?array{
		self::build();
		return self::$byCarrier[$peId . ":" . ($peMeta & 0xf)] ?? null;
	}

	public static function isCarrier(int $peId, ?int $peMeta) : bool{
		return self::byCarrier($peId, $peMeta) !== null;
	}

	/** 载体显示名(PE 端方块/物品名);非载体返回 null */
	public static function displayName(int $peId, ?int $peMeta) : ?string{
		$e = self::byCarrier($peId, $peMeta);
		return $e === null ? null : $e[1];
	}

	/**
	 * 混凝土粉末遇水硬化的目标载体。
	 * (peId, peMeta) 是粉末载体时返回对应混凝土的 [peId, peMeta],否则 null。
	 */
	public static function hardenedTarget(int $peId, ?int $peMeta) : ?array{
		$e = self::byCarrier($peId, $peMeta);
		if($e === null or substr($e[0], -16) !== "_concrete_powder"){
			return null;
		}
		return self::carrierFor(substr($e[0], 0, -7)); //去 "_powder"
	}

	/**
	 * 混凝土粉末遇水硬化:任一相邻格是水(8/9)则原地换成同色混凝土载体。
	 * 由粉末载体方块(Gravel/Sand)的 onUpdate 调用;返回是否已硬化。
	 */
	public static function tryHarden(Block $block) : bool{
		$target = self::hardenedTarget($block->getId(), $block->getDamage());
		if($target === null or $block->getLevel() === null){
			return false;
		}
		foreach([Vector3::SIDE_DOWN, Vector3::SIDE_UP, Vector3::SIDE_NORTH, Vector3::SIDE_SOUTH, Vector3::SIDE_WEST, Vector3::SIDE_EAST] as $side){
			$n = $block->getSide($side);
			if($n->getId() === Block::WATER or $n->getId() === Block::STILL_WATER){
				$block->getLevel()->setBlock($block, Block::get($target[0], $target[1]), true, true);
				return true;
			}
		}
		return false;
	}
}
