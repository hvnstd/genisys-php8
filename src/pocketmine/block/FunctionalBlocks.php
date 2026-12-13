<?php
namespace pocketmine\block;

use pocketmine\entity\Effect;
use pocketmine\item\Item;
use pocketmine\level\Level;
use pocketmine\math\Vector3;
use pocketmine\Player;

/**
 * 功能方块载体(砖块 45 meta 3-11)的交互与周期逻辑。
 * 状态为内存态(讲台书/唱片/信标效果),重启丢失——与杂项包同口径,已注明。
 * PE 与 Java 共用:Java 侧菜单窗口在 JavaSession,右键降级交互走 activateJava()。
 */
class FunctionalBlocks{

	/** @var array key => state */
	private static $state = [];

	public static function isFunctional(int $id, ?int $meta) : bool{
		return $id === 45 and $meta !== null and $meta >= 3 and $meta <= 11;
	}

	/** 状态键:方块类型(meta) + level id + 坐标,同坐标换类型/换世界不串状态 */
	private static function key(Level $level, Vector3 $pos, $meta = null) : string{
		$type = $meta !== null ? (int) $meta : ($pos instanceof Block ? $pos->getDamage() : -1);
		return "45:" . $type . "@" . $level->getId() . ":" . (int)$pos->x . "," . (int)$pos->y . "," . (int)$pos->z;
	}

	/** 功能方块被破坏:清理状态,讲台书/唱片机唱片掉落,不蒸发 */
	public static function onBreak(Block $block){
		$level = $block->getLevel();
		if($level === null){
			return;
		}
		$k = self::key($level, $block);
		$st = self::$state[$k] ?? null;
		unset(self::$state[$k]);
		if($st === null){
			return;
		}
		if($block->getDamage() === 6 and isset($st["id"])){ //讲台上的书
			$level->dropItem($block, Item::get($st["id"], $st["meta"] ?? 0, 1));
		}elseif($block->getDamage() === 7 and isset($st["meta"])){ //唱片机里的唱片(纸替身)
			$level->dropItem($block, Item::get(Item::PAPER, $st["meta"], 1));
		}
	}

