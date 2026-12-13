<?php

namespace pocketmine\entity\ai;

use pocketmine\entity\Entity;
use pocketmine\entity\Hoglin;
use pocketmine\entity\Item as DroppedItem;
use pocketmine\entity\Piglin;
use pocketmine\entity\PiglinBrute;
use pocketmine\entity\Strider;
use pocketmine\entity\Wither;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\Item;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\DoubleTag;
use pocketmine\nbt\tag\FloatTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\Player;
use pocketmine\scheduler\CallbackTask;

/**
 * 下界生物 AI(5 tick 定时器,与 WitchAI 同一套移动/仇恨写法):
 * - 猪灵:中立。玩家穿任意金装备不主动攻击;被攻击记仇 30 秒(Piglin::$angryUntil);
 *   以物易物简化版:附近有掉落金锭时走过去捡起,停顿约 3 秒后扔出随机战利品。
 * - 猪灵蛮兵:无条件敌对近战(金装备不中立)。
 * - 疣猪兽:敌对近战+击退。
 * - 炽足兽:被动游荡,岩浆免疫(清 fireTicks;岩浆面行走简化为不沉底校验)。
 * - 凋灵:飞行追踪,每约 2 秒发射凋零头颅;半血阶段加速+近距离冲撞。
 * Java 玩家侧的敌意伤害在 JavaSession::tickMonsterAI(猪灵按金装备/记仇判定)。
 */
class NetherAI{

	private $AIHolder;
	private $state = []; //eid => 状态数组

	public $hatred_r = 16;

	const GOLD_ARMOR = [Item::GOLD_HELMET, Item::GOLD_CHESTPLATE, Item::GOLD_LEGGINGS, Item::GOLD_BOOTS];

	//以物易物战利品池:[物品id, meta, 数量, 权重](原版池的简化子集,只用已有物品)
	const BARTER_LOOT = [
		[368, 0, 4, 2], //末影珍珠(Item 无常量)
		[Item::STRING, 0, 8, 3],
		[Item::QUARTZ, 0, 8, 3],
		[Item::OBSIDIAN, 0, 1, 4],
		[Item::SOUL_SAND, 0, 8, 4],
		[Item::GLOWSTONE_DUST, 0, 8, 4],
		[Item::BLAZE_POWDER, 0, 2, 2],
		[Item::MAGMA_CREAM, 0, 2, 2],
		[Item::GOLDEN_CARROT, 0, 4, 2],
		[Item::LEATHER, 0, 4, 4],
		[Item::GRAVEL, 0, 8, 4],
	];

	public function __construct(AIHolder $AIHolder){
		$this->AIHolder = $AIHolder;
		if($this->AIHolder->getServer()->aiConfig["nether"] ?? true){
			$this->AIHolder->getServer()->getScheduler()->scheduleRepeatingTask(new CallbackTask([
				$this,
				"NetherTick"
			]), 5);
		}
	}

	/** 实体 close 时统一清理本 AI 状态(AIHolder::forgetEntity 调用) */
	public function forgetEntity($entityId){
		unset($this->state[$entityId]);
	}

	public function NetherTick(){
		foreach($this->AIHolder->getServer()->getLevels() as $level){
			foreach($level->getEntitiesByClasses([PiglinBrute::class, Piglin::class, Hoglin::class, Strider::class, Wither::class]) as $zo){
				if(!$zo->isAlive()){
					continue;
				}
				if($zo instanceof PiglinBrute){
					$this->tickMelee($zo, 0.55, 8.0);
				}elseif($zo instanceof Piglin){
					$this->tickPiglin($zo);
				}elseif($zo instanceof Hoglin){
					$this->tickMelee($zo, 0.5, 6.0, true);
				}elseif($zo instanceof Strider){
					$this->tickStrider($zo);
				}elseif($zo instanceof Wither){
					$this->tickWither($zo);
				}
			}
		}
	}

	private function &state(Entity $zo) : array{
		$id = $zo->getId();
		if(!isset($this->state[$id])){
			$this->state[$id] = ["cd" => 0, "barter" => 0, "wander" => 0, "yaw" => $zo->yaw];
		}
		return $this->state[$id];
	}

	private function findTarget(Entity $zo, $radius = null){
		$best = null;
		$bestDist = $radius ?? $this->hatred_r;
		foreach($zo->getViewers() as $p){
			if(!($p instanceof Player) or !$p->isAlive() or !$p->isSurvival()){
				continue;
			}
			$d = $zo->distance($p);
			if($d < $bestDist){
				$bestDist = $d;
				$best = $p;
			}
		}
		return $best;
	}

