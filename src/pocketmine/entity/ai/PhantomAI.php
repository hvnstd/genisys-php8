<?php

namespace pocketmine\entity\ai;

use pocketmine\entity\Phantom;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\math\Vector3;
use pocketmine\Player;
use pocketmine\scheduler\CallbackTask;

/**
 * 幻翼 AI:目标头顶约 12 格盘旋,周期性俯冲到目标位置造成近战伤害,
 * 俯冲后爬升回盘旋高度。白天(且不在水中)燃烧。
 * 状态存 AIHolder->Phantom[eid]:phase(circle/dive/climb) timer yaw pitch。
 */
class PhantomAI{

	private $AIHolder;
	public $hatred_r = 32;

	public function __construct(AIHolder $AIHolder){
		$this->AIHolder = $AIHolder;
		if($this->AIHolder->getServer()->aiConfig["phantom"] ?? true){
			$this->AIHolder->getServer()->getScheduler()->scheduleRepeatingTask(new CallbackTask([
				$this,
				"PhantomTick"
			]), 5);
		}
	}

	public function PhantomTick(){
		foreach($this->AIHolder->getServer()->getLevels() as $level){
			foreach($level->getEntitiesByClasses([Phantom::class]) as $zo){
				if(!($zo instanceof Phantom) or !$zo->isAlive()){
					continue;
				}
				if(!$this->AIHolder->willMove($zo)){
					continue;
				}
				if(!isset($this->AIHolder->Phantom[$zo->getId()])){
					$this->AIHolder->Phantom[$zo->getId()] = [
						'yaw' => $zo->yaw, 'pitch' => 0,
						'phase' => 'circle', 'timer' => mt_rand(40, 100),
						'angle' => mt_rand(0, 359),
					];
				}
				$st = &$this->AIHolder->Phantom[$zo->getId()];

				//白天燃烧(原版)
				$time = $level->getTime() % 24000;
				if($time < 12000 and !$zo->isInsideOfWater() and $zo->fireTicks <= 0){
					$zo->setOnFire(8);
				}

				$target = $this->findTarget($zo);
				if($target === null){
					//无目标:原地缓慢盘旋上升
					$st['angle'] = ($st['angle'] + 10) % 360;
					$zo->setPosition(new Vector3(
						$zo->getX() + cos(deg2rad($st['angle'])) * 0.6,
						min(120, $zo->getY() + 0.2),
						$zo->getZ() + sin(deg2rad($st['angle'])) * 0.6
					));
					continue;
				}

				$dx = $target->getX() - $zo->getX();
				$dz = $target->getZ() - $zo->getZ();
				$st['yaw'] = $this->AIHolder->getyaw($dx, $dz);
				$dist = $zo->distance($target);
				$st['timer'] -= 5;

				switch($st['phase']){
					case 'circle':
						//绕目标盘旋,保持约 10 格水平距离、目标上方约 12 格
						$st['angle'] = ($st['angle'] + 15) % 360;
						$tx = $target->getX() + cos(deg2rad($st['angle'])) * 10;
						$tz = $target->getZ() + sin(deg2rad($st['angle'])) * 10;
						$ty = min(120, $target->getY() + 12);
						$this->moveToward($zo, $tx, $ty, $tz, 0.9);
						$st['pitch'] = 0;
						if($st['timer'] <= 0){
							$st['phase'] = 'dive';
							$st['timer'] = 60;
						}
						break;
					case 'dive':
						$this->moveToward($zo, $target->getX(), $target->getY() + 1, $target->getZ(), 1.6);
						$st['pitch'] = 30;
						if($dist < 2.0){
							$ev = new EntityDamageByEntityEvent($zo, $target, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 6);
							$target->attack($ev->getFinalDamage(), $ev);
							$st['phase'] = 'climb';
							$st['timer'] = 40;
						}elseif($st['timer'] <= 0){
							$st['phase'] = 'climb';
							$st['timer'] = 40;
						}
						break;
					case 'climb':
						$this->moveToward($zo, $zo->getX() + $dx * 0.1, min(120, $target->getY() + 14), $zo->getZ() + $dz * 0.1, 1.0);
						$st['pitch'] = -20;
						if($st['timer'] <= 0 or $zo->getY() >= $target->getY() + 11){
							$st['phase'] = 'circle';
							$st['timer'] = mt_rand(60, 140);
						}
						break;
				}
			}
		}
	}

	private function moveToward(Phantom $zo, $tx, $ty, $tz, $step){
		$dx = $tx - $zo->getX();
		$dy = $ty - $zo->getY();
		$dz = $tz - $zo->getZ();
		$len = sqrt($dx * $dx + $dy * $dy + $dz * $dz);
		if($len < 0.001){
			return;
		}
		$s = min($step, $len);
		$zo->setPosition(new Vector3(
			$zo->getX() + $dx / $len * $s,
			$zo->getY() + $dy / $len * $s,
			$zo->getZ() + $dz / $len * $s
		));
	}

	private function findTarget(Phantom $zo){
		$best = null;
		$bestDist = $this->hatred_r;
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
}
