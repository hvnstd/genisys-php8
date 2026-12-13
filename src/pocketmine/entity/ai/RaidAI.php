<?php

namespace pocketmine\entity\ai;

use pocketmine\entity\Effect;
use pocketmine\entity\ElderGuardian;
use pocketmine\entity\Entity;
use pocketmine\entity\Evoker;
use pocketmine\entity\Guardian;
use pocketmine\entity\IronGolem;
use pocketmine\entity\Pillager;
use pocketmine\entity\Ravager;
use pocketmine\entity\Vex;
use pocketmine\entity\Villager;
use pocketmine\entity\Vindicator;
use pocketmine\entity\WanderingTrader;
use pocketmine\entity\Warden;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\DoubleTag;
use pocketmine\nbt\tag\FloatTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\Player;
use pocketmine\scheduler\CallbackTask;

/**
 * 袭击 + 监守者 + 守卫者简化 AI(5 tick 定时器,移动沿用 WitchAI 的 ifjump 写法)。
 *
 * 袭击:带不祥之兆(Effect::BAD_OMEN)的 PE 玩家靠近村民(32 格内有村民)
 * 触发;波次 = 3 + 效果等级(上限 5 波),每波在村庄中心外圈 24-32 格生成
 * 掠夺者/卫道士为主,高波次加唤魔者/劫掠兽/女巫;波次全灭进下一波,
 * 全部打完且村民存活 = 胜利,附近玩家得村庄英雄;村民死光 = 失败。
 * 袭击状态在 self::$raids,JavaSession 据此发袭击血条(boss_bar)。
 * 简化取舍:无村庄边界/床/工作站判定(以村民位置为中心),无袭击者寻路
 * 进村(生成点外圈+仇恨村民/玩家直走),Java 玩家的不祥之兆触发未接
 * (Java 会话不是 Player 对象),袭击者对 Java 玩家的伤害走
 * JavaSession::tickMonsterAI 的表。
 *
 * 监守者:振动感知简化——非潜行玩家 16 格内被感知,潜行玩家 6 格内才被
 * 感知;感知后追击,近战 30 伤,10-20 格音波 10 伤(无视护甲简化为魔法
 * 伤害),黑暗效果周期施加。无愤怒值/嗅探/钻地动画。
 *
 * 守卫者:水中/近水追击,激光蓄力 2 秒后命中(无光束渲染,伤害+音效
 * 占位),远古守卫者激光更强+周期挖掘疲劳光环。
 */
class RaidAI{

	private $AIHolder;

	/** @var array<int, array> raidId => [level, cx, cy, cz, wave, totalWaves, raiders(id=>true),
	 *  villagers(触发时村民 id 快照=>true), spawnedThisWave, age, state, timer] */
	public static $raids = [];

	/** 袭击总超时(tick):20 分钟未结束强制回收,防袭击者卡地形永不结束 */
	const RAID_TIMEOUT_TICKS = 20 * 60 * 20;
	private static $nextRaidId = 1;

	/** @var array<int, array> entityId => 战斗状态 */
	private $state = [];

	public function __construct(AIHolder $AIHolder){
		$this->AIHolder = $AIHolder;
		if($this->AIHolder->getServer()->aiConfig["raid"] ?? true){
			$this->AIHolder->getServer()->getScheduler()->scheduleRepeatingTask(new CallbackTask([
				$this,
				"RaidTick"
			]), 5);
		}
	}

	public function RaidTick(){
		$this->tickRaids();
		foreach($this->AIHolder->getServer()->getLevels() as $level){
			foreach($level->getEntitiesByClasses([Pillager::class, Vindicator::class, Evoker::class, Ravager::class, Vex::class, Warden::class, Guardian::class]) as $zo){
				if(!$zo->isAlive()){
					continue;
				}
				if($zo instanceof Pillager){
					$this->tickPillager($zo);
				}elseif($zo instanceof Vindicator){
					$this->tickMelee($zo, 13.0, 0.55, 24);
				}elseif($zo instanceof Evoker){
					$this->tickEvoker($zo);
				}elseif($zo instanceof Ravager){
					$this->tickMelee($zo, 12.0, 0.5, 32, 2.6);
				}elseif($zo instanceof Vex){
					$this->tickVex($zo);
				}elseif($zo instanceof Warden){
					$this->tickWarden($zo);
				}elseif($zo instanceof Guardian){ //含 ElderGuardian
					$this->tickGuardian($zo);
				}
			}
		}
	}

