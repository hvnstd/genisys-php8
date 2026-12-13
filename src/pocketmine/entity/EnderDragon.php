<?php

namespace pocketmine\entity;

use pocketmine\block\Block;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\level\generator\End;
use pocketmine\level\Level;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\DoubleTag;
use pocketmine\nbt\tag\FloatTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;

/**
 * 简化末影龙:PE 端借恶魂模型(NETWORK_ID 41)放大+改名,Java 端经
 * CLASS_MAP 显示真龙。血量/伤害服务端权威(200 血)。
 * 三态 AI(自带 onUpdate,不依赖 ai.enable):
 *  - circling:绕岛心盘旋(r=42,y≈92),有水晶时回血
 *  - diving:周期性俯冲向最近玩家,接触造成伤害
 *  - perching:血量<50% 且俯冲后偶尔栖息出口传送门上方回血,近战可打
 * 死亡:经验 12000 分批掉落、龙蛋生成于出口传送门中心柱顶、广播。
 * 移动直接 setPositionAndRotation 穿墙(简化,不做碰撞)。
 */
class EnderDragon extends Monster{
	const NETWORK_ID = 41; //借恶魂

	public $width = 8;
	public $length = 8;
	public $height = 4;
	public $dropExp = [0, 0]; //经验在 onDeath 分批掉,避免单个巨型经验球

	protected $gravity = 0;
	protected $drag = 0;

	private $state = "circling";
	private $stateTicks = 0;
	private $angle = 0.0;
	private $target = null; //Vector3 俯冲目标点
	private $attackCd = 0;

	public function getName() : string{
		return "Ender Dragon";
	}

	public function initEntity(){
		$this->setMaxHealth(200);
		$this->setNameTag("Ender Dragon");
		$this->setNameTagVisible(true);
		parent::initEntity();
		if($this->getHealth() > 200){
			$this->setHealth(200);
		}
	}

	public function spawnTo(Player $player){
		$pk = new AddEntityPacket();
		$pk->eid = $this->getId();
		$pk->type = self::NETWORK_ID;
		$pk->x = $this->x;
		$pk->y = $this->y;
		$pk->z = $this->z;
		$pk->speedX = $this->motionX;
		$pk->speedY = $this->motionY;
		$pk->speedZ = $this->motionZ;
		$pk->yaw = $this->yaw;
		$pk->pitch = $this->pitch;
		$pk->metadata = $this->dataProperties;
		$player->dataPacket($pk);
		parent::spawnTo($player);
	}

	public function attack($damage, EntityDamageEvent $source){
		if($source->getCause() === EntityDamageEvent::CAUSE_FALL
			or $source->getCause() === EntityDamageEvent::CAUSE_SUFFOCATION){
			$source->setCancelled();
			return;
		}
		parent::attack($damage, $source);
	}

	public function onUpdate($currentTick){
		if($this->closed or !$this->isAlive()){
			return parent::onUpdate($currentTick);
		}
		$tickDiff = $currentTick - $this->lastUpdate;
		if($tickDiff <= 0){
			return true;
		}
		$this->lastUpdate = $currentTick;
		$this->stateTicks += $tickDiff;
		//不走entityBaseTick(穿柱窒息),但受击冷却必须递减,否则弱攻击永久免疫
		if($this->attackTime > 0){
			$this->attackTime -= $tickDiff;
		}
		if($this->noDamageTicks > 0){
			$this->noDamageTicks = max(0, $this->noDamageTicks - $tickDiff);
		}
		if($this->attackCd > 0){
			$this->attackCd -= $tickDiff;
		}

		//水晶回血:每秒每颗 +1(上限 200)
		if($currentTick % 20 === 0 and $this->getHealth() < 200){
			$crystals = 0;
			foreach($this->level->getEntities() as $e){
				if($e instanceof EndCrystal and $e->isAlive()){
					++$crystals;
				}
			}
			if($crystals > 0){
				$this->setHealth(min(200, $this->getHealth() + $crystals));
			}
		}

		$player = $this->nearestPlayer();
		$dest = null;
		$speed = 0.55; //格/tick
		switch($this->state){
			case "circling":
				$this->angle += 0.012 * $tickDiff;
				$dest = new Vector3(cos($this->angle) * 42, 92, sin($this->angle) * 42);
				if($player !== null and $this->stateTicks > 200){
					$this->state = "diving";
					$this->stateTicks = 0;
					$this->target = new Vector3($player->x, $player->y + 1, $player->z);
				}
				break;
			case "diving":
				$dest = $this->target;
				$speed = 0.9;
				if($dest === null or $this->distance($dest) < 4 or $this->stateTicks > 160){
					if($this->getHealth() < 100 and mt_rand(0, 1) === 0){
						$this->state = "perching";
					}else{
						$this->state = "circling";
						$this->angle = atan2($this->z, $this->x);
					}
					$this->stateTicks = 0;
				}
				break;
			case "perching":
				$dest = new Vector3(End::EXIT_X + 0.5, End::EXIT_Y + 5, End::EXIT_Z + 0.5);
				$speed = 0.7;
				if($this->distance($dest) < 2 and $currentTick % 20 === 0){
					$this->setHealth(min(200, $this->getHealth() + 2));
				}
				if($this->stateTicks > 300){
					$this->state = "circling";
					$this->stateTicks = 0;
					$this->angle = atan2($this->z, $this->x);
				}
				break;
		}

		if($dest !== null){
			$dx = $dest->x - $this->x;
			$dy = $dest->y - $this->y;
			$dz = $dest->z - $this->z;
			$dist = sqrt($dx * $dx + $dy * $dy + $dz * $dz);
			if($dist > 0.01){
				$step = min($speed * $tickDiff, $dist);
				$nx = $this->x + $dx / $dist * $step;
				$ny = $this->y + $dy / $dist * $step;
				$nz = $this->z + $dz / $dist * $step;
				$yaw = -atan2($dx, $dz) * 180 / M_PI;
				$this->setPositionAndRotation(new Vector3($nx, $ny, $nz), $yaw, 0);
			}
		}
		$this->updateMovement();

		//接触伤害(PE 玩家;Java 玩家在 JavaSession::tickMonsterAI)
		if($this->attackCd <= 0){
			foreach($this->level->getPlayers() as $p){
				if($p->isAlive() and $p->distance($this) < 5){
					$p->attack(10, new EntityDamageByEntityEvent($this, $p, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 10));
					$this->attackCd = 20;
					break;
				}
			}
		}
		return true;
	}

