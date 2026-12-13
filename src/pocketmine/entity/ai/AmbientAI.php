<?php

namespace pocketmine\entity\ai;

use pocketmine\entity\Allay;
use pocketmine\entity\Axolotl;
use pocketmine\entity\Bee;
use pocketmine\entity\Effect;
use pocketmine\entity\Endermite;
use pocketmine\entity\Entity;
use pocketmine\entity\Frog;
use pocketmine\entity\Goat;
use pocketmine\entity\PolarBear;
use pocketmine\entity\Pufferfish;
use pocketmine\entity\Shulker;
use pocketmine\entity\ShulkerBullet;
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
 * 实体第三批(氛围/海洋/末地)的特殊行为,5 tick 一轮:
 * - 潜影贝:静止,每约 5 秒向 16 格内玩家发追踪浮空弹
 * - 蜜蜂:被激怒后追蜇(伤害 2+中毒),蜇后约 60 秒死亡;平时飞行游荡
 * - 山羊:周期冲撞附近玩家(伤害 2+击退)
 * - 北极熊:中立,玩家贴近或受击时反击(伤害 6)
 * - 末影螨:追击玩家近战(伤害 2)
 * - 河豚:接触中毒;美西螈:水中缓慢回血;青蛙:跳跃移动
 * - 悦灵:跟随附近玩家(拾物未做)
 * 其余被动生物走 CowAI 漫游(借模型同 NETWORK_ID 自动命中)
 * 或 Squid 游泳 onUpdate,不在此重复驱动。
 */
class AmbientAI{

	private $AIHolder;
	/** @var array eid => 状态 */
	private $state = [];

	public function __construct(AIHolder $AIHolder){
		$this->AIHolder = $AIHolder;
		if($this->AIHolder->getServer()->aiConfig["ambient"] ?? true){
			$this->AIHolder->getServer()->getScheduler()->scheduleRepeatingTask(new CallbackTask([
				$this,
				"AmbientTick"
			]), 5);
		}
	}

	/** 实体 close 时统一清理本 AI 状态(AIHolder::forgetEntity 调用) */
	public function forgetEntity($entityId){
		unset($this->state[$entityId]);
	}

	public function AmbientTick(){
		foreach($this->AIHolder->getServer()->getLevels() as $level){
			foreach($level->getEntitiesByClasses([ShulkerBullet::class, Shulker::class, Bee::class, Goat::class, PolarBear::class, Endermite::class, Pufferfish::class, Axolotl::class, Frog::class, Allay::class]) as $zo){
				if(!$zo->isAlive() or $zo->closed){
					continue;
				}
				if($zo instanceof ShulkerBullet){
					$this->tickBullet($zo);
					continue;
				}
				if(!$this->AIHolder->willMove($zo)){
					continue;
				}
				$st = &$this->state[$zo->getId()];
				if($st === null){
					$st = ["cd" => mt_rand(20, 100), "hurtBy" => null];
				}
				if($st["cd"] > 0) $st["cd"] -= 5;

				if($zo instanceof Bee or $zo instanceof Allay){
					$zo->age = 0; //借蝙蝠模型:Bat::onUpdate 10 分钟自杀不适用
				}
				if($zo instanceof Shulker){
					$this->tickShulker($zo, $st);
				}elseif($zo instanceof Bee){
					$this->tickBee($zo, $st);
				}elseif($zo instanceof Goat){
					$this->tickGoat($zo, $st);
				}elseif($zo instanceof PolarBear){
					$this->tickPolarBear($zo, $st);
				}elseif($zo instanceof Endermite){
					$this->tickEndermite($zo, $st);
				}elseif($zo instanceof Pufferfish){
					$target = $this->findTarget($zo, 1.5);
					if($target !== null and $st["cd"] <= 0){
						$target->addEffect(Effect::getEffect(Effect::POISON)->setAmplifier(0)->setDuration(5 * 20));
						$st["cd"] = 100;
					}
				}elseif($zo instanceof Axolotl){
					if($zo->isInsideOfWater() and $zo->getHealth() < $zo->getMaxHealth() and $st["cd"] <= 0){
						$zo->addEffect(Effect::getEffect(Effect::REGENERATION)->setAmplifier(0)->setDuration(5 * 20));
						$st["cd"] = 200;
					}
				}elseif($zo instanceof Frog){
					if($zo->onGround and $st["cd"] <= 0){
						$angle = mt_rand(0, 359) * M_PI / 180;
						$zo->setMotion(new Vector3(sin($angle) * 0.35, 0.42, cos($angle) * 0.35));
						$zo->setRotation(rad2deg($angle), 0);
						$st["cd"] = mt_rand(20, 60);
					}
				}elseif($zo instanceof Allay){
					$target = $this->findTarget($zo, 16, false);
					if($target !== null){
						$this->flyToward($zo, $target->getX(), $target->getY() + 1.5, $target->getZ(), 2.5);
					}
				}
				unset($st);
			}
		}
	}

