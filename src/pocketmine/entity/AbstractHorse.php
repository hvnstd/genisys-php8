<?php

namespace pocketmine\entity;

use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\Item as ItemItem;
use pocketmine\level\format\FullChunk;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;

/**
 * 马类基类(马/驴/骡):PE 0.14 无马模型,借牛/猪模型(NETWORK_ID 由子类定),
 * Java 端按 CLASS_MAP 显示真身。驯服/鞍/马铠/骑乘状态存 NBT:
 * Tame(byte) Owner(string) Saddle(byte) Armor(int,物品id) Temper(int 0-100)。
 * 骑乘走 Entity::linkEntity(SetEntityLink),与船同一套。
 */
abstract class AbstractHorse extends Animal implements Tameable, Rideable{

	public $width = 1.4;
	public $length = 1.4;
	public $height = 1.6;
	public $dropExp = [1, 3];

	/** 是否可穿马铠(只有马可以,驴/骡原版不可) */
	protected function canWearArmor() : bool{
		return false;
	}

	/** 是否可挂箱子(驴/骡) */
	protected function canCarryChest() : bool{
		return false;
	}

	public function __construct(FullChunk $chunk, CompoundTag $nbt){
		if(!isset($nbt->Tame)) $nbt->Tame = new ByteTag("Tame", 0);
		if(!isset($nbt->Owner)) $nbt->Owner = new StringTag("Owner", "");
		if(!isset($nbt->Saddle)) $nbt->Saddle = new ByteTag("Saddle", 0);
		if(!isset($nbt->Armor)) $nbt->Armor = new IntTag("Armor", 0);
		if(!isset($nbt->Temper)) $nbt->Temper = new IntTag("Temper", mt_rand(0, 50));
		if(!isset($nbt->Chested)) $nbt->Chested = new ByteTag("Chested", 0);
		parent::__construct($chunk, $nbt);
	}

	public function initEntity(){
		$this->setMaxHealth(30);
		parent::initEntity();
	}

	public function isTamed() : bool{
		return (int) $this->namedtag["Tame"] === 1;
	}

	public function getOwner() : string{
		return (string) $this->namedtag["Owner"];
	}

	public function hasSaddle() : bool{
		return (int) $this->namedtag["Saddle"] === 1;
	}

	public function getArmorId() : int{
		return (int) $this->namedtag["Armor"];
	}

	public function isChested() : bool{
		return (int) $this->namedtag["Chested"] === 1;
	}