	private function nearestPlayer(){
		$best = null;
		$bestDist = PHP_FLOAT_MAX;
		foreach($this->level->getPlayers() as $p){
			if(!$p->isAlive()){
				continue;
			}
			$d = $p->distanceSquared($this);
			if($d < $bestDist){
				$bestDist = $d;
				$best = $p;
			}
		}
		return $best;
	}

	public function kill(){
		if(!$this->isAlive()){
			return; //幂等:防经验/龙蛋重复发放
		}
		$level = $this->getLevel();
		parent::kill();
		//经验 12000 分 12 批
		if($level->getServer()->expEnabled){
			for($i = 0; $i < 12; ++$i){
				$level->spawnXPOrb(new Vector3($this->x + mt_rand(-3, 3), $this->y, $this->z + mt_rand(-3, 3)), 1000);
			}
		}
		//龙蛋:出口传送门中心柱顶,载体末地石121:1(集成裁决,替黑曜石占位)
		$level->setBlock(new Vector3(End::EXIT_X, End::EXIT_Y + 4, End::EXIT_Z), Block::get(Block::END_STONE, 1), false, true);
		$level->getServer()->broadcastMessage("§5末影龙已被击败!龙蛋出现在出口传送门上方。");
	}

	public function getDrops(){
		return [];
	}

	/**
	 * 玩家进入末地时确保战斗存在:无龙且未击败过则生成龙+水晶。
	 * 击败状态以出口柱顶龙蛋载体(121:1,兼容旧黑曜石占位)为标记,
	 * 避免重启后重复刷龙;想重打需手动清掉该方块。
	 */
	/** 龙是否已被击败(出口柱顶龙蛋载体/旧黑曜石标记);出口门激活门控用 */
	public static function isDefeated(Level $level) : bool{
		$id = $level->getBlockIdAt(End::EXIT_X, End::EXIT_Y + 4, End::EXIT_Z);
		if($id === Block::OBSIDIAN){
			return true;
		}
		return $id === Block::END_STONE and $level->getBlockDataAt(End::EXIT_X, End::EXIT_Y + 4, End::EXIT_Z) === 1;
	}

	public static function ensureFight(Level $level){
		foreach($level->getEntities() as $e){
			if($e instanceof self and $e->isAlive()){
				return;
			}
		}
		if(self::isDefeated($level)){
			return; //已击败
		}
		$chunk = $level->getChunk(0, 0);
		if($chunk === null){
			$level->loadChunk(0, 0, true);
			$chunk = $level->getChunk(0, 0);
			if($chunk === null){
				return;
			}
		}
		$dragon = Entity::createEntity("EnderDragon", $chunk, self::nbt(0.5, 92, 0.5));
		if($dragon !== null){
			$dragon->spawnToAll();
		}
		foreach(End::PILLARS as $pillar){
			[$px, $pz, $top] = $pillar;
			$c = $level->getChunk($px >> 4, $pz >> 4);
			if($c === null){
				$level->loadChunk($px >> 4, $pz >> 4, true);
				$c = $level->getChunk($px >> 4, $pz >> 4);
			}
			if($c === null){
				continue;
			}
			$crystal = Entity::createEntity("EndCrystal", $c, self::nbt($px + 0.5, $top + 1, $pz + 0.5));
			if($crystal !== null){
				$crystal->spawnToAll();
			}
		}
	}

	private static function nbt($x, $y, $z) : CompoundTag{
		return new CompoundTag("", [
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
	}
}