	// ---------- 通用 ----------

	private function &st(Entity $zo){
		$id = $zo->getId();
		if(!isset($this->state[$id])){
			$this->state[$id] = ["cd" => 20, "cd2" => 0, "charge" => 0, "targetId" => null];
		}
		return $this->state[$id];
	}

	/** 最近的生存玩家或村民/铁傀儡(袭击者目标);$villagers=false 时只找玩家 */
	private function findTarget(Entity $zo, $radius, $villagers = true){
		$best = null;
		$bestDist = $radius;
		foreach($zo->getLevel()->getEntitiesByClasses([Player::class, Villager::class, IronGolem::class]) as $e){
			if($e === $zo or !$e->isAlive()){
				continue;
			}
			$ok = ($e instanceof Player and $e->isSurvival())
				or ($villagers and (($e instanceof Villager and !($e instanceof WanderingTrader)) or $e instanceof IronGolem));
			if(!$ok){
				continue;
			}
			$d = $zo->distance($e);
			if($d < $bestDist){
				$bestDist = $d;
				$best = $e;
			}
		}
		return $best;
	}

	/** 朝目标走(或保持距离 $keep),沿用 WitchAI 的 ifjump 地形判断 */
	private function moveToward(Entity $zo, Entity $target, $speed, $keep = 0){
		$dx = $target->getX() - $zo->getX();
		$dz = $target->getZ() - $zo->getZ();
		$len = sqrt($dx * $dx + $dz * $dz);
		if($len < 0.001){
			return;
		}
		$dir = 1;
		if($keep > 0 and $len < $keep){
			$dir = -0.7; //太近后退
		}elseif($keep > 0 and $len < $keep + 2){
			return; //距离合适站桩
		}
		$mx = $dx / $len * $speed * $dir;
		$mz = $dz / $len * $speed * $dir;
		$pos = new Vector3($zo->getX() + $mx, floor($zo->getY()) + 1, $zo->getZ() + $mz);
		$zy = $this->AIHolder->ifjump($zo->getLevel(), $pos, true);
		if($zy === false){
			return;
		}
		$zo->setPosition(new Vector3($pos->x, $zy - 1, $pos->z));
	}

	private function hurt(Entity $attacker, Entity $target, $damage, $cause = EntityDamageEvent::CAUSE_ENTITY_ATTACK){
		$target->attack($damage, new EntityDamageByEntityEvent($attacker, $target, $cause, $damage));
	}

	// ---------- 各生物 ----------

	private function tickPillager(Pillager $zo){
		$st = &$this->st($zo);
		if($st["cd"] > 0) $st["cd"] -= 5;
		$target = $this->findTarget($zo, 24);
		if($target === null){
			return;
		}
		$this->moveToward($zo, $target, 0.45, 8);
		if($st["cd"] <= 0 and $zo->distance($target) <= 16){
			$this->shootArrow($zo, $target);
			$st["cd"] = 60; //弩装填约 3 秒
		}
	}

	private function shootArrow(Entity $zo, Entity $target){
		$dx = $target->getX() - $zo->getX();
		$dy = ($target->getY() + 1) - ($zo->getY() + 1.5);
		$dz = $target->getZ() - $zo->getZ();
		$horizontal = sqrt($dx * $dx + $dz * $dz);
		if($horizontal < 0.001){
			return;
		}
		$speed = 1.6;
		$chunk = $zo->getLevel()->getChunk(((int) floor($zo->getX())) >> 4, ((int) floor($zo->getZ())) >> 4, true);
		if($chunk === null){
			return;
		}
		$nbt = new CompoundTag("", [
			"Pos" => new ListTag("Pos", [
				new DoubleTag("", $zo->getX()),
				new DoubleTag("", $zo->getY() + 1.5),
				new DoubleTag("", $zo->getZ()),
			]),
			"Motion" => new ListTag("Motion", [
				new DoubleTag("", $dx / $horizontal * $speed),
				new DoubleTag("", $dy / $horizontal * $speed + $horizontal * 0.02),
				new DoubleTag("", $dz / $horizontal * $speed),
			]),
			"Rotation" => new ListTag("Rotation", [
				new FloatTag("", $zo->yaw),
				new FloatTag("", 0),
			]),
		]);
		$arrow = Entity::createEntity("Arrow", $chunk, $nbt, $zo);
		if($arrow !== null){
			$arrow->spawnToAll();
		}
	}

