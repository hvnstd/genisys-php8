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
 *
 * 预留(未分配,供后续装饰族使用,分配前先真机探活):
 *  - 石头(1) meta 7-15、泥土(3) meta 3-15、沙子(12) meta 3-15
 *  - 石砖(98) meta 4-15、砂岩(24) meta 3-15、砖块(45) meta 2-15
 *  - 圆石/沙砾/木板(5)已满
 *  - 未用 id(95/160/168/169/188-192/29/33/154/149/150 等)探活成功后另行登记
 *
 * 2026-12-12 木材/植物装饰族(feat/decor-wood)追加分配,见 build() 内注释。
 * 朝向类载体(楼梯/栅栏门)走形状载体 SHAPE_CARRIERS:借本体 id 的空闲
 * bit3 作物种位,低 3 位仍是朝向/上下半/开关,Java 侧按低位还原状态。
 * 门/活板门/按钮/压力板/告示牌 meta 位已满(facing+open+half/hinge 等),
 * 无空闲位可借,新木种暂走 JavaBlockMap 后缀回退(橡木替身),待未用 id
 * 探活成功后用整 id 载体补齐。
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

	/** @var array|null javaName => [peId, peMeta, displayName] */
	private static $byName = null;
	/** @var array|null "peId:peMeta" => [javaName, displayName] */
	private static $byCarrier = null;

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

		//--- 木材/植物装饰族(2026-12-12 追加,只追加不改) ---
		//木板(5) meta 6-15:新木种木板/菌柄皮/去皮原木(axis 丢失,Java 默认 y)
		self::add("crimson_planks", 5, 6, "Crimson Planks");
		self::add("warped_planks", 5, 7, "Warped Planks");
		self::add("mangrove_planks", 5, 8, "Mangrove Planks");
		self::add("crimson_hyphae", 5, 9, "Crimson Hyphae");
		self::add("warped_hyphae", 5, 10, "Warped Hyphae");
		self::add("mangrove_wood", 5, 11, "Mangrove Wood");
		self::add("stripped_crimson_stem", 5, 12, "Stripped Crimson Stem");
		self::add("stripped_warped_stem", 5, 13, "Stripped Warped Stem");
		self::add("stripped_mangrove_log", 5, 14, "Stripped Mangrove Log");
		self::add("stripped_mangrove_wood", 5, 15, "Stripped Mangrove Wood");
		//原木(17) meta 12-15:轴位=3 未用段,借作菌柄/红树原木(axis 丢失)
		self::add("crimson_stem", 17, 12, "Crimson Stem");
		self::add("warped_stem", 17, 13, "Warped Stem");
		self::add("mangrove_log", 17, 14, "Mangrove Log");
		//树叶2(161) 种类位 2/3 空闲(persistent 位 0x4 由 byCarrier 归一化)
		self::add("azalea_leaves", 161, 2, "Azalea Leaves");
		self::add("flowering_azalea_leaves", 161, 3, "Flowering Azalea Leaves");
		//树苗(6) 种类位 6/7 空闲(阶段位 0x8 由 byCarrier 归一化)
		self::add("mangrove_propagule", 6, 6, "Mangrove Propagule");
		self::add("azalea", 6, 7, "Azalea");
		//枯灌木(32) meta 1/2:竹子(生长逻辑在 DeadBush::onUpdate)
		self::add("bamboo", 32, 1, "Bamboo");
		self::add("bamboo_sapling", 32, 2, "Bamboo Sapling");
		//高草(31) meta 3-7:下界植物/垂藤(31 的 meta&3 命名已在 TallGrass 处理)
		self::add("crimson_roots", 31, 3, "Crimson Roots");
		self::add("warped_roots", 31, 4, "Warped Roots");
		self::add("nether_sprouts", 31, 5, "Nether Sprouts");
		self::add("weeping_vines", 31, 6, "Weeping Vines");
		self::add("twisting_vines", 31, 7, "Twisting Vines");
		//下界岩(87) meta 1-6:菌岩/疣块/岩浆块/红地狱砖
		self::add("crimson_nylium", 87, 1, "Crimson Nylium");
		self::add("warped_nylium", 87, 2, "Warped Nylium");
		self::add("nether_wart_block", 87, 3, "Nether Wart Block");
		self::add("warped_wart_block", 87, 4, "Warped Wart Block");
		self::add("magma_block", 87, 5, "Magma Block");
		self::add("red_nether_bricks", 87, 6, "Red Nether Bricks");
		//灵魂沙(88) meta 1:灵魂土
		self::add("soul_soil", 88, 1, "Soul Soil");
		//菌丝(110) meta 1-4:红树根/杜鹃丛/红树叶
		self::add("mangrove_roots", 110, 1, "Mangrove Roots");
		self::add("muddy_mangrove_roots", 110, 2, "Muddy Mangrove Roots");
		self::add("mangrove_leaves", 110, 3, "Mangrove Leaves");
		self::add("flowering_azalea", 110, 4, "Flowering Azalea");
		//萤石(89) meta 1-7:菌光体/紫水晶族(簇生长在 Glowstone::onUpdate)
		self::add("shroomlight", 89, 1, "Shroomlight");
		self::add("amethyst_block", 89, 2, "Block of Amethyst");
		self::add("budding_amethyst", 89, 3, "Budding Amethyst");
		self::add("small_amethyst_bud", 89, 4, "Small Amethyst Bud");
		self::add("medium_amethyst_bud", 89, 5, "Medium Amethyst Bud");
		self::add("large_amethyst_bud", 89, 6, "Large Amethyst Bud");
		self::add("amethyst_cluster", 89, 7, "Amethyst Cluster");
		//石英块(155) meta 5:骨块(axis 丢失)
		self::add("bone_block", 155, 5, "Bone Block");
		//火把(50) meta 6-12:灵魂火把/灵魂墙火把(7-10 朝向)/灯笼
		self::add("soul_torch", 50, 6, "Soul Torch");
		self::add("soul_wall_torch", 50, 7, "Soul Torch");
		self::add("lantern", 50, 11, "Lantern");
		self::add("soul_lantern", 50, 12, "Soul Lantern");
		//熔炉(61) meta 6/7:营火/灵魂营火(烹饪在 Furnace::onActivate/onUpdate)
		self::add("campfire", 61, 6, "Campfire");
		self::add("soul_campfire", 61, 7, "Soul Campfire");
		//栅栏(85) 种类位 6-8 空闲(连接由 JavaBlockMap 邻居计算)
		self::add("crimson_fence", 85, 6, "Crimson Fence");
		self::add("warped_fence", 85, 7, "Warped Fence");
		self::add("mangrove_fence", 85, 8, "Mangrove Fence");
		//木台阶(158) 种类位 6/7 空闲(上下半位 0x8 由 byCarrier 归一化)
		self::add("crimson_slab", 158, 6, "Crimson Slab");
		self::add("warped_slab", 158, 7, "Warped Slab");
		//红砂岩台阶(182) meta 1:红树台阶(上下半位 0x8 由 byCarrier 归一化)
		self::add("mangrove_slab", 182, 1, "Mangrove Slab");
		//梯子(65) meta 6:脚手架(攀爬行为借 Ladder)
		self::add("scaffolding", 65, 6, "Scaffolding");
	}

	private static function add(string $javaName, int $peId, int $peMeta, string $displayName){
		self::$byName[$javaName] = [$peId, $peMeta, $displayName];
		self::$byCarrier[$peId . ":" . $peMeta] = [$javaName, $displayName];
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
		return $e === null ? null : [$e[0], $e[1]];
	}

	/**
	 * 形状载体:朝向类方块借本体 id 的空闲 bit3 作物种位。
	 * javaName => [peId, displayName];实际 meta = 8 | (朝向/半/开关低 3 位)。
	 * 楼梯低位=facing(2)+half(1),栅栏门低位=facing(2)+open(1)。
	 */
	const SHAPE_CARRIERS = [
		"crimson_stairs" => [53, "Crimson Stairs"],
		"warped_stairs" => [134, "Warped Stairs"],
		"mangrove_stairs" => [135, "Mangrove Stairs"],
		"red_nether_brick_stairs" => [114, "Red Nether Brick Stairs"],
		"crimson_fence_gate" => [107, "Crimson Fence Gate"],
		"warped_fence_gate" => [183, "Warped Fence Gate"],
		"mangrove_fence_gate" => [184, "Mangrove Fence Gate"],
	];

	/** 形状载体名 → [peId, 基础 meta(8)];非形状载体返回 null */
	public static function shapeCarrierFor(string $javaName) : ?array{
		$e = self::SHAPE_CARRIERS[$javaName] ?? null;
		return $e === null ? null : [$e[0], 8];
	}

	/** (peId, peMeta) 是形状载体时返回 javaName,否则 null */
	public static function shapeCarrierName(int $peId, ?int $peMeta) : ?string{
		if((($peMeta ?? 0) & 8) === 0){
			return null;
		}
		foreach(self::SHAPE_CARRIERS as $name => $e){
			if($e[0] === $peId){
				return $name;
			}
		}
		return null;
	}

	/** (peId, peMeta) → [javaName, displayName];非载体返回 null */
	public static function byCarrier(int $peId, ?int $peMeta) : ?array{
		self::build();
		$m = ($peMeta ?? 0) & 0xf;
		//状态位归一化:载体身份不含持续/阶段/上下半位
		if($peId === 161 and ($m === 6 or $m === 7)){
			$m &= 3; //杜鹃叶 persistent 位
		}elseif($peId === 6 and ($m === 14 or $m === 15)){
			$m &= 7; //繁殖体/杜鹃阶段位
		}elseif($peId === 158 and ($m === 14 or $m === 15)){
			$m &= 7; //木台阶上下半位
		}elseif($peId === 182 and $m === 9){
			$m = 1; //红树台阶上半
		}elseif($peId === 50 and $m >= 8 and $m <= 10){
			$m = 7; //灵魂墙火把朝向段
		}
		return self::$byCarrier[$peId . ":" . $m] ?? null;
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