	/** PE 右键;返回是否已处理 */
	public static function activate(Block $block, Item $item, ?Player $player) : bool{
		if($player === null or $block->getLevel() === null){
			return false;
		}
		$level = $block->getLevel();
		$meta = $block->getDamage();
		$k = self::key($level, $block);
		$inv = $player->getInventory();
		switch($meta){
			case 3: //织布机:手持染料给旗帜/羊毛上图案(简化:消耗染料,产出改名羊毛作旗帜替身)
				if($item->getId() === Item::DYE){
					self::consume($player, $item);
					$banner = Item::get(Item::WOOL, $item->getDamage(), 1);
					$banner->setCustomName("Banner");
					self::give($player, $banner);
					$player->sendMessage("§a织布机:已织出旗帜(替身)");
				}else{
					$player->sendMessage("§e织布机:手持染料右键织旗帜");
				}
				return true;
			case 4: //制图台:地图+纸复制 / 地图+玻璃板缩放
				if($item->getId() === Item::FILLED_MAP or $item->getId() === Item::MAP){
					$player->sendMessage("§e制图台:手持纸复制地图,手持玻璃板缩放(需地图在背包)");
				}elseif($item->getId() === Item::PAPER and self::takeFromInventory($player, Item::FILLED_MAP, -1, 1)){
					self::consume($player, $item);
					self::give($player, Item::get(Item::FILLED_MAP, 0, 2));
					$player->sendMessage("§a制图台:地图已复制");
				}elseif($item->getId() === Item::GLASS_PANE and self::takeFromInventory($player, Item::FILLED_MAP, -1, 1)){
					self::consume($player, $item);
					self::give($player, Item::get(Item::FILLED_MAP, 1, 1));
					$player->sendMessage("§a制图台:地图已缩放");
				}else{
					$player->sendMessage("§e制图台:背包放地图,手持纸/玻璃板右键");
				}
				return true;
			case 5: //制箭台:木棍+羽毛+燧石 -> 箭(村民工作站语义保留)
				if(self::hasInInventory($player, Item::STICK) and self::hasInInventory($player, Item::FEATHER) and self::hasInInventory($player, Item::FLINT) and self::takeFromInventory($player, Item::STICK, -1, 1) and self::takeFromInventory($player, Item::FEATHER, -1, 1) and self::takeFromInventory($player, Item::FLINT, -1, 1)){ //先全查再扣,防部分消耗蒸发
					self::give($player, Item::get(Item::ARROW, 0, 4));
					$player->sendMessage("§a制箭台:制成 4 支箭");
				}else{
					$player->sendMessage("§e制箭台:背包需木棍+羽毛+燧石各1(也是制箭村民工作站)");
				}
				return true;
			case 6: //讲台:放书/翻页/潜行取书
				$st = self::$state[$k] ?? null;
				if($player->isSneaking() and $st !== null){
					self::give($player, Item::get($st["id"], $st["meta"], 1));
					unset(self::$state[$k]);
					$player->sendMessage("§a讲台:已取回书");
				}elseif($st === null and ($item->getId() === Item::BOOK or $item->getId() === Item::ENCHANTED_BOOK)){
					self::$state[$k] = ["id" => $item->getId(), "meta" => $item->getDamage(), "page" => 1];
					self::consume($player, $item);
					$player->sendMessage("§a讲台:书已放上,右键翻页,潜行右键取回");
				}elseif($st !== null){
					$st["page"] = ($st["page"] % 8) + 1;
					self::$state[$k] = $st;
					$player->sendMessage("§f讲台:第 " . $st["page"] . " 页");
				}else{
					$player->sendMessage("§e讲台:手持书右键放上");
				}
				return true;
			case 7: //唱片机:放/取唱片(唱片以改名纸替身,音效近似)
				$st = self::$state[$k] ?? null;
				if($st !== null){
					self::give($player, Item::get(Item::PAPER, $st["meta"], 1));
					unset(self::$state[$k]);
					$player->sendMessage("§a唱片机:已取出唱片");
				}elseif($item->getId() === Item::PAPER){
					self::$state[$k] = ["meta" => $item->getDamage()];
					self::consume($player, $item);
					$level->addSound(new \pocketmine\level\sound\ClickSound($block));
					$player->sendMessage("§d♪ 唱片播放中(替身音效)");
				}else{
					$player->sendMessage("§e唱片机:手持唱片(纸替身)右键播放");
				}
				return true;
			case 8: //信标:金字塔检测+手持矿物切换效果
				$layers = self::beaconLayers($level, $block);
				if($layers === 0){
					$player->sendMessage("§c信标:下方需铁/金/钻石/绿宝石块金字塔");
					return true;
				}
				$effects = [Effect::SPEED, Effect::HASTE, Effect::DAMAGE_RESISTANCE, Effect::JUMP, Effect::STRENGTH, Effect::REGENERATION];
				$names = ["速度", "急迫", "抗性", "跳跃", "力量", "再生"];
				$cur = self::$state[$k]["effect"] ?? 0;
				if(in_array($item->getId(), [Item::IRON_INGOT, Item::GOLD_INGOT, Item::DIAMOND, Item::EMERALD], true)){
					self::consume($player, $item);
					$cur = ($cur + 1) % count($effects);
					self::$state[$k] = ["effect" => $cur];
					$player->sendMessage("§a信标效果切换为 " . $names[$cur] . "(金字塔 " . $layers . " 层)");
				}else{
					$player->sendMessage("§e信标:金字塔 " . $layers . " 层,当前效果 " . $names[$cur] . ",手持矿物右键切换");
				}
				self::applyBeacon($level, $block, $layers, $effects[$cur]);
				$level->scheduleUpdate($block, 80);
				return true;
			case 9: //潮涌核心:水中+海晶石框架简化检测
				$active = self::conduitActive($level, $block);
				$player->sendMessage($active ? "§b潮涌核心:已激活,附近水下获得潮涌能量" : "§c潮涌核心:需在水中且周围有海晶石类方块");
				if($active){
					self::applyConduit($level, $block);
					$level->scheduleUpdate($block, 80);
				}
				return true;
			case 10: //脚手架:右键爬到柱顶
				$y = (int)$block->y;
				while($y < 127 and $level->getBlockIdAt((int)$block->x, $y + 1, (int)$block->z) === 45 and $level->getBlockDataAt((int)$block->x, $y + 1, (int)$block->z) === 10){
					++$y;
				}
				$player->teleport(new Vector3($block->x + 0.5, $y + 1, $block->z + 0.5));
				return true;
			case 11: //细雪:右键提示(陷落逻辑在 onUpdate)
				$player->sendMessage("§f细雪:站进去会陷落冻伤,皮靴可防");
				return true;
		}
		return false;
	}