	private function tickMelee(Entity $zo, $damage, $speed, $radius, $reach = 2.0){
		$st = &$this->st($zo);
		if($st["cd"] > 0) $st["cd"] -= 5;
		$target = $this->findTarget($zo, $radius);
		if($target === null){
			return;
		}
		$this->moveToward($zo, $target, $speed);
		if($st["cd"] <= 0 and $zo->distance($target) <= $reach){
			$this->hurt($zo, $target, $damage);
			if($zo instanceof Ravager and $target instanceof Player){
				$dx = $target->getX() - $zo->getX();
				$dz = $target->getZ() - $zo->getZ();
				$len = max(0.001, sqrt($dx * $dx + $dz * $dz));
				$target->knockBack($zo, $damage, $dx / $len, $dz / $len, 0.8);
			}
			$st["cd"] = 20;
		}
	}

	private function tickEvoker(Evoker $zo){
		$st = &$this->st($zo);
		if($st["cd"] > 0) $st["cd"] -= 5;
		if($st["cd2"] > 0) $st["cd2"] -= 5;
		$target = $this->findTarget($zo, 24);
		if($target === null){
			return;
		}
		$this->moveToward($zo, $target, 0.4, 8);
		$dist = $zo->distance($target);
		//尖牙:目标脚下直线 5 格,站在范围内吃 6 伤(简化无尖牙实体渲染)
		if($st["cd"] <= 0 and $dist <= 12){
			if($dist <= 6){
				$this->hurt($zo, $target, 6.0, EntityDamageEvent::CAUSE_MAGIC);
			}
			$st["cd"] = 60;
		}
		//召唤恼鬼:场上恼鬼少于 3 只时每约 15 秒召 2 只
		if($st["cd2"] <= 0){
			$vexCount = 0;
			foreach($zo->getLevel()->getEntitiesByClasses([Vex::class]) as $e){
				if($e instanceof Vex and $e->isAlive()){
					$vexCount++;
				}
			}
			if($vexCount < 3){
				for($i = 0; $i < 2; $i++){
					$vex = $this->spawnMob($zo->getLevel(), "Vex", $zo->getX() + mt_rand(-2, 2), $zo->getY() + 1, $zo->getZ() + mt_rand(-2, 2));
					if($vex !== null){
						//恼鬼登记进唤魔者所属袭击:不登记则波次会在恼鬼存活时提前结束
						foreach(self::$raids as $raidId => $raid){
							if(isset($raid["raiders"][$zo->getId()])){
								self::$raids[$raidId]["raiders"][$vex->getId()] = true;
								break;
							}
						}
					}
				}
			}
			$st["cd2"] = 300;
		}
	}

	private function tickVex(Vex $zo){
		$st = &$this->st($zo);
		if($st["cd"] > 0) $st["cd"] -= 5;
		$target = $this->findTarget($zo, 24);
		if($target === null){
			return;
		}
		//飞行穿墙:直线朝目标位置移动(简化)
		$dx = $target->getX() - $zo->getX();
		$dy = ($target->getY() + 0.5) - $zo->getY();
		$dz = $target->getZ() - $zo->getZ();
		$len = sqrt($dx * $dx + $dy * $dy + $dz * $dz);
		if($len > 0.001){
			$step = min(0.5, $len);
			$zo->setPosition(new Vector3(
				$zo->getX() + $dx / $len * $step,
				$zo->getY() + $dy / $len * $step,
				$zo->getZ() + $dz / $len * $step
			));
		}
		if($st["cd"] <= 0 and $zo->distance($target) <= 1.6){
			$this->hurt($zo, $target, 9.0);
			$st["cd"] = 20;
		}
	}

