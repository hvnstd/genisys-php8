<?php

namespace pocketmine\entity;

use pocketmine\event\player\PlayerFishEvent;
use pocketmine\level\format\FullChunk;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\Player;
use pocketmine\item\Item as ItemItem;
use pocketmine\network\protocol\EntityEventPacket;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Server;
use pocketmine\item\enchantment\Enchantment;

class FishingHook extends Projectile{
	const NETWORK_ID = 77;

	public $width = 0.25;
	public $length = 0.25;
	public $height = 0.25;

	protected $gravity = 0.1;
	protected $drag = 0.05;

	public $data = 0;
	public $attractTimer = 100; //构造后按饵钓等级缩短(见 __construct)
	public $coughtTimer = 0;
	public $damageRod = false;

	public function initEntity(){
		parent::initEntity();

		if(isset($this->namedtag->Data)){
			$this->data = $this->namedtag["Data"];
		}

		// $this->setDataProperty(FallingSand::DATA_BLOCK_INFO, self::DATA_TYPE_INT, $this->getData());
	}

	public function __construct(FullChunk $chunk, CompoundTag $nbt, ?Entity $shootingEntity = null){
		parent::__construct($chunk, $nbt, $shootingEntity);
		$this->attractTimer = $this->nextAttractTimer();
	}

	/** 手持钓竿某附魔等级(海之眷顾 23/饵钓 24),无竿/无附魔为 0 */
	private function rodEnchantLevel(int $id) : int{
		if($this->shootingEntity instanceof Player){
			$rod = $this->shootingEntity->getInventory()->getItemInHand();
			if($rod !== null and $rod->getId() === ItemItem::FISHING_ROD){
				return $rod->getEnchantmentLevel($id);
			}
		}
		return 0;
	}

	/** 下次咬钩等待 tick:基础 5-25 秒,饵钓每级 -5 秒(原版),下限 1 秒 */
	private function nextAttractTimer() : int{
		$seconds = mt_rand(5, 25) - 5 * $this->rodEnchantLevel(Enchantment::TYPE_FISHING_LURE);
		return max(1, $seconds) * 20;
	}

	public function setData($id){
		$this->data = $id;
	}

	public function getData(){
		return $this->data;
	}

	public function onUpdate($currentTick){
		if($this->closed){
			return false;
		}

		$this->timings->startTiming();

		$hasUpdate = parent::onUpdate($currentTick);

		if($this->isCollidedVertically && $this->isInsideOfWater()){
			$this->motionX = 0;
			$this->motionY += 0.01;
			$this->motionZ = 0;
			$this->motionChanged = true;
			$hasUpdate = true;
		}elseif($this->isCollided && $this->keepMovement === true){
			$this->motionX = 0;
			$this->motionY = 0;
			$this->motionZ = 0;
			$this->motionChanged = true;
			$this->keepMovement = false;
			$hasUpdate = true;
		}
		if($this->attractTimer === 0 && mt_rand(0, 100) <= 30){ // chance, that a fish bites
			$this->coughtTimer = mt_rand(5, 10) * 20; // random delay to catch fish
			$this->attractTimer = $this->nextAttractTimer(); // reset timer(饵钓缩短)
			$this->attractFish();
			if($this->shootingEntity instanceof Player) $this->shootingEntity->sendTip("A fish bites!");
		}elseif($this->attractTimer > 0){
			$this->attractTimer--;
		}
		if($this->coughtTimer > 0){
			$this->coughtTimer--;
			$this->fishBites();
		}

		$this->timings->stopTiming();

		return $hasUpdate;
	}

	public function fishBites(){
		if($this->shootingEntity instanceof Player){
			$pk = new EntityEventPacket();
			$pk->eid = $this->shootingEntity->getId();//$this or $this->shootingEntity
			$pk->event = EntityEventPacket::FISH_HOOK_HOOK;
			Server::broadcastPacket($this->shootingEntity->hasSpawned, $pk);
		}
	}

	public function attractFish(){
		if($this->shootingEntity instanceof Player){
			$pk = new EntityEventPacket();
			$pk->eid = $this->shootingEntity->getId();//$this or $this->shootingEntity
			$pk->event = EntityEventPacket::FISH_HOOK_BUBBLE;
			Server::broadcastPacket($this->shootingEntity->hasSpawned, $pk);
		}
	}

	public function reelLine(){
		$this->damageRod = false;

		if($this->shootingEntity instanceof Player && $this->coughtTimer > 0){
			$item = $this->rollLoot();
			$this->getLevel()->getServer()->getPluginManager()->callEvent($ev = new PlayerFishEvent($this->shootingEntity, $item, $this));
			if(!$ev->isCancelled()){
				$this->shootingEntity->getInventory()->addItem($item);
				$this->shootingEntity->addExperience(mt_rand(1, 6));
				$this->damageRod = true;
			}
		}

		if($this->shootingEntity instanceof Player){
			$this->shootingEntity->unlinkHookFromPlayer();
		}

		if(!$this->closed){
			$this->kill();
			$this->close();
		}

		return $this->damageRod;
	}

