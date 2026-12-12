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
 *
 * 预留(未分配,供后续装饰族使用,分配前先真机探活):
 *  - 石头(1) meta 7-15、泥土(3) meta 3-15、木板(5) meta 6-15
 *  - 沙子(12) meta 3-15、石砖(98) meta 4-15、砂岩(24) meta 3-15
 *  - 砖块(45) meta 2-15、圆石/沙砾已满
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
		//龙蛋:末地石 meta 1 载体(PE 无龙蛋方块 id;避开黑曜石 49:1 已被远古残骸占用)
		self::add("dragon_egg", 121 /*END_STONE*/, 1, "Dragon Egg");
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