	public static function wearsGold(Player $p) : bool{
		foreach($p->getInventory()->getArmorContents() as $item){
			if(in_array($item->getId(), self::GOLD_ARMOR, true)){
				return true;
			}
		}
		return false;
	}

	/** 地面近战追击:速度 step 格/5tick,贴身 1.8 格内每秒一击 */
	private function tickMelee(Entity $zo, float $step, float $damage, bool $knockback = false){
		if(!$this->AIHolder->willMove($zo)){
			return;
		}
		$st = &$this->state($zo);
		if($st["cd"] > 0) $st["cd"] -= 5;
		$target = $this->findTarget($zo);
		if($target === null){
			return;
		}
		$dist = $zo->distance($target);
		$this->face($zo, $target);
		if($dist > 1.8){
			$this->moveGround($zo, $target->getX(), $target->getZ(), $step);
		}elseif($st["cd"] <= 0){
			$st["cd"] = 20;
			$target->attack($damage, new EntityDamageByEntityEvent($zo, $target, EntityDamageEvent::CAUSE_ENTITY_ATTACK, $damage));
			if($knockback){
				$dx = $target->getX() - $zo->getX();
				$dz = $target->getZ() - $zo->getZ();
				$len = sqrt($dx * $dx + $dz * $dz);
				if($len > 0.001){
					$target->knockBack($zo, 0, $dx / $len * 0.9, $dz / $len * 0.9);
				}
			}
		}
	}

	private function tickPiglin(Piglin $zo){
		if(!$this->AIHolder->willMove($zo)){
			return;
		}
		$st = &$this->state($zo);
		if($st["cd"] > 0) $st["cd"] -= 5;

		//以物易物进行中:停顿后扔战利品
		if($st["barter"] > 0){
			$st["barter"] -= 5;
			if($st["barter"] <= 0){
				$loot = $this->rollBarterLoot();
				$zo->getLevel()->dropItem(new Vector3($zo->getX(), $zo->getY() + 0.5, $zo->getZ()), $loot);
			}
			return;
		}

		//找附近掉落的金锭
		foreach($zo->getLevel()->getEntitiesByClasses([DroppedItem::class]) as $e){
			if($e instanceof DroppedItem and !$e->closed and $e->isAlive() and $e->getItem()->getId() === Item::GOLD_INGOT and $zo->distance($e) <= 8){
				if($zo->distance($e) <= 1.5){
					$item = $e->getItem();
					if($item->getCount() > 1){
						$item->setCount($item->getCount() - 1);
					}else{
						$e->close();
					}
					$st["barter"] = 60; //约 3 秒
				}else{
					$this->face($zo, $e);
					$this->moveGround($zo, $e->getX(), $e->getZ(), 0.45);
				}
				return;
			}
		}

		//敌意:记仇中,或目标没穿金装备时主动攻击(原版:无金装备即敌对)
		$target = $this->findTarget($zo);
		if($target === null){
			return;
		}
		$angry = microtime(true) < $zo->angryUntil;
		if(!$angry and self::wearsGold($target)){
			return; //中立
		}
		$dist = $zo->distance($target);
		$this->face($zo, $target);
		if($dist > 1.8){
			$this->moveGround($zo, $target->getX(), $target->getZ(), 0.5);
		}elseif($st["cd"] <= 0){
			$st["cd"] = 20;
			$target->attack(5.0, new EntityDamageByEntityEvent($zo, $target, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 5.0));
		}
	}

	private function rollBarterLoot() : Item{
		$total = 0;
		foreach(self::BARTER_LOOT as $row){
			$total += $row[3];
		}
		$r = mt_rand(1, $total);
		foreach(self::BARTER_LOOT as $row){
			$r -= $row[3];
			if($r <= 0){
				return Item::get($row[0], $row[1], $row[2]);
			}
		}
		return Item::get(Item::STRING, 0, 8);
	}

	private function tickStrider(Strider $zo){
		//岩浆免疫
		if($zo->fireTicks > 0){
			$zo->extinguish();
		}
		if(!$this->AIHolder->willMove($zo)){
			return;
		}
		$st = &$this->state($zo);
		if(--$st["wander"] <= 0){
			$st["wander"] = mt_rand(40, 120);
			$st["yaw"] = mt_rand(-180, 180);
		}
		$rad = deg2rad($st["yaw"]);
		$tx = $zo->getX() - sin($rad) * 4;
		$tz = $zo->getZ() + cos($rad) * 4;
		$this->moveGround($zo, $tx, $tz, 0.2);
	}

