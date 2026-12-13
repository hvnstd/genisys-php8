<?php

/*
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 *
 */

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
 *  - 标靶:砖块(45) meta 2 = target(行为在 block/Bricks.php,强度静态表)
 *
 *  - 功能方块:砖块(45) meta 3-11 = 织布机/制图台/制箭台/讲台/唱片机/信标/潮涌核心/脚手架/细雪
 *    (交互与周期逻辑在 FunctionalBlocks;切石机为 PE 原生 245)
 *
 * 预留(未分配,供后续装饰族使用,分配前先真机探活):
 *  - 泥土(3) meta 6-15、木板(5) meta 6-15、沙子(12) meta 3-15
 *  - 砂岩(24) meta 3-15、砖块(45) meta 3-15、石墙(139) meta 10-15
 *  - 石头(1)/石砖(98)/圆石/沙砾已满
 *  - 石头(1) meta 7-15、泥土(3) meta 3-15、沙子(12) meta 3-15
 *  - 石砖(98) meta 4-15、砂岩(24) meta 3-15、砖块(45) meta 2-15
 *  - 圆石/沙砾/木板(5)已满
 *  - 杂项批:铜系石头(1)7-15+泥土(3)3-15,功能方块木板(5)6-15+砂岩(24)3-10
 * 预留(未分配):沙子(12)3-15、石砖(98)4-15、砂岩(24)11-15、砖块(45)2-15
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
		//入口先把三张表全部初始化再填充:填充期间若有任何路径回调
		//shapeByBlock/carrierFor 等,守卫已成立、读到的是部分表而非重入 build
		self::$byName = [];
		self::$byCarrier = [];
		self::$shapes = [];
		self::add("target", 45 /*BRICKS_BLOCK*/, 2, "Target");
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
		self::add("mangrove_slab", 43, 10, "Mangrove Slab"); //集成裁决:182:1 已被圆石深板岩台阶占,改双石台阶空闲 meta10(PE 看整块,待探活)
		//梯子(65) meta 6:脚手架(攀爬行为借 Ladder)
		self::add("scaffolding", 65, 6, "Scaffolding");

		//杂项批(2026-12-12;集成裁决重分配:原石头7-15/泥土3-15/木板6-15 与
		//深板岩系/泥巴系/新木种撞段,铜系改下界岩87:7-15+灵魂沙88:2-9,
		//粗矿块/木桶改末地石121:2-5,功能方块改萤石89:8-14,砂岩段保留)
		$misc = [
			//铜:氧化 4 阶(未涂蜡可随机氧化,涂蜡锁定;斧刮蜡/降阶,蜜脾涂蜡)
			["copper_block", 87, 7, "Block of Copper"],
			["exposed_copper", 87, 8, "Exposed Copper"],
			["weathered_copper", 87, 9, "Weathered Copper"],
			["oxidized_copper", 87, 10, "Oxidized Copper"],
			["cut_copper", 87, 11, "Cut Copper"],
			["exposed_cut_copper", 87, 12, "Exposed Cut Copper"],
			["weathered_cut_copper", 87, 13, "Weathered Cut Copper"],
			["oxidized_cut_copper", 87, 14, "Oxidized Cut Copper"],
			["waxed_copper_block", 87, 15, "Waxed Block of Copper"],
			["waxed_exposed_copper", 88, 2, "Waxed Exposed Copper"],
			["waxed_weathered_copper", 88, 3, "Waxed Weathered Copper"],
			["waxed_oxidized_copper", 88, 4, "Waxed Oxidized Copper"],
			["waxed_cut_copper", 88, 5, "Waxed Cut Copper"],
			["waxed_exposed_cut_copper", 88, 6, "Waxed Exposed Cut Copper"],
			["waxed_weathered_cut_copper", 88, 7, "Waxed Weathered Cut Copper"],
			["waxed_oxidized_cut_copper", 88, 8, "Waxed Oxidized Cut Copper"],
			//铜矿/深层铜矿登记在石材装饰族(铁矿石15:2/3),此处不重复
			["raw_copper_block", 121, 2, "Block of Raw Copper"],
			["raw_iron_block", 121, 3, "Block of Raw Iron"],
			["raw_gold_block", 121, 4, "Block of Raw Gold"],
			["barrel", 121, 5, "Barrel"],
			//功能方块(织布机/讲台/唱片机/制图/制箭登记在砖块45:3-7,此处不重复)
			["composter", 89, 8, "Composter"],
			["smoker", 89, 9, "Smoker"],
			["blast_furnace", 89, 10, "Blast Furnace"],
			["grindstone", 89, 11, "Grindstone"],
			["bell", 89, 12, "Bell"],
			["lodestone", 89, 13, "Lodestone"],
			["respawn_anchor", 89, 14, "Respawn Anchor"],
			["stonecutter", 24, 5, "Stonecutter"],
			["beehive", 24, 6, "Beehive"],
			["bee_nest", 24, 7, "Bee Nest"],
			["honeycomb_block", 24, 8, "Honeycomb Block"],
			["honey_block", 24, 9, "Honey Block"],
			//标靶登记在砖块45:2(红石包,弹射物逻辑在 Bricks),此处不重复
		];
		foreach($misc as $e){
			self::add($e[0], $e[1], $e[2], $e[3]);
		}
		//功能方块载体:砖块 meta 3-11
		self::add("loom", 45, 3, "Loom");
		self::add("cartography_table", 45, 4, "Cartography Table");
		self::add("fletching_table", 45, 5, "Fletching Table");
		self::add("lectern", 45, 6, "Lectern");
		self::add("jukebox", 45, 7, "Jukebox");
		self::add("beacon", 45, 8, "Beacon");
		self::add("conduit", 45, 9, "Conduit");
		//脚手架登记在梯子65:6(木材族,可攀爬),砖块45:10 空出
		self::add("powder_snow", 45, 11, "Powder Snow");
		//龙蛋:末地石 meta 1 载体(PE 无龙蛋方块 id;避开黑曜石 49:1 已被远古残骸占用)
		self::add("dragon_egg", 121 /*END_STONE*/, 1, "Dragon Egg");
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
		self::add("mud_bricks", 45, 12, "Mud Bricks", 1.5); //集成裁决:45:2 让给标靶(红石逻辑在 Bricks)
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
		//($shapes 已在 build() 入口初始化,这里不再重置,防重入时清掉已填条目)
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
		self::addShape("mud_brick_slab", 157, 7, 7, 7, "Mud Brick Slab", 1.5); //集成裁决:158:6 已被绯红台阶占,改双木台阶空闲 type7(157:6=双泥砖整块)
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
		if($sh !== null){
			return [$sh[0], $sh[1]]; //形状载体物品形态 meta
		}
		return self::shapeCarrierFor($javaName);
	}

	/** 全部条目(含形状载体,物品形态):javaName => [peId, peMeta, displayName] */
	public static function allEntries() : array{
		self::build();
		$out = self::$byName;
		foreach(self::$shapes as $name => $sh){
			$out[$name] = [$sh[0], $sh[1], $sh[4]];
		}
		foreach(self::SHAPE_CARRIERS as $name => $e){
			$out[$name] = [$e[0], 8, $e[1]];
		}
		return $out;
	}

	/** 石材族形状载体($shapes)直查,不回调任何公开 API */
	private static function stoneShapeName(int $peId, int $m) : ?string{
		foreach(self::$shapes as $name => $sh){
			if($sh[0] === $peId and ($m & $sh[3]) === $sh[2]){
				return $name;
			}
		}
		return null;
	}

	/** 木材族形状载体(SHAPE_CARRIERS)直查:bit3 置位且 id 命中才算 */
	private static function woodShapeName(int $peId, int $m) : ?string{
		if(($m & 8) === 0){
			return null;
		}
		foreach(self::SHAPE_CARRIERS as $name => $e){
			if($e[0] === $peId){
				return $name;
			}
		}
		return null;
	}

	/** 形状载体识别:(peId, 放置后 meta) → [javaName, displayName, hardness];非形状载体返回 null */
	public static function shapeByBlock(int $peId, ?int $peMeta) : ?array{
		self::build();
		$m = ($peMeta ?? 0) & 0xf;
		//注意:这里绝不能调 shapeCarrierName()、shapeCarrierName 也不能调本方法——
		//集成时两套 API 互通写成了互递归,meta bit3 置位且非形状载体的方块
		//(启动期 getName/hardness 扫到任意 meta>=8 的普通方块)会无限递归爆内存。
		//两边都只走上面的直查 helper。
		$stone = self::stoneShapeName($peId, $m);
		if($stone !== null){
			$sh = self::$shapes[$stone];
			return [$stone, $sh[4], $sh[5]];
		}
		//木材族形状载体(SHAPE_CARRIERS)同表识别,两套 API 互通(集成裁决)
		$wood = self::woodShapeName($peId, $m);
		if($wood !== null){
			return [$wood, self::SHAPE_CARRIERS[$wood][1], 2.0];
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

	/**
	 * 形状载体:朝向类方块借本体 id 的空闲 bit3 作物种位。
	 * javaName => [peId, displayName];实际 meta = 8 | (朝向/半/开关低 3 位)。
	 * 楼梯低位=facing(2)+half(1),栅栏门低位=facing(2)+open(1)。
	 */
	const SHAPE_CARRIERS = [
		"crimson_stairs" => [136, "Crimson Stairs"], //集成裁决:53 bit3 已被抛光黑石砖楼梯占,改丛林楼梯 bit3
		"warped_stairs" => [134, "Warped Stairs"],
		"mangrove_stairs" => [135, "Mangrove Stairs"],
		"red_nether_brick_stairs" => [163, "Red Nether Brick Stairs"], //集成裁决:114 bit3 已被黑石楼梯占,改金合欢楼梯 bit3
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
		$m = ($peMeta ?? 0) & 0xf;
		if(($m & 8) === 0){
			return null;
		}
		self::build();
		$wood = self::woodShapeName($peId, $m);
		if($wood !== null){
			return $wood;
		}
		//石材族形状载体同表识别;直查 helper,不回调 shapeByBlock(防互递归,见上)
		return self::stoneShapeName($peId, $m);
	}

	/** (peId, peMeta) → [javaName, displayName];非载体返回 null */
	public static function byCarrier(int $peId, ?int $peMeta) : ?array{
		self::build();
		$m = ($peMeta ?? 0) & 0xf;
		//状态位归一化:载体身份不含持续/阶段/上下半位
		if($peId === 161 and ($m & 3) >= 2){
			$m &= 3; //杜鹃叶:种类位 2/3,持续位 0x4/衰减位 0x8 任意组合都归一(6/7/10/11/14/15)
		}elseif($peId === 43 and $m === 11){
			$m = 10; //红树台阶上半编码 11 归一到载体 10(下半),双台阶 12 不归一
		}elseif($peId === 6 and ($m === 14 or $m === 15)){
			$m &= 7; //繁殖体/杜鹃阶段位
		}elseif($peId === 158 and ($m === 14 or $m === 15)){
			$m &= 7; //木台阶上下半位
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
		if($e !== null){
			return $e[1];
		}
		$sh = self::shapeByBlock($peId, $peMeta);
		return $sh === null ? null : $sh[1];
	}


	/** 铜氧化阶梯:未涂蜡名 => 下一阶名(null=已满阶) */
	const COPPER_NEXT = [
		"copper_block" => "exposed_copper",
		"exposed_copper" => "weathered_copper",
		"weathered_copper" => "oxidized_copper",
		"cut_copper" => "exposed_cut_copper",
		"exposed_cut_copper" => "weathered_cut_copper",
		"weathered_cut_copper" => "oxidized_cut_copper",
	];
	const COPPER_PREV = [
		"exposed_copper" => "copper_block",
		"weathered_copper" => "exposed_copper",
		"oxidized_copper" => "weathered_copper",
		"exposed_cut_copper" => "cut_copper",
		"weathered_cut_copper" => "exposed_cut_copper",
		"oxidized_cut_copper" => "weathered_cut_copper",
	];

	/** 载体方块掉落:铜矿掉粗铜 2-5,其余掉自身;非载体返回 null 走本体逻辑 */
	public static function carrierDrops(Block $block) : ?array{
		$e = self::byCarrier($block->getId(), $block->getDamage());
		if($e === null){
			return null;
		}
		if($e[0] === "copper_ore" or $e[0] === "deepslate_copper_ore"){
			return [[\pocketmine\item\Item::RAW_COPPER, 0, mt_rand(2, 5)]]; //与石材族 drop 规格一致(2-5)
		}
		if($e[0] === "deepslate_iron_ore"){
			return [[\pocketmine\item\Item::RAW_IRON, 0, 1]];
		}
		if($e[0] === "deepslate_gold_ore"){
			return [[\pocketmine\item\Item::RAW_GOLD, 0, 1]];
		}
		if(($e[3] ?? null) === false){
			return []; //如强化深板岩
		}
		if(isset($e[3]) and is_array($e[3])){
			$dropCarrier = self::carrierFor($e[3][0]);
			if($dropCarrier !== null){
				return [[$dropCarrier[0], $dropCarrier[1], $e[3][1]]];
			}
			//掉落为 canonical 物品(粗铁/粗金/粗铜等)时由宿主类/Java dropFor 处理
		}
		return [[$block->getId(), $block->getDamage(), 1]];
	}

	/** 铜随机氧化(简化:无邻居加速判定,随机刻 1/200 升一阶;涂蜡不氧化) */
	public static function tryOxidize(Block $block) : bool{
		$e = self::byCarrier($block->getId(), $block->getDamage());
		if($e === null or !isset(self::COPPER_NEXT[$e[0]]) or mt_rand(1, 200) !== 1){
			return false;
		}
		$target = self::carrierFor(self::COPPER_NEXT[$e[0]]);
		if($target === null or $block->getLevel() === null){
			return false;
		}
		$block->getLevel()->setBlock($block, Block::get($target[0], $target[1]), true, true);
		return true;
	}

	/** 堆肥桶层数/重生锚充能/蜂箱蜂蜜等级:内存态(重启丢失,简化实现) */
	private static $miscState = [];

	/** 状态键:类型名 + level id + 坐标(旧键只有 level 名+坐标,同坐标换方块类型会串状态) */
	private static function stateKey(string $name, Block $block) : string{
		$level = $block->getLevel();
		return $name . "@" . ($level !== null ? $level->getId() : -1) . ":" . (int) $block->x . "," . (int) $block->y . "," . (int) $block->z;
	}

	/** 给玩家物品,背包放不下的剩余掉落在脚下(不蒸发) */
	private static function giveItem(\pocketmine\Player $player, \pocketmine\item\Item $item){
		$left = $player->getInventory()->addItem($item);
		foreach($left as $l){
			if($l->getCount() > 0 and $player->getLevel() !== null){
				$player->getLevel()->dropItem($player, $l);
			}
		}
	}

	/** 蜂箱/蜂巢蜂蜜等级 0-5 */
	public static function honeyLevel(Block $block) : int{
		$e = self::byCarrier($block->getId(), $block->getDamage());
		if($e === null or ($e[0] !== "beehive" and $e[0] !== "bee_nest")){
			return 0;
		}
		return max(0, min(5, self::$miscState[self::stateKey($e[0], $block)] ?? 0));
	}

	/** 蜂箱随机刻:蜂蜜等级 +1 上限 5(由 Sandstone::onUpdate 调用) */
	public static function tickHoney(Block $block){
		$e = self::byCarrier($block->getId(), $block->getDamage());
		if($e === null or ($e[0] !== "beehive" and $e[0] !== "bee_nest")){
			return;
		}
		$key = self::stateKey($e[0], $block);
		$lvl = self::$miscState[$key] ?? 0;
		if($lvl < 5 and mt_rand(1, 4) === 1){
			self::$miscState[$key] = $lvl + 1;
		}
	}

	/** 载体方块被破坏:清理内存状态(堆肥/充能/蜂蜜),防同坐标新方块继承 */
	public static function onBreakCarrier(Block $block){
		$e = self::byCarrier($block->getId(), $block->getDamage());
		if($e !== null){
			unset(self::$miscState[self::stateKey($e[0], $block)]);
		}
	}

	/**
	 * 载体功能方块右键交互。返回 true=已处理(阻止放置),false=未处理。
	 * 由 Stone/Dirt/Planks/Sandstone 的 onActivate 委托。
	 */
	public static function onActivateCarrier(Block $block, \pocketmine\item\Item $item, ?\pocketmine\Player $player = null) : bool{
		$e = self::byCarrier($block->getId(), $block->getDamage());
		if($e === null or $player === null){
			return false;
		}
		$name = $e[0];
		$level = $block->getLevel();
		$key = self::stateKey($name, $block);
		$creative = $player->isCreative();

		//铜:蜜脾涂蜡 / 斧刮蜡或降一阶氧化
		if($item->getId() === \pocketmine\item\Item::HONEYCOMB and strpos($name, "copper") !== false and strpos($name, "waxed_") !== 0){
			$target = self::carrierFor("waxed_" . $name);
			if($target !== null){
				$level->setBlock($block, Block::get($target[0], $target[1]), true, true);
				if(!$creative){
					$item->setCount($item->getCount() - 1);
					$player->getInventory()->setItemInHand($item->getCount() > 0 ? $item : \pocketmine\item\Item::get(0));
				}
				return true;
			}
		}
		if($item->isAxe() and strpos($name, "copper") !== false){
			$next = null;
			if(strpos($name, "waxed_") === 0){
				$next = substr($name, 6);
			}elseif(isset(self::COPPER_PREV[$name])){
				$next = self::COPPER_PREV[$name];
			}
			if($next !== null){
				$target = self::carrierFor($next);
				if($target !== null){
					$level->setBlock($block, Block::get($target[0], $target[1]), true, true);
					return true;
				}
			}
		}

		switch($name){
			case "barrel":
				//复用箱子 tile 做 27 格存储(PE/Java 容器管线现成)
				$t = $level->getTile($block);
				if(!($t instanceof \pocketmine\tile\Chest)){
					$nbt = new \pocketmine\nbt\tag\CompoundTag("", [
						new \pocketmine\nbt\tag\ListTag("Items", []),
						new \pocketmine\nbt\tag\StringTag("id", \pocketmine\tile\Tile::CHEST),
						new \pocketmine\nbt\tag\IntTag("x", $block->x),
						new \pocketmine\nbt\tag\IntTag("y", $block->y),
						new \pocketmine\nbt\tag\IntTag("z", $block->z),
					]);
					$nbt->Items->setTagType(\pocketmine\nbt\NBT::TAG_Compound);
					$t = \pocketmine\tile\Tile::createTile("Chest", $level->getChunk($block->x >> 4, $block->z >> 4), $nbt);
				}
				if($t instanceof \pocketmine\tile\Chest){
					$player->addWindow($t->getInventory());
				}
				return true;
			case "composter":
				$plants = [\pocketmine\item\Item::WHEAT_SEEDS, \pocketmine\item\Item::WHEAT, \pocketmine\item\Item::SWEET_BERRIES, \pocketmine\item\Item::GLOW_BERRIES, \pocketmine\item\Item::DRIED_KELP, \pocketmine\item\Item::APPLE, \pocketmine\item\Item::CARROT, \pocketmine\item\Item::POTATO, \pocketmine\item\Item::MELON, \pocketmine\item\Item::SUGARCANE, \pocketmine\item\Item::LEAVES, \pocketmine\item\Item::SAPLING];
				if(!in_array($item->getId(), $plants, true)){
					$player->sendMessage("堆肥桶:放入植物类物品堆肥");
					return true;
				}
				if(!$creative){
					$item->setCount($item->getCount() - 1);
					$player->getInventory()->setItemInHand($item->getCount() > 0 ? $item : \pocketmine\item\Item::get(0));
				}
				$lvl = (self::$miscState[$key] ?? 0) + (mt_rand(1, 100) <= 65 ? 1 : 0);
				if($lvl >= 7){
					self::$miscState[$key] = 0;
					self::giveItem($player, \pocketmine\item\Item::get(\pocketmine\item\Item::DYE, 15, 1)); //骨粉,放不下掉落
					$player->sendMessage("堆肥完成:骨粉 x1");
				}else{
					self::$miscState[$key] = $lvl;
					$player->sendMessage("堆肥层数: $lvl/7");
				}
				return true;
			case "smoker":
			case "blast_furnace":
				//简化即时熔炼:手持原料 + 背包煤炭 x1 -> 成品(烟熏炉只食物,高炉只矿石/金属)
				$smelt = [
					\pocketmine\item\Item::RAW_PORKCHOP => \pocketmine\item\Item::COOKED_PORKCHOP,
					\pocketmine\item\Item::RAW_BEEF => \pocketmine\item\Item::STEAK,
					\pocketmine\item\Item::RAW_CHICKEN => \pocketmine\item\Item::COOKED_CHICKEN,
					\pocketmine\item\Item::MUTTON => \pocketmine\item\Item::COOKED_MUTTON,
					\pocketmine\item\Item::POTATO => \pocketmine\item\Item::BAKED_POTATO,
				];
				$blast = [
					\pocketmine\item\Item::RAW_COPPER => \pocketmine\item\Item::COPPER_INGOT,
					\pocketmine\item\Item::RAW_IRON => \pocketmine\item\Item::IRON_INGOT,
					\pocketmine\item\Item::RAW_GOLD => \pocketmine\item\Item::GOLD_INGOT,
					\pocketmine\item\Item::IRON_ORE => \pocketmine\item\Item::IRON_INGOT,
					\pocketmine\item\Item::GOLD_ORE => \pocketmine\item\Item::GOLD_INGOT,
				];
				$table = $name === "smoker" ? $smelt : $blast;
				if(!isset($table[$item->getId()])){
					$player->sendMessage($name === "smoker" ? "烟熏炉:手持生食物右键(耗煤炭)" : "高炉:手持粗矿/矿石右键(耗煤炭)");
					return true;
				}
				if(!$creative and !$player->getInventory()->contains(\pocketmine\item\Item::get(\pocketmine\item\Item::COAL, 0, 1))){
					$player->sendMessage("需要煤炭 x1");
					return true;
				}
				if(!$creative){
					$player->getInventory()->removeItem(\pocketmine\item\Item::get(\pocketmine\item\Item::COAL, 0, 1));
					$item->setCount($item->getCount() - 1);
					$player->getInventory()->setItemInHand($item->getCount() > 0 ? $item : \pocketmine\item\Item::get(0));
				}
				self::giveItem($player, \pocketmine\item\Item::get($table[$item->getId()], 0, 1));
				return true;
			case "grindstone":
				//砂轮:限单件工具/盔甲去附魔,保留诅咒(绑定/消失),按去除附魔等级返经验
				if($item->getCount() !== 1 or (!$item->isTool() and !$item->isArmor())){
					$player->sendMessage("砂轮:手持单件工具/盔甲右键去附魔(诅咒保留)");
					return true;
				}
				$removedLevels = 0;
				if($item->hasCompoundTag()){
					$tag = $item->getNamedTag();
					if(isset($tag->ench)){
						$keep = [];
						foreach($tag->ench as $entry){
							$enchId = (int) $entry["id"];
							if($enchId === 27 or $enchId === 28){ //绑定诅咒/消失诅咒砂轮去不掉
								$keep[] = $entry;
							}else{
								$removedLevels += max(1, (int) $entry["lvl"]);
							}
						}
						if($keep === []){
							unset($tag->ench);
						}else{
							$list = new \pocketmine\nbt\tag\ListTag("ench", []);
							$list->setTagType(\pocketmine\nbt\NBT::TAG_Compound);
							foreach($keep as $i => $entry){
								$list->{$i} = $entry;
							}
							$tag->ench = $list;
						}
						$item->setNamedTag($tag);
					}
				}
				if($removedLevels === 0 and $item->getDamage() === 0){
					$player->sendMessage("砂轮:这件装备没有可去除的附魔");
					return true;
				}
				$item->setDamage(0);
				$player->getInventory()->setItemInHand($item);
				if($removedLevels > 0 and !$creative){
					$xp = $removedLevels * 5;
					$player->addExperience($xp);
					$player->sendMessage("砂轮:已去附魔并修复,返还经验 +" . $xp);
				}else{
					$player->sendMessage("砂轮:已修复");
				}
				return true;
			case "bell":
				$level->addSound(new \pocketmine\level\sound\NoteblockSound($block, 0, 12));
				return true;
			case "lodestone":
				if($item->getId() === \pocketmine\item\Item::COMPASS){
					$compass = \pocketmine\item\Item::get(\pocketmine\item\Item::LODESTONE_COMPASS, 0, 1);
					$tag = new \pocketmine\nbt\tag\CompoundTag("", []);
					$tag->LodestonePos = new \pocketmine\nbt\tag\CompoundTag("LodestonePos", [
						new \pocketmine\nbt\tag\IntTag("X", $block->x),
						new \pocketmine\nbt\tag\IntTag("Y", $block->y),
						new \pocketmine\nbt\tag\IntTag("Z", $block->z),
					]);
					$compass->setNamedTag($tag);
					if(!$creative){
						$item->setCount($item->getCount() - 1);
						$player->getInventory()->setItemInHand($item->getCount() > 0 ? $item : \pocketmine\item\Item::get(0));
					}
					self::giveItem($player, $compass);
					$player->sendMessage("磁石指南针已绑定 ({$block->x}, {$block->y}, {$block->z})");
				}else{
					$player->sendMessage("磁石:手持指南针右键绑定");
				}
				return true;
			case "respawn_anchor":
				$charges = self::$miscState[$key] ?? 0;
				if($item->getId() === \pocketmine\item\Item::GLOWSTONE_BLOCK or $item->getId() === \pocketmine\item\Item::GLOWSTONE_DUST){
					if($charges >= 4){
						$player->sendMessage("重生锚已充满 (4/4)");
						return true;
					}
					if(!$creative){
						$item->setCount($item->getCount() - 1);
						$player->getInventory()->setItemInHand($item->getCount() > 0 ? $item : \pocketmine\item\Item::get(0));
					}
					self::$miscState[$key] = $charges + 1;
					$player->sendMessage("重生锚充能: " . ($charges + 1) . "/4");
					return true;
				}
				if($charges > 0){
					self::$miscState[$key] = $charges - 1;
					$player->setSpawn(new Vector3($block->x + 0.5, $block->y + 1, $block->z + 0.5));
					$player->sendMessage("重生点已设置(剩余充能 " . ($charges - 1) . ")");
				}else{
					$player->sendMessage("重生锚:先用萤石充能,再右键设置重生点");
				}
				return true;
			case "beehive":
			case "bee_nest":
				//蜂蜜等级 0-5,满级(5)才能收割,收割后清零;剪刀扣 1 耐久
				$honey = max(0, min(5, self::$miscState[$key] ?? 0));
				if($item->getId() === \pocketmine\item\Item::GLASS_BOTTLE or $item->getId() === \pocketmine\item\Item::SHEARS){
					if($honey < 5){
						$player->sendMessage("蜂箱:蜂蜜等级 " . $honey . "/5,满级才能收割");
						return true;
					}
					self::$miscState[$key] = 0;
					if($item->getId() === \pocketmine\item\Item::GLASS_BOTTLE){
						if(!$creative){
							$item->setCount($item->getCount() - 1);
							$player->getInventory()->setItemInHand($item->getCount() > 0 ? $item : \pocketmine\item\Item::get(0));
						}
						self::giveItem($player, \pocketmine\item\Item::get(\pocketmine\item\Item::HONEY_BOTTLE, 0, 1));
					}else{
						if(!$creative){
							$item->setDamage($item->getDamage() + 1); //剪刀扣耐久
							if($item->getMaxDurability() !== false and $item->getDamage() >= $item->getMaxDurability()){
								$player->getInventory()->setItemInHand(\pocketmine\item\Item::get(0));
							}else{
								$player->getInventory()->setItemInHand($item);
							}
						}
						self::giveItem($player, \pocketmine\item\Item::get(\pocketmine\item\Item::HONEYCOMB, 0, 3));
					}
					return true;
				}
				$player->sendMessage("蜂箱:蜂蜜等级 " . $honey . "/5,满级后玻璃瓶取蜂蜜 / 剪刀取蜜脾");
				return true;
			case "loom":
			case "cartography_table":
			case "fletching_table":
			case "lectern":
			case "stonecutter":
			case "jukebox":
				//装饰/未实现界面:明确提示,不假装可用
				$player->sendMessage($e[1] . ":界面未实现(装饰方块)");
				return true;
		}
		return false;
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
