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
 *  - 杂项批:铜系石头(1)7-15+泥土(3)3-15,功能方块木板(5)6-15+砂岩(24)3-10
 * 预留(未分配):沙子(12)3-15、石砖(98)4-15、砂岩(24)11-15、砖块(45)2-15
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

		//杂项批(2026-12-12):铜系+功能方块。载体段:石头7-15/泥土3-15/木板6-15/砂岩3-10
		$misc = [
			//铜:氧化 4 阶(未涂蜡可随机氧化,涂蜡锁定;斧刮蜡/降阶,蜜脾涂蜡)
			["copper_block", 1, 7, "Block of Copper"],
			["exposed_copper", 1, 8, "Exposed Copper"],
			["weathered_copper", 1, 9, "Weathered Copper"],
			["oxidized_copper", 1, 10, "Oxidized Copper"],
			["cut_copper", 1, 11, "Cut Copper"],
			["exposed_cut_copper", 1, 12, "Exposed Cut Copper"],
			["weathered_cut_copper", 1, 13, "Weathered Cut Copper"],
			["oxidized_cut_copper", 1, 14, "Oxidized Cut Copper"],
			["waxed_copper_block", 1, 15, "Waxed Block of Copper"],
			["waxed_exposed_copper", 3, 3, "Waxed Exposed Copper"],
			["waxed_weathered_copper", 3, 4, "Waxed Weathered Copper"],
			["waxed_oxidized_copper", 3, 5, "Waxed Oxidized Copper"],
			["waxed_cut_copper", 3, 6, "Waxed Cut Copper"],
			["waxed_exposed_cut_copper", 3, 7, "Waxed Exposed Cut Copper"],
			["waxed_weathered_cut_copper", 3, 8, "Waxed Weathered Cut Copper"],
			["waxed_oxidized_cut_copper", 3, 9, "Waxed Oxidized Cut Copper"],
			["copper_ore", 3, 10, "Copper Ore"],
			["deepslate_copper_ore", 3, 11, "Deepslate Copper Ore"],
			["raw_copper_block", 3, 12, "Block of Raw Copper"],
			["raw_iron_block", 3, 13, "Block of Raw Iron"],
			["raw_gold_block", 3, 14, "Block of Raw Gold"],
			["barrel", 3, 15, "Barrel"],
			["composter", 5, 6, "Composter"],
			["smoker", 5, 7, "Smoker"],
			["blast_furnace", 5, 8, "Blast Furnace"],
			["grindstone", 5, 9, "Grindstone"],
			["loom", 5, 10, "Loom"],
			["lectern", 5, 11, "Lectern"],
			["bell", 5, 12, "Bell"],
			["lodestone", 5, 13, "Lodestone"],
			["respawn_anchor", 5, 14, "Respawn Anchor"],
			["jukebox", 5, 15, "Jukebox"],
			["cartography_table", 24, 3, "Cartography Table"],
			["fletching_table", 24, 4, "Fletching Table"],
			["stonecutter", 24, 5, "Stonecutter"],
			["beehive", 24, 6, "Beehive"],
			["bee_nest", 24, 7, "Bee Nest"],
			["honeycomb_block", 24, 8, "Honeycomb Block"],
			["honey_block", 24, 9, "Honey Block"],
			["target", 24, 10, "Target"],
		];
		foreach($misc as $e){
			self::add($e[0], $e[1], $e[2], $e[3]);
		}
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
			return [[\pocketmine\item\Item::RAW_COPPER, 0, mt_rand(2, 5)]];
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

	/** 堆肥桶层数/重生锚充能:内存态(重启丢失,简化实现) */
	private static $miscState = [];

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
		$key = ($level !== null ? $level->getName() : "") . ":" . $block->x . "," . $block->y . "," . $block->z;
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
					$player->getInventory()->addItem(\pocketmine\item\Item::get(\pocketmine\item\Item::DYE, 15, 1)); //骨粉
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
				$player->getInventory()->addItem(\pocketmine\item\Item::get($table[$item->getId()], 0, 1));
				return true;
			case "grindstone":
				//简化:手持装备右键 -> 去附魔 + 恢复全部耐久(原版需两件同类合并)
				if($item->getId() === 0 or (!$item->hasEnchantments() and $item->getDamage() === 0)){
					$player->sendMessage("砂轮:手持带附魔/损伤的装备右键去附魔并修复");
					return true;
				}
				if($item->hasCompoundTag()){
					$tag = $item->getNamedTag();
					unset($tag->ench);
					$item->setNamedTag($tag);
				}
				$item->setDamage(0);
				$player->getInventory()->setItemInHand($item);
				$player->sendMessage("砂轮:已去附魔并修复");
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
					$player->getInventory()->addItem($compass);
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
				//无蜜蜂实体:简化为可收获(玻璃瓶->蜂蜜瓶,剪刀->蜜脾x3)
				if($item->getId() === \pocketmine\item\Item::GLASS_BOTTLE){
					if(!$creative){
						$item->setCount($item->getCount() - 1);
						$player->getInventory()->setItemInHand($item->getCount() > 0 ? $item : \pocketmine\item\Item::get(0));
					}
					$player->getInventory()->addItem(\pocketmine\item\Item::get(\pocketmine\item\Item::HONEY_BOTTLE, 0, 1));
					return true;
				}
				if($item->getId() === \pocketmine\item\Item::SHEARS){
					$player->getInventory()->addItem(\pocketmine\item\Item::get(\pocketmine\item\Item::HONEYCOMB, 0, 3));
					return true;
				}
				$player->sendMessage("蜂箱:玻璃瓶取蜂蜜 / 剪刀取蜜脾");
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
