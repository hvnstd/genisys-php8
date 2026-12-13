<?php

namespace pocketmine\entity\ai;

use pocketmine\entity\Arrow;
use pocketmine\entity\Drowned;
use pocketmine\entity\Entity;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\DoubleTag;
use pocketmine\nbt\tag\FloatTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\Player;
use pocketmine\scheduler\CallbackTask;

/**
 * 溺尸补充 AI(ZombieAI 已驱动其陆地近战):
 * - 水中向目标游泳追击(ZombieAI 的 ifjump 不处理水)
 * - 带三叉戟的溺尸在 5-16 格距离周期性投掷(简化为箭实体,伤害走 Arrow 管线)
 */
class DrownedAI{

	private $AIHolder;
	public $hatred_r = 24;

	public function __construct(AIHolder $AIHolder){
		$this->AIHolder = $AIHolder;
		if($this->AIHolder->getServer()->aiConfig["drowned"] ?? true){
			$this->AIHolder->getServer()->getScheduler()->scheduleRepeatingTask(new CallbackTask([
				$this,
				"DrownedTick"
			]), 5);
		}
	}

	public function DrownedTick(){
		foreach($this->AIHolder->getServer()->getLevels() as $level){
			foreach($level->getEntitiesByClasses([Drowned::class]) as $zo){
				if(!($zo instanceof Drowned) or !$zo->isAlive()){
					continue;
				}
				if(!$this->AIHolder->willMove($zo)){
					continue;
				}
				if(!isset($this->AIHolder->Drowned[$zo->getId()])){
					$this->AIHolder->Drowned[$zo->getId()] = [
						'yaw' => $zo->yaw, 'pitch' => 0, 'throwCd' => 40,
					];
				}
				$st = &$this->AIHolder->Drowned[$zo->getId()];
				if($st['throwCd'] > 0) $st['throwCd'] -= 5;

				$target = $this->findTarget($zo);
				if($target === null){
					continue;
				}
				$dist = $zo->distance($target);
				$dx = $target->getX() - $zo->getX();
				$dz = $target->getZ() - $zo->getZ();
				$st['yaw'] = $this->AIHolder->getyaw($dx, $dz);

				//水中游泳追击:朝目标三维移动,不沉底
				if($zo->isInsideOfWater() and $dist > 1.6){
					$dy = ($target->getY() + 0.5) - $zo->getY();
					$len = sqrt($dx * $dx + $dy * $dy + $dz * $dz);
					if($len > 0.001){
						$step = min(0.55, $len);
						$zo->setPosition(new Vector3(
							$zo->getX() + $dx / $len * $step,
							$zo->getY() + $dy / $len * $step,
							$zo->getZ() + $dz / $len * $step
						));
					}
				}

				//三叉戟投掷(简化箭实体)
				if($zo->hasTrident() and $st['throwCd'] <= 0 and $dist >= 5 and $dist <= 16){
					$this->throwTrident($zo, $target);
					$st['throwCd'] = 60;
				}
			}
		}
	}

	private function throwTrident(Drowned $zo, Player $target){
		$dx = $target->getX() - $zo->getX();
		$dy = ($target->getY() + 1) - ($zo->getY() + 1.5);
		$dz = $target->getZ() - $zo->getZ();
		$horizontal = sqrt($dx * $dx + $dz * $dz);
		if($horizontal < 0.001){
			return;
		}
		$speed = 1.1;
		$level = $zo->getLevel();
		$chunk = $level->getChunk(((int) floor($zo->getX())) >> 4, ((int) floor($zo->getZ())) >> 4, true);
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
		$arrow = Entity::createEntity("Arrow", $chunk, $nbt, $zo, true);
		if($arrow !== null){
			$arrow->spawnToAll();
		}
	}

	private function findTarget(Drowned $zo){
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
