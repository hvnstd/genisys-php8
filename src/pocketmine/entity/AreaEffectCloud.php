<?php

namespace pocketmine\entity;

use pocketmine\item\Potion;
use pocketmine\level\particle\SpellParticle;
use pocketmine\nbt\tag\ShortTag;
use pocketmine\Player;

/**
 * 滞留药水区域云(1.9+)。PE 0.14 无此实体:PE 端不生成实体,只发粒子;
 * Java 端经 JavaEntityMap 类键映射 area_effect_cloud 真身。
 * 简化:半径固定 3 格、持续 30 秒、每秒给范围内生物刷效果(时长取药水表 1/4)。
 */
class AreaEffectCloud extends Entity{
	const NETWORK_ID = 95; //PE 无对应,spawnTo 对 PE 玩家直接跳过

	public $width = 6.0;
	public $length = 6.0;
	public $height = 0.5;

	protected $gravity = 0;
	protected $drag = 0;

	public function initEntity(){
		parent::initEntity();
		if(!isset($this->namedtag->PotionId)){
			$this->namedtag->PotionId = new ShortTag("PotionId", Potion::AWKWARD);
		}
		$this->setDataFlag(self::DATA_FLAGS, self::DATA_FLAG_INVISIBLE, true);
	}

	public function getPotionId() : int{
		return (int) $this->namedtag["PotionId"];
	}

	public function onUpdate($currentTick){
		if($this->closed){
			return false;
		}
		$tickDiff = $currentTick - $this->lastUpdate;
		$this->lastUpdate = $currentTick;
		$hasUpdate = $this->entityBaseTick($tickDiff);
		$this->age += $tickDiff;

		if($this->age > 600){ //30 秒
			$this->kill();
			$this->close();
			return true;
		}

		if(($this->age % 20) === 0){
			$spec = Potion::effectForMeta($this->getPotionId());
			$color = Potion::getColor($this->getPotionId());
			$this->getLevel()->addParticle(new SpellParticle($this, $color[0], $color[1], $color[2]));
			if($spec !== null){
				foreach($this->getLevel()->getEntities() as $e){
					if($e instanceof Living and $e->isAlive() and $e->distance($this) <= 3.0){
						$duration = max(20, (int)($spec[2] / 4));
						$e->addEffect(Effect::getEffect($spec[0])->setAmplifier($spec[1])->setDuration($duration));
					}
				}
			}
		}
		return $hasUpdate;
	}

	public function spawnTo(Player $player){
		//PE 客户端无区域云实体,不发包(粒子由 onUpdate 发);Java 同步走 JavaInterface
		if(!isset($this->hasSpawned[$player->getLoaderId()])){
			$this->hasSpawned[$player->getLoaderId()] = $player;
		}
	}
}