	/**
	 * 钓鱼战利品(原版权重):鱼 85 / 宝藏 5 / 垃圾 10;
	 * 海之眷顾每级宝藏 +2.1、垃圾 -1.9、鱼 -0.15(近似原版公式)
	 */
	private function rollLoot() : ItemItem{
		$luck = $this->rodEnchantLevel(Enchantment::TYPE_FISHING_FORTUNE);
		$treasureW = 5.0 + 2.1 * $luck;
		$junkW = max(0.0, 10.0 - 1.9 * $luck);
		$fishW = max(0.0, 85.0 - 0.15 * $luck);
		$roll = mt_rand() / mt_getrandmax() * ($fishW + $treasureW + $junkW);
		if($roll < $treasureW){
			return $this->rollTreasure();
		}
		if($roll < $treasureW + $junkW){
			return $this->rollJunk();
		}
		//鱼:鳕鱼 60 / 鲑鱼 25 / 热带鱼 2 / 河豚 13(原版)
		$r = mt_rand(1, 100);
		if($r <= 60){
			return ItemItem::get(ItemItem::RAW_FISH, 0);
		}
		if($r <= 85){
			return ItemItem::get(ItemItem::RAW_FISH, 1); //鲑鱼 meta
		}
		if($r <= 87){
			return ItemItem::get(ItemItem::CLOWN_FISH, 0);
		}
		return ItemItem::get(ItemItem::PUFFER_FISH, 0);
	}

	/** 宝藏:附魔书/附魔弓/附魔钓竿/鞍/命名牌等权(命名牌 canonical 1027,集成裁决接来源) */
	private function rollTreasure() : ItemItem{
		switch(mt_rand(0, 4)){
			case 0:
				$book = ItemItem::get(ItemItem::ENCHANTED_BOOK, 0);
				$ench = $this->randomBookEnchantment();
				if($ench !== null){
					$book->addEnchantment($ench);
				}
				return $book;
			case 1:
				$bow = ItemItem::get(ItemItem::BOW, mt_rand(0, 100)); //带耐久损伤
				$this->addRandomEnchantments($bow, [Enchantment::TYPE_BOW_POWER, Enchantment::TYPE_BOW_KNOCKBACK, Enchantment::TYPE_BOW_FLAME, Enchantment::TYPE_BOW_INFINITY, Enchantment::TYPE_MINING_DURABILITY]);
				return $bow;
			case 2:
				$rod = ItemItem::get(ItemItem::FISHING_ROD, mt_rand(0, 40));
				$this->addRandomEnchantments($rod, [Enchantment::TYPE_FISHING_FORTUNE, Enchantment::TYPE_FISHING_LURE, Enchantment::TYPE_MINING_DURABILITY]);
				return $rod;
			case 3:
				return ItemItem::get(ItemItem::SADDLE, 0);
			default:
				return ItemItem::get(ItemItem::NAME_TAG, 0);
		}
	}

	/** 垃圾表(原版权重近似):睡莲叶/碗/皮革/皮革靴/腐肉/木棍/线/玻璃瓶/骨头/墨囊/绊线钩 */
	private function rollJunk() : ItemItem{
		$table = [
			[ItemItem::WATER_LILY, 0, 17], [ItemItem::BOWL, 0, 10], [ItemItem::LEATHER, 0, 10],
			[301, mt_rand(0, 50), 10], //皮革靴(带损伤)
			[ItemItem::ROTTEN_FLESH, 0, 10], [ItemItem::STICK, 0, 5], [ItemItem::STRING, 0, 5],
			[ItemItem::GLASS_BOTTLE, 0, 10], [ItemItem::BONE, 0, 10], [ItemItem::DYE, 0, 1],
			[ItemItem::TRIPWIRE_HOOK, 0, 10],
		];
		$total = 0;
		foreach($table as $row){
			$total += $row[2];
		}
		$v = mt_rand(1, $total);
		foreach($table as $row){
			$v -= $row[2];
			if($v <= 0){
				return ItemItem::get($row[0], $row[1]);
			}
		}
		return ItemItem::get(ItemItem::STICK, 0);
	}

	/** 附魔书随机一条附魔(核心 25 种,等级 1..上限,权重同附魔台) */
	private function randomBookEnchantment(){
		$ids = [];
		$total = 0;
		for($id = 0; $id <= 24; ++$id){
			$w = max(1, Enchantment::getEnchantWeight($id));
			$ids[$id] = $w;
			$total += $w;
		}
		$v = mt_rand(1, $total);
		foreach($ids as $id => $w){
			$v -= $w;
			if($v <= 0){
				$ench = Enchantment::getEnchantment($id);
				$ench->setLevel(mt_rand(1, Enchantment::getEnchantMaxLevel($id)));
				return $ench;
			}
		}
		return null;
	}

	/** 给宝藏装备加 1-2 条随机附魔 */
	private function addRandomEnchantments(ItemItem $item, array $candidateIds){
		$count = mt_rand(1, 2);
		shuffle($candidateIds);
		for($i = 0; $i < $count and $i < count($candidateIds); ++$i){
			$id = $candidateIds[$i];
			$ench = Enchantment::getEnchantment($id);
			$ench->setLevel(mt_rand(1, Enchantment::getEnchantMaxLevel($id)));
			$item->addEnchantment($ench);
		}
	}

	public function spawnTo(Player $player){
		$pk = new AddEntityPacket();
		$pk->eid = $this->getId();
		$pk->type = FishingHook::NETWORK_ID;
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
}