	private function tickWarden(Warden $zo){
		$st = &$this->st($zo);
		if($st["cd"] > 0) $st["cd"] -= 5;
		if($st["cd2"] > 0) $st["cd2"] -= 5;
		//振动感知简化:非潜行 16 格、潜行 6 格内被感知
		$best = null;
		$bestDist = PHP_INT_MAX;
		foreach($zo->getLevel()->getEntitiesByClasses([Player::class]) as $e){
			if(!($e instanceof Player) or !$e->isAlive() or !$e->isSurvival()){
				continue;
			}
			$d = $zo->distance($e);
			$range = $e->isSneaking() ? 6 : 16;
			if($d <= $range and $d < $bestDist){
				$bestDist = $d;
				$best = $e;
			}
		}
		if($best === null){
			return;
		}
		//黑暗光环:周期给感知范围内玩家黑暗
		if($st["cd2"] <= 0){
			if(!$best->hasEffect(Effect::BLINDNESS)){
				$best->addEffect(Effect::getEffect(Effect::BLINDNESS)->setAmplifier(0)->setDuration(6 * 20));
			}
			$st["cd2"] = 120;
		}
		$this->moveToward($zo, $best, 0.55);
		if($st["cd"] <= 0){
			if($bestDist <= 2.6){
				$this->hurt($zo, $best, 30.0);
				$st["cd"] = 20;
			}elseif($bestDist >= 8 and $bestDist <= 20){
				//音波:无视护甲简化为魔法伤害
				$this->hurt($zo, $best, 10.0, EntityDamageEvent::CAUSE_MAGIC);
				$st["cd"] = 60;
			}
		}
	}

	private function tickGuardian(Guardian $zo){
		$st = &$this->st($zo);
		if($st["cd"] > 0) $st["cd"] -= 5;
		$elder = $zo instanceof ElderGuardian;
		$target = $this->findTarget($zo, 24, false);
		//远古守卫者挖掘疲劳光环
		if($elder and $st["cd2"] !== null){
			if($st["cd2"] > 0) $st["cd2"] -= 5;
			if($st["cd2"] <= 0 and $target !== null and $target instanceof Player){
				$target->addEffect(Effect::getEffect(Effect::MINING_FATIGUE)->setAmplifier(2)->setDuration(60 * 20));
				$st["cd2"] = 1200;
			}
		}
		if($target === null){
			$st["charge"] = 0;
			return;
		}
		$this->moveToward($zo, $target, 0.4, 6);
		$dist = $zo->distance($target);
		if($dist <= 16){
			//激光蓄力 2 秒(40 tick),蓄满命中;目标跑出 20 格打断
			$st["charge"] += 5;
			if($st["charge"] >= 40){
				$this->hurt($zo, $target, $elder ? 8.0 : 6.0, EntityDamageEvent::CAUSE_MAGIC);
				$st["charge"] = 0;
				$st["cd"] = 20;
			}
		}else{
			$st["charge"] = 0;
		}
	}

	// ---------- 袭击事件 ----------

	private function spawnMob($level, $name, $x, $y, $z){
		$chunk = $level->getChunk(((int) floor($x)) >> 4, ((int) floor($z)) >> 4, true);
		if($chunk === null){
			return null;
		}
		$nbt = new CompoundTag("", [
			"Pos" => new ListTag("Pos", [
				new DoubleTag("", $x),
				new DoubleTag("", $y),
				new DoubleTag("", $z),
			]),
			"Motion" => new ListTag("Motion", [
				new DoubleTag("", 0),
				new DoubleTag("", 0),
				new DoubleTag("", 0),
			]),
			"Rotation" => new ListTag("Rotation", [
				new FloatTag("", 0),
				new FloatTag("", 0),
			]),
		]);
		$e = Entity::createEntity($name, $chunk, $nbt);
		if($e !== null){
			$e->spawnToAll();
		}
		return $e;
	}

