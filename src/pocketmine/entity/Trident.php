<?php
namespace pocketmine\entity;

use pocketmine\item\Item;
use pocketmine\level\format\FullChunk;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;

/*
 * 投掷三叉戟(回移植)。PE 端借箭模型(NETWORK_ID 80),Java 端经
 * JavaEntityMap::CLASS_MAP 显示真身 trident。投掷伤害 8(速度 2.5 x 3.2)。
 * 忠诚回收简化:命中实体/方块后自动回投掷者背包(Java 投掷走回调),
 * 不要求忠诚附魔、不做飞回动画;激流/引雷/穿刺未实现。
 */
class Trident extends Projectile{
	const NETWORK_ID = 80; //借箭模型

	public $width = 0.5;
	public $length = 0.5;
	public $height = 0.5;

	protected $gravity = 0.05;
	protected $drag = 0.01;
	protected $damage = 3.2;

	/** @var Item|null 投掷的原物品(保留耐久/NBT 回收) */
	public $sourceItem = null;
	/** @var callable|null Java 投掷者回收回调 function(Item $item) */
	public $returnCallback = null;
	private $returned = false;

	public function __construct(FullChunk $chunk, CompoundTag $nbt, ?Entity $shootingEntity = null){
		parent::__construct($chunk, $nbt, $shootingEntity);
	}

	protected function onProjectileHitEntity(){
		$this->returnToShooter();
	}

	public function onUpdate($currentTick){
		if($this->hadCollision and !$this->returned){
			$this->returnToShooter();
			$this->kill();
			return false;
		}
		if($this->age > 1200 and !$this->returned){
			$this->returnToShooter();
			$this->kill();
			return false;
		}
		return parent::onUpdate($currentTick);
	}

	private function returnToShooter(){
		if($this->returned){
			return;
		}
		$this->returned = true;
		$item = $this->sourceItem ?? Item::get(Item::TRIDENT, 0, 1);
		if($this->returnCallback !== null){
			call_user_func($this->returnCallback, $item);
			return;
		}
		if($this->shootingEntity instanceof Player and $this->shootingEntity->isOnline()){
			$left = $this->shootingEntity->getInventory()->addItem($item);
			foreach($left as $drop){
				$this->level->dropItem($this, $drop);
			}
		}elseif($this->level !== null){
			$this->level->dropItem($this, $item);
		}
	}

	public function spawnTo(Player $player){
		$pk = new AddEntityPacket();
		$pk->type = self::NETWORK_ID;
		$pk->eid = $this->getId();
		$pk->x = $this->x;
		$pk->y = $this->y;
		$pk->z = $this->z;
		$pk->speedX = $this->motionX;
		$pk->speedY = $this->motionY;
		$pk->speedZ = $this->motionZ;
		$pk->metadata = $this->dataProperties;
		$player->dataPacket($pk);
		parent::spawnTo($player);
	}
}