	private function findTarget(Entity $zo, $radius, $survivalOnly = true){
		$best = null;
		$bestDist = $radius;
		foreach($zo->getViewers() as $p){
			if(!($p instanceof Player) or !$p->isAlive()){
				continue;
			}
			if($survivalOnly and !$p->isSurvival()){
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

	private function melee(Entity $zo, Player $target, $damage){
		$target->attack($damage, new EntityDamageByEntityEvent($zo, $target, EntityDamageEvent::CAUSE_ENTITY_ATTACK, $damage));
	}

	/** 地面追击:沿用 ifjump Y 轴判断 */
	private function chaseGround(Entity $zo, Player $target, $speed){
		$dx = $target->getX() - $zo->getX();
		$dz = $target->getZ() - $zo->getZ();
		$len = sqrt($dx * $dx + $dz * $dz);
		if($len < 0.001){
			return;
		}
		$mx = $dx / $len * $speed;
		$mz = $dz / $len * $speed;
		$pos = new Vector3($zo->getX() + $mx, floor($zo->getY()) + 1, $zo->getZ() + $mz);
		$zy = $this->AIHolder->ifjump($zo->getLevel(), $pos, true);
		if($zy === false){
			return;
		}
		$zo->setRotation($this->AIHolder->getyaw($dx, $dz), 0);
		$zo->setPosition(new Vector3($pos->x, $zy - 1, $pos->z));
	}

	private function flyToward(Entity $zo, $x, $y, $z, $stopDist){
		$dx = $x - $zo->getX();
		$dy = $y - $zo->getY();
		$dz = $z - $zo->getZ();
		$len = sqrt($dx * $dx + $dy * $dy + $dz * $dz);
		if($len <= $stopDist or $len < 0.001){
			$zo->setMotion(new Vector3(0, 0.02, 0)); //悬停
			return;
		}
		$speed = 0.35;
		$zo->setMotion(new Vector3($dx / $len * $speed, $dy / $len * $speed, $dz / $len * $speed));
		$zo->setRotation($this->AIHolder->getyaw($dx, $dz), 0);
	}

	private function tickShulker(Shulker $zo, array &$st){
		//静止附着:不移动,只发弹
		if($st["cd"] > 0){
			return;
		}
		$target = $this->findTarget($zo, 16);
		if($target === null){
			return;
		}
		$st["cd"] = 100; //约 5 秒一发
		$level = $zo->getLevel();
		$chunk = $level->getChunk(((int) floor($zo->getX())) >> 4, ((int) floor($zo->getZ())) >> 4, true);
		if($chunk === null){
			return;
		}
		$dx = $target->getX() - $zo->getX();
		$dy = ($target->getY() + 1) - ($zo->getY() + 0.5);
		$dz = $target->getZ() - $zo->getZ();
		$len = sqrt($dx * $dx + $dy * $dy + $dz * $dz);
		if($len < 0.001){
			return;
		}
		$speed = 0.3;
		$nbt = new CompoundTag("", [
			"Pos" => new ListTag("Pos", [
				new DoubleTag("", $zo->getX()),
				new DoubleTag("", $zo->getY() + 0.5),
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
		$bullet = Entity::createEntity("ShulkerBullet", $chunk, $nbt, $zo);
		if($bullet instanceof ShulkerBullet){
			$bullet->target = $target;
			$bullet->hitEffectId = Effect::SLOWNESS; //原版漂浮降级
			$bullet->hitEffectDuration = 10 * 20;
			$bullet->hitEffectAmplifier = 0;
			$bullet->spawnToAll();
		}
	}

	private function tickBullet(ShulkerBullet $zo){
		$target = $zo->target;
		if($target === null or !$target->isAlive() or $target->closed){
			return; //直飞,靠 age 自毁
		}
		//追踪:每轮把速度方向转向目标(限速 0.3)
		$dx = $target->getX() - $zo->getX();
		$dy = ($target->getY() + 1) - $zo->getY();
		$dz = $target->getZ() - $zo->getZ();
		$len = sqrt($dx * $dx + $dy * $dy + $dz * $dz);
		if($len < 0.001){
			return;
		}
		$speed = 0.3;
		$zo->setMotion(new Vector3($dx / $len * $speed, $dy / $len * $speed, $dz / $len * $speed));
	}

	private function tickBee(Bee $zo, array &$st){
		if($zo->stingTimer >= 0){
			$zo->stingTimer -= 5;
			if($zo->stingTimer < 0){
				$zo->kill(); //蜇人后死亡(原版约 60 秒)
				return;
			}
		}
		$target = $zo->angryTarget;
		if($target instanceof Player and $target->isAlive() and !$target->closed){
			if($zo->distance($target) <= 1.2){
				if($st["cd"] <= 0){
					$this->melee($zo, $target, 2);
					$target->addEffect(Effect::getEffect(Effect::POISON)->setAmplifier(0)->setDuration(10 * 20));
					$zo->angryTarget = null;
					$zo->stingTimer = 60 * 20;
					$st["cd"] = 20;
				}
			}else{
				$this->flyToward($zo, $target->getX(), $target->getY() + 1, $target->getZ(), 0.8);
			}
			return;
		}
		//平时:花丛附近游荡(简化为随机飞行点)
		if($st["cd"] <= 0){
			$st["cd"] = mt_rand(40, 100);
			$st["flyX"] = $zo->getX() + mt_rand(-6, 6);
			$st["flyY"] = $zo->getY() + mt_rand(-1, 2);
			$st["flyZ"] = $zo->getZ() + mt_rand(-6, 6);
		}
		if(isset($st["flyX"])){
			$this->flyToward($zo, $st["flyX"], $st["flyY"], $st["flyZ"], 0.5);
		}
	}

	private function tickGoat(Goat $zo, array &$st){
		$target = $this->findTarget($zo, 12);
		if($target === null or $st["cd"] > 0){
			return; //平时 CowAI 漫游
		}
		//冲撞:朝玩家加速,接触伤害+击退
		$dist = $zo->distance($target);
		if($dist <= 1.5){
			$this->melee($zo, $target, 2);
			$dx = $target->getX() - $zo->getX();
			$dz = $target->getZ() - $zo->getZ();
			$len = sqrt($dx * $dx + $dz * $dz);
			if($len > 0.001){
				$target->knockBack($zo, 0, $dx / $len * 0.9, $dz / $len * 0.9);
			}
			$st["cd"] = 200; //冲撞冷却约 10 秒
		}else{
			$this->chaseGround($zo, $target, 0.7);
		}
	}

	private function tickPolarBear(PolarBear $zo, array &$st){
		$target = $this->findTarget($zo, 4);
		if($target === null){
			return; //中立:CowAI 漫游
		}
		if($zo->distance($target) <= 2){
			if($st["cd"] <= 0){
				$this->melee($zo, $target, 6);
				$st["cd"] = 20;
			}
		}else{
			$this->chaseGround($zo, $target, 0.45);
		}
	}

	private function tickEndermite(Endermite $zo, array &$st){
		$target = $this->findTarget($zo, 16);
		if($target === null){
			return;
		}
		if($zo->distance($target) <= 1.2){
			if($st["cd"] <= 0){
				$this->melee($zo, $target, 2);
				$st["cd"] = 20;
			}
		}else{
			$this->chaseGround($zo, $target, 0.5);
		}
	}
}