	private function tickWither(Wither $zo){
		if($zo->fireTicks > 0){
			$zo->extinguish();
		}
		$st = &$this->state($zo);
		if($st["cd"] > 0) $st["cd"] -= 5;
		$target = $this->findTarget($zo, 48);
		$halfPhase = $zo->getHealth() <= $zo->getMaxHealth() / 2;
		if($target === null){
			//无目标缓慢悬停回血(原版凋灵持续回血,简化为每秒 1 点)
			if(mt_rand(0, 3) === 0 and $zo->getHealth() < $zo->getMaxHealth()){
				$zo->setHealth(min($zo->getMaxHealth(), $zo->getHealth() + 1));
			}
			return;
		}
		$dist = $zo->distance($target);
		$this->face($zo, $target);

		//飞行追踪:保持在目标上方约 3 格、水平距离 8-14 格盘旋;半血阶段贴身冲撞
		$dx = $target->getX() - $zo->getX();
		$dz = $target->getZ() - $zo->getZ();
		$len = sqrt($dx * $dx + $dz * $dz);
		$speed = $halfPhase ? 0.55 : 0.4;
		$nx = $zo->getX();
		$nz = $zo->getZ();
		if($len > 0.001){
			if($halfPhase or $dist > 14){
				$nx += $dx / $len * $speed;
				$nz += $dz / $len * $speed;
			}elseif($dist < 8){
				$nx -= $dx / $len * $speed * 0.7;
				$nz -= $dz / $len * $speed * 0.7;
			}else{
				//横移盘旋
				$nx += -$dz / $len * $speed * 0.6;
				$nz += $dx / $len * $speed * 0.6;
			}
		}
		$targetY = $target->getY() + ($halfPhase ? 1.5 : 3.5);
		$ny = $zo->getY() + max(-0.4, min(0.4, $targetY - $zo->getY()));
		$zo->setPosition(new Vector3($nx, $ny, $nz));

		if($halfPhase and $dist < 2.5 and $st["cd"] <= 0){
			$st["cd"] = 20;
			$target->attack(12.0, new EntityDamageByEntityEvent($zo, $target, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 12.0));
			return;
		}
		if($st["cd"] <= 0 and $dist <= 32){
			$st["cd"] = $halfPhase ? 30 : 40;
			$this->shootSkull($zo, $target);
		}
	}

	private function shootSkull(Wither $zo, Player $target){
		$dx = $target->getX() - $zo->getX();
		$dy = ($target->getY() + 1) - ($zo->getY() + 2.5);
		$dz = $target->getZ() - $zo->getZ();
		$len = sqrt($dx * $dx + $dy * $dy + $dz * $dz);
		if($len < 0.001){
			return;
		}
		$speed = 0.7;
		$level = $zo->getLevel();
		$chunk = $level->getChunk(((int) floor($zo->getX())) >> 4, ((int) floor($zo->getZ())) >> 4, true);
		if($chunk === null){
			return;
		}
		$nbt = new CompoundTag("", [
			"Pos" => new ListTag("Pos", [
				new DoubleTag("", $zo->getX()),
				new DoubleTag("", $zo->getY() + 2.5),
				new DoubleTag("", $zo->getZ()),
			]),
			"Motion" => new ListTag("Motion", [
				new DoubleTag("", $dx / $len * $speed),
				new DoubleTag("", $dy / $len * $speed),
				new DoubleTag("", $dz / $len * $speed),
			]),
			"Rotation" => new ListTag("Rotation", [
				new FloatTag("", $zo->yaw),
				new FloatTag("", 0),
			]),
		]);
		$skull = Entity::createEntity("WitherSkull", $chunk, $nbt, $zo);
		if($skull !== null){
			$skull->spawnToAll();
		}
	}

	private function face(Entity $zo, Entity $target){
		$dx = $target->getX() - $zo->getX();
		$dz = $target->getZ() - $zo->getZ();
		$zo->setRotation($this->AIHolder->getyaw($dx, $dz), 0);
	}

	/** 地面移动(WitchAI 同款 ifjump Y 轴判断) */
	private function moveGround(Entity $zo, float $tx, float $tz, float $step){
		$dx = $tx - $zo->getX();
		$dz = $tz - $zo->getZ();
		$len = sqrt($dx * $dx + $dz * $dz);
		if($len < 0.001){
			return;
		}
		$mx = $dx / $len * min($step, $len);
		$mz = $dz / $len * min($step, $len);
		$pos = new Vector3($zo->getX() + $mx, floor($zo->getY()) + 1, $zo->getZ() + $mz);
		$zy = $this->AIHolder->ifjump($zo->getLevel(), $pos, true);
		if($zy === false){
			return;
		}
		$zo->setPosition(new Vector3($pos->x, $zy - 1, $pos->z));
	}
}