	/** 周期更新:信标/潮涌续期,细雪冻伤 */
	public static function onUpdate(Block $block){
		$level = $block->getLevel();
		if($level === null){
			return;
		}
		$meta = $block->getDamage();
		if($meta === 8){
			$layers = self::beaconLayers($level, $block);
			if($layers > 0){
				$effects = [Effect::SPEED, Effect::HASTE, Effect::DAMAGE_RESISTANCE, Effect::JUMP, Effect::STRENGTH, Effect::REGENERATION];
				$cur = self::$state[self::key($level, $block)]["effect"] ?? 0;
				self::applyBeacon($level, $block, $layers, $effects[$cur]);
				$level->scheduleUpdate($block, 80);
			}
		}elseif($meta === 9 and self::conduitActive($level, $block)){
			self::applyConduit($level, $block);
			$level->scheduleUpdate($block, 80);
		}elseif($meta === 11){
			foreach($level->getPlayers() as $p){
				if((int)floor($p->x) === (int)$block->x and (int)floor($p->z) === (int)$block->z and abs($p->y - $block->y) < 1.2){
					$boots = $p->getInventory()->getArmorItem(3);
					if($boots->getId() !== Item::LEATHER_BOOTS){
						$p->setMotion(new Vector3($p->getMotion()->x * 0.4, -0.05, $p->getMotion()->z * 0.4));
						$p->attack(1, new \pocketmine\event\entity\EntityDamageEvent($p, \pocketmine\event\entity\EntityDamageEvent::CAUSE_CUSTOM, 1));
					}
				}
			}
			$level->scheduleUpdate($block, 20);
		}
	}

	private static function beaconLayers(Level $level, Vector3 $pos) : int{
		$valid = [42, 41, 57, 133]; //铁/金/钻石/绿宝石块
		$layers = 0;
		for($l = 1; $l <= 4; ++$l){
			$ok = true;
			for($dx = -$l; $dx <= $l and $ok; ++$dx){
				for($dz = -$l; $dz <= $l; ++$dz){
					if(!in_array($level->getBlockIdAt((int)$pos->x + $dx, (int)$pos->y - $l, (int)$pos->z + $dz), $valid, true)){
						$ok = false;
						break;
					}
				}
			}
			if(!$ok){
				break;
			}
			$layers = $l;
		}
		return $layers;
	}

	private static function applyBeacon(Level $level, Vector3 $pos, int $layers, int $effectId){
		$range = 10 + $layers * 10;
		foreach($level->getPlayers() as $p){
			if($p->distance($pos) <= $range){
				$p->addEffect(Effect::getEffect($effectId)->setDuration(200)->setAmplifier($layers >= 4 ? 1 : 0));
			}
		}
	}

	private static function conduitActive(Level $level, Vector3 $pos) : bool{
		$inWater = in_array($level->getBlockIdAt((int)$pos->x, (int)$pos->y + 1, (int)$pos->z), [8, 9], true);
		if(!$inWater){
			return false;
		}
		$count = 0;
		for($dx = -2; $dx <= 2; ++$dx) for($dy = -2; $dy <= 2; ++$dy) for($dz = -2; $dz <= 2; ++$dz){
			$id = $level->getBlockIdAt((int)$pos->x + $dx, (int)$pos->y + $dy, (int)$pos->z + $dz);
			if(in_array($id, [168, 169, 89], true)){ //海晶/海晶灯/萤石近似
				++$count;
			}
		}
		return $count >= 8;
	}

	private static function applyConduit(Level $level, Vector3 $pos){
		foreach($level->getPlayers() as $p){
			if($p->distance($pos) <= 32 and $p->isInsideOfWater()){
				$p->addEffect(Effect::getEffect(Effect::WATER_BREATHING)->setDuration(200));
				$p->addEffect(Effect::getEffect(Effect::NIGHT_VISION)->setDuration(200));
			}
		}
	}

	private static function consume(Player $player, Item $item){
		if($player->isCreative()){
			return;
		}
		$inv = $player->getInventory();
		$slot = $inv->getHeldItemSlot();
		$held = $inv->getItem($slot);
		if($held->getCount() <= 1){
			$inv->setItem($slot, Item::get(Item::AIR, 0, 0));
		}else{
			$held->setCount($held->getCount() - 1);
			$inv->setItem($slot, $held);
		}
	}

	private static function hasInInventory(Player $player, int $id) : bool{
		if($player->isCreative()){
			return true;
		}
		foreach($player->getInventory()->getContents() as $it){
			if($it->getId() === $id and $it->getCount() >= 1){
				return true;
			}
		}
		return false;
	}

	private static function takeFromInventory(Player $player, int $id, int $meta, int $count) : bool{
		if($player->isCreative()){
			return true;
		}
		$inv = $player->getInventory();
		foreach($inv->getContents() as $slot => $it){
			if($it->getId() === $id and ($meta < 0 or $it->getDamage() === $meta) and $it->getCount() >= $count){
				if($it->getCount() <= $count){
					$inv->setItem($slot, Item::get(Item::AIR, 0, 0));
				}else{
					$it->setCount($it->getCount() - $count);
					$inv->setItem($slot, $it);
				}
				return true;
			}
		}
		return false;
	}

	private static function give(Player $player, Item $item){
		$left = $player->getInventory()->addItem($item);
		foreach($left as $l){
			$player->getLevel()->dropItem($player, $l);
		}
	}
}