	private function tickRaids(){
		$server = $this->AIHolder->getServer();
		//触发:带不祥之兆的玩家靠近村民
		foreach($server->getOnlinePlayers() as $p){
			if(!$p->isAlive() or !$p->hasEffect(Effect::BAD_OMEN)){
				continue;
			}
			$level = $p->getLevel();
			$villagers = [];
			foreach($level->getEntitiesByClasses([Villager::class]) as $e){
				//流浪商人是 Villager 子类,但不算村庄村民:不触发、不计入快照
				if($e instanceof Villager and !($e instanceof WanderingTrader) and $e->isAlive() and $e->distance($p) <= 48){
					$villagers[] = $e;
				}
			}
			if(count($villagers) === 0){
				continue;
			}
			//同中心已有袭击则不重复触发
			$cx = 0; $cy = 0; $cz = 0;
			foreach($villagers as $v){
				$cx += $v->getX(); $cy += $v->getY(); $cz += $v->getZ();
			}
			$n = count($villagers);
			$cx /= $n; $cy /= $n; $cz /= $n;
			$dup = false;
			foreach(self::$raids as $raid){
				if($raid["level"] === $level and abs($raid["cx"] - $cx) < 64 and abs($raid["cz"] - $cz) < 64){
					$dup = true;
					break;
				}
			}
			if($dup){
				continue;
			}
			$omen = $p->getEffect(Effect::BAD_OMEN);
			$waves = min(5, 3 + ($omen !== null ? $omen->getAmplifier() : 0));
			$p->removeEffect(Effect::BAD_OMEN);
			$id = self::$nextRaidId++;
			$snapshot = [];
			foreach($villagers as $v){
				$snapshot[$v->getId()] = true; //村民快照:胜负只认这批 id,后出生/路过的村民不算
			}
			self::$raids[$id] = [
				"level" => $level, "cx" => $cx, "cy" => $cy, "cz" => $cz,
				"wave" => 0, "totalWaves" => $waves, "raiders" => [],
				"villagers" => $snapshot, "spawnedThisWave" => 0, "age" => 0,
				"state" => "between", "timer" => 100, //5 秒后第一波
			];
			$server->broadcastMessage("§c袭击开始了!");
		}

		//推进已有袭击
		foreach(self::$raids as $id => &$raid){
			$level = $raid["level"];
			$raid["age"] = ($raid["age"] ?? 0) + 5;
			//清理已死袭击者
			foreach(array_keys($raid["raiders"]) as $eid){
				$e = $level->getEntity($eid);
				if($e === null or !$e->isAlive()){
					unset($raid["raiders"][$eid]);
				}
			}
			//超时回收:袭击者卡地形/玩家离场时不无限挂着,连同袭击者一起清掉
			if($raid["age"] >= self::RAID_TIMEOUT_TICKS){
				foreach(array_keys($raid["raiders"]) as $eid){
					$e = $level->getEntity($eid);
					if($e !== null){
						$e->close();
					}
				}
				$server->broadcastMessage("§c袭击超时,袭击者已散去");
				unset(self::$raids[$id]);
				continue;
			}
			//村民存活判定:只认触发时快照 id(排除流浪商人,后出生村民不续命)
			$villagersAlive = 0;
			foreach(array_keys($raid["villagers"] ?? []) as $vid){
				$e = $level->getEntity($vid);
				if($e instanceof Villager and !($e instanceof WanderingTrader) and $e->isAlive()){
					$villagersAlive++;
				}
			}
			if($villagersAlive === 0){
				$server->broadcastMessage("§c袭击失败:村民已全部死亡");
				unset(self::$raids[$id]);
				continue;
			}
			if($raid["state"] === "between"){
				$raid["timer"] -= 5;
				if($raid["timer"] <= 0){
					$spawned = $this->spawnWave($raid, $raid["wave"] + 1);
					if($spawned === 0){
						//生成 0 只(无地面/区块未加载)不推进波次,稍后重试
						$raid["timer"] = 100;
						continue;
					}
					$raid["wave"]++;
					$raid["spawnedThisWave"] = $spawned;
					$raid["state"] = "fighting";
					$server->broadcastMessage("§c袭击第 " . $raid["wave"] . " / " . $raid["totalWaves"] . " 波!");
				}
			}elseif($raid["state"] === "fighting" and count($raid["raiders"]) === 0 and ($raid["spawnedThisWave"] ?? 0) > 0){
				if($raid["wave"] >= $raid["totalWaves"]){
					//胜利:附近玩家村庄英雄
					foreach($server->getOnlinePlayers() as $p){
						if($p->getLevel() === $level
							and abs($p->getX() - $raid["cx"]) < 64 and abs($p->getZ() - $raid["cz"]) < 64){
							$p->addEffect(Effect::getEffect(Effect::HERO_OF_THE_VILLAGE)->setAmplifier(0)->setDuration(40 * 60 * 20));
						}
					}
					$server->broadcastMessage("§a袭击胜利!");
					unset(self::$raids[$id]);
					continue;
				}
				$raid["state"] = "between";
				$raid["timer"] = 200; //波间 10 秒
				$raid["spawnedThisWave"] = 0;
			}elseif($raid["state"] === "fighting" and count($raid["raiders"]) === 0){
				//本波从未生成过却进了 fighting(旧存档/异常路径):回 between 重试,不算打完
				$raid["state"] = "between";
				$raid["timer"] = 100;
			}
		}
		unset($raid);
	}