	public function spawnTo(Player $player){
		$pk = new AddEntityPacket();
		$pk->eid = $this->getId();
		$pk->type = static::NETWORK_ID;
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

	/**
	 * PE 玩家右键交互:喂食增好感/驯服尝试/装鞍/装马铠/挂箱/骑乘。
	 * 返回 true 表示已处理(不再走攻击逻辑)。
	 */
	public function interact(Player $player, ItemItem $item) : bool{
		$itemId = $item->getId();
		//喂食:苹果/胡萝卜/糖增加 Temper 并回血(原版驯服辅助)
		if($itemId === ItemItem::APPLE or $itemId === ItemItem::CARROT or $itemId === ItemItem::SUGAR){
			$temper = min(100, (int) $this->namedtag["Temper"] + 10);
			$this->namedtag->Temper = new IntTag("Temper", $temper);
			$this->feedHeal(2);
			$this->consumeHeld($player, $item);
			$player->sendMessage($this->getName() . " 好感度 " . $temper . "/100");
			return true;
		}
		if(!$this->isTamed()){
			//驯服尝试:成功率随 Temper 上升,失败涨 Temper(原版骑乘驯服的简化)
			$temper = (int) $this->namedtag["Temper"];
			if(mt_rand(1, 100) <= $temper){
				$this->namedtag->Tame = new ByteTag("Tame", 1);
				$this->namedtag->Owner = new StringTag("Owner", $player->getName());
				$player->sendMessage("§a驯服了 " . $this->getName() . "!");
			}else{
				$this->namedtag->Temper = new IntTag("Temper", min(100, $temper + 5));
				$player->sendMessage($this->getName() . " 还不信任你(好感度 " . min(100, $temper + 5) . "/100,喂苹果/胡萝卜可加速)");
			}
			return true;
		}
		if($itemId === ItemItem::SADDLE and !$this->hasSaddle()){
			$this->namedtag->Saddle = new ByteTag("Saddle", 1);
			$this->consumeHeld($player, $item);
			$player->sendMessage("§a装上鞍了,右键骑乘");
			return true;
		}
		if($itemId === ItemItem::IRON_HORSE_ARMOR and $this->canWearArmor()){
			$old = $this->getArmorId();
			$this->namedtag->Armor = new IntTag("Armor", $itemId);
			$this->consumeHeld($player, $item);
			if($old !== 0 and $player->isSurvival()){
				$this->getLevel()->dropItem($this, ItemItem::get($old, 0, 1)); //创造换铠不刷旧铠
			}
			$player->sendMessage("§a装上马铠");
			return true;
		}
		if($itemId === ItemItem::CHEST and $this->canCarryChest() and !$this->isChested()){
			$this->namedtag->Chested = new ByteTag("Chested", 1);
			$this->consumeHeld($player, $item);
			$player->sendMessage("§a挂上箱子(存储界面未实现,仅状态)");
			return true;
		}
		if($this->hasSaddle()){
			if($player->getLinkedEntity() === $this){
				$player->setLinked(0, $this);
			}else{
				$player->linkEntity($this);
			}
			return true;
		}
		$player->sendMessage("需要先装鞍才能骑乘");
		return true;
	}

	private function consumeHeld(Player $player, ItemItem $item){
		if($player->isSurvival()){
			$count = $item->getCount() - 1;
			$remain = clone $item; //保留附魔/NBT
			$remain->setCount(max(0, $count));
			$player->getInventory()->setItemInHand($count > 0 ? $remain : ItemItem::get(ItemItem::AIR, 0, 1));
		}
	}

	public function feedHeal($amount){
		$this->setHealth(min($this->getMaxHealth(), $this->getHealth() + $amount));
	}

	public function attack($damage, EntityDamageEvent $source){
		//铁马铠减伤约 20%(原版 5 点护甲的简化)
		if($this->getArmorId() === ItemItem::IRON_HORSE_ARMOR){
			$source->setDamage(0.8, 99); //写回事件modifier,结算走getFinalDamage
			$damage = $damage * 0.8;
		}
		return parent::attack($damage, $source);
	}

	public function getDrops(){
		$drops = [ItemItem::get(ItemItem::LEATHER, 0, mt_rand(0, 2))];
		if($this->hasSaddle()){
			$drops[] = ItemItem::get(ItemItem::SADDLE, 0, 1);
		}
		if($this->getArmorId() !== 0){
			$drops[] = ItemItem::get($this->getArmorId(), 0, 1);
		}
		if($this->isChested()){
			$drops[] = ItemItem::get(ItemItem::CHEST, 0, 1);
			//箱内物品随死亡掉落(Java 槽位格式存 namedtag),掉后清空防重复掉落/复制
			try{
				$raw = $this->namedtag["JavaChestItems"] ?? null;
				$data = $raw !== null ? json_decode((string)$raw, true) : null;
				if(is_array($data)){
					foreach($data as $slot){
						if(is_array($slot) and isset($slot[0], $slot[1]) and (int)$slot[1] > 0){
							$item = \pocketmine\network\java\JavaSession::javaToPeItem($slot);
							if($item->getId() !== 0 and $item->getCount() > 0){
								$drops[] = $item;
							}
						}
					}
				}
				unset($this->namedtag->JavaChestItems);
			}catch(\Throwable $e){
			}
		}
		return $drops;
	}
}
