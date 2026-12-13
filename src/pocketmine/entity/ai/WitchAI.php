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

namespace pocketmine\entity\ai;

use pocketmine\entity\Effect;
use pocketmine\entity\Entity;
use pocketmine\entity\Witch;
use pocketmine\item\Potion;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\DoubleTag;
use pocketmine\nbt\tag\FloatTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\ShortTag;
use pocketmine\Player;
use pocketmine\scheduler\CallbackTask;

/**
 * 女巫 AI:与目标保持 6-10 格距离(太近后退、太远接近、适中横移),
 * 每约 3 秒投掷一瓶喷溅药水(远距离迟缓 / 高血量中毒 / 否则伤害,偶尔虚弱),
 * 着火时喝抗火药水、血量低时喝治疗药水(简化为瞬时生效+冷却)。
 * 移动沿用 AIHolder::ifjump 的 Y 轴判断,与 ZombieAI/SkeletonAI 同一套。
 */
class WitchAI{

	private $AIHolder;

	public $hatred_r = 16; //仇恨半径

	public function __construct(AIHolder $AIHolder){
		$this->AIHolder = $AIHolder;
		if($this->AIHolder->getServer()->aiConfig["witch"] ?? true){
			$this->AIHolder->getServer()->getScheduler()->scheduleRepeatingTask(new CallbackTask([
				$this,
				"WitchTick"
			]), 5);
		}
	}

	public function WitchTick(){
		foreach($this->AIHolder->getServer()->getLevels() as $level){
			foreach($level->getEntitiesByClasses([Witch::class]) as $zo){
				if(!($zo instanceof Witch) or !$zo->isAlive()){
					continue;
				}
				if(!$this->AIHolder->willMove($zo)){
					continue;
				}
				if(!isset($this->AIHolder->Witch[$zo->getId()])){
					$this->AIHolder->Witch[$zo->getId()] = [
						'yaw' => $zo->yaw,
						'pitch' => 0,
						'throwCd' => 20,
						'drinkCd' => 0,
						'strafeDir' => mt_rand(0, 1) === 0 ? 1 : -1,
						'strafeTimer' => 0,
					];
				}
				$st = &$this->AIHolder->Witch[$zo->getId()];
				if($st['throwCd'] > 0) $st['throwCd'] -= 5;
				if($st['drinkCd'] > 0) $st['drinkCd'] -= 5;

				$this->tryDrink($zo, $st);

				$target = $this->findTarget($zo);
				if($target === null){
					continue;
				}
				$dist = $zo->distance($target);

				//朝向目标(RotationTimer 按 yaw/pitch 平滑转动)
				$dx = $target->getX() - $zo->getX();
				$dz = $target->getZ() - $zo->getZ();
				$st['yaw'] = $this->AIHolder->getyaw($dx, $dz);
				$st['pitch'] = 0;

				$this->move($zo, $target, $dist, $st);

				if($st['throwCd'] <= 0 and $dist <= 12){
					$this->throwPotion($zo, $target, $dist);
					$st['throwCd'] = 60;
				}
			}
		}
	}

	private function findTarget(Witch $zo){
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

	private function move(Witch $zo, Player $target, $dist, array &$st){
		$dx = $target->getX() - $zo->getX();
		$dz = $target->getZ() - $zo->getZ();
		$len = sqrt($dx * $dx + $dz * $dz);
		if($len < 0.001){
			return;
		}
		$dx /= $len;
		$dz /= $len;

		if($dist > 10){
			$mx = $dx * 0.45;
			$mz = $dz * 0.45;
		}elseif($dist < 6){
			$mx = -$dx * 0.35;
			$mz = -$dz * 0.35;
		}else{
			//横移绕圈,每约 3 秒换向
			if(++$st['strafeTimer'] >= 12){
				$st['strafeTimer'] = 0;
				if(mt_rand(0, 1) === 0){
					$st['strafeDir'] = -$st['strafeDir'];
				}
			}
			$mx = -$dz * $st['strafeDir'] * 0.25;
			$mz = $dx * $st['strafeDir'] * 0.25;
		}

		$level = $zo->getLevel();
		$pos = new Vector3($zo->getX() + $mx, floor($zo->getY()) + 1, $zo->getZ() + $mz);
		$zy = $this->AIHolder->ifjump($level, $pos, true);
		if($zy === false){
			return; //前方不可前进(墙/悬崖/岩浆)
		}
		$zo->setPosition(new Vector3($pos->x, $zy - 1, $pos->z));
	}

	private function tryDrink(Witch $zo, array &$st){
		if($st['drinkCd'] > 0){
			return;
		}
		if($zo->fireTicks > 0 and !$zo->hasEffect(Effect::FIRE_RESISTANCE)){
			$zo->addEffect(Effect::getEffect(Effect::FIRE_RESISTANCE)->setAmplifier(0)->setDuration(3 * 60 * 20));
			$zo->extinguish();
		}elseif($zo->getHealth() <= 12 and $zo->getHealth() < $zo->getMaxHealth()){
			//治疗药水 II:回 8 点(Effect::HEALING amplifier 1 = 4*2)
			$zo->addEffect(Effect::getEffect(Effect::HEALING)->setAmplifier(1)->setDuration(1));
		}else{
			return;
		}
		$st['drinkCd'] = 100;
		if($st['throwCd'] < 20){
			$st['throwCd'] = 20; //喝药期间不投掷
		}
	}

	private function throwPotion(Witch $zo, Player $target, $dist){
		//选药:远距离先迟缓,目标血量高且未中毒则中毒,偶尔虚弱,否则伤害
		if($dist >= 8 and !$target->hasEffect(Effect::SLOWNESS)){
			$potionId = Potion::SLOWNESS;
		}elseif($target->getHealth() >= 8 and !$target->hasEffect(Effect::POISON) and mt_rand(0, 3) !== 0){
			$potionId = Potion::POISON;
		}elseif(mt_rand(0, 3) === 0 and !$target->hasEffect(Effect::WEAKNESS)){
			$potionId = Potion::WEAKNESS;
		}else{
			$potionId = Potion::HARMING;
		}

		$dx = $target->getX() - $zo->getX();
		$dy = ($target->getY() + 1) - ($zo->getY() + 1.5);
		$dz = $target->getZ() - $zo->getZ();
		$horizontal = sqrt($dx * $dx + $dz * $dz);
		if($horizontal < 0.001){
			return;
		}
		$speed = 0.9;
		$motionX = $dx / $horizontal * $speed;
		$motionZ = $dz / $horizontal * $speed;
		//抛物线补偿:ThrownPotion 重力约 0.1/tick,按飞行距离抬高初速
		$motionY = $dy / $horizontal * $speed + $horizontal * 0.035;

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
				new DoubleTag("", $motionX),
				new DoubleTag("", $motionY),
				new DoubleTag("", $motionZ),
			]),
			"Rotation" => new ListTag("Rotation", [
				new FloatTag("", $zo->yaw),
				new FloatTag("", 0),
			]),
			"PotionId" => new ShortTag("PotionId", $potionId),
		]);
		$potion = Entity::createEntity("ThrownPotion", $chunk, $nbt, $zo);
		if($potion !== null){
			$potion->spawnToAll();
		}
	}
}