	/** 在 ($x,$z) 附近找可站地面:返回站立 y 或 null(区块未加载/无地面) */
	private function findGroundY($level, $x, $z, $cy){
		$bx = (int) floor($x);
		$bz = (int) floor($z);
		if($level->getChunk($bx >> 4, $bz >> 4, false) === null){
			return null;
		}
		for($y = min(126, (int) floor($cy) + 16); $y >= max(1, (int) floor($cy) - 24); $y--){
			$below = $level->getBlockIdAt($bx, $y - 1, $bz);
			if($below === 0 or $below === 8 or $below === 9 or $below === 10 or $below === 11){
				continue; //脚下须是实心地面,不是空气/水/岩浆
			}
			if($level->getBlockIdAt($bx, $y, $bz) === 0 and $level->getBlockIdAt($bx, $y + 1, $bz) === 0){
				return $y;
			}
		}
		return null;
	}

	/** 生成一波袭击者,返回实际生成数(0 = 没找到地面,调用方不推进波次) */
	private function spawnWave(array &$raid, $wave){
		$spawned = 0;
		$comp = [];
		$comp[] = ["Pillager", 2 + $wave];
		$comp[] = ["Vindicator", 1 + $wave];
		if($wave >= 2) $comp[] = ["Witch", 1];
		if($wave >= 3) $comp[] = ["Evoker", 1];
		if($wave >= 3) $comp[] = ["Ravager", 1];
		if($wave >= 5) $comp[] = ["Evoker", 1];
		if($wave >= 5) $comp[] = ["Ravager", 1];
		$angle = mt_rand(0, 359) * M_PI / 180;
		foreach($comp as $entry){
			for($i = 0; $i < $entry[1]; $i++){
				//生成点找地面:外圈多试几个角度/半径,找不到就不生成(不埋地/不刷半空)
				$e = null;
				for($try = 0; $try < 8 and $e === null; $try++){
					$r = mt_rand(24, 32);
					$a = $angle + mt_rand(-40, 40) * M_PI / 180;
					$x = $raid["cx"] + cos($a) * $r;
					$z = $raid["cz"] + sin($a) * $r;
					$y = $this->findGroundY($raid["level"], $x, $z, $raid["cy"]);
					if($y !== null){
						$e = $this->spawnMob($raid["level"], $entry[0], $x, $y, $z);
					}
				}
				if($e !== null){
					$raid["raiders"][$e->getId()] = true;
					$spawned++;
				}
			}
		}
		return $spawned;
	}

	/** 实体 close 时统一清理本 AI 状态(AIHolder::forgetEntity 调用) */
	public function forgetEntity($entityId){
		unset($this->state[$entityId]);
	}

	/** JavaSession 血条用:离 ($x,$z) 最近的袭击进度 [wave,totalWaves,aliveRaiders] 或 null */
	public static function raidNear($level, $x, $z){
		$best = null;
		$bestDist = 96;
		foreach(self::$raids as $raid){
			if($raid["level"] !== $level){
				continue;
			}
			$d = sqrt(($raid["cx"] - $x) ** 2 + ($raid["cz"] - $z) ** 2);
			if($d < $bestDist){
				$bestDist = $d;
				$best = $raid;
			}
		}
		if($best === null){
			return null;
		}
		return [$best["wave"], $best["totalWaves"], count($best["raiders"])];
	}
}
