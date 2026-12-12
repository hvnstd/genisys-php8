<?php

namespace pocketmine\entity;

use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\Item as ItemItem;
use pocketmine\level\format\FullChunk;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;

/**
 * 物品展示框(实体形态):PE 0.14 原生是方块 199 + tile(block/ItemFrame),
 * 本实体供 Java 真身 item_frame 与命令生成;PE 端借画(83)显示。
 * NBT:ItemId/ItemDamage/ItemRotation(0-7)/Facing(0-3)。
 * 右键放入/旋转,攻击先掉框内物品、再掉框(原版两段)。
 */
class ItemFrame extends Hanging{

	const NETWORK_ID = 83;

	public $width = 0.5;
	public $length = 0.5;
	public $height = 0.5;
	protected $gravity = 0;

	public function __construct(FullChunk $chunk, CompoundTag $nbt){
		if(!isset($nbt->ItemId)) $nbt->ItemId = new IntTag("ItemId", 0);
		if(!isset($nbt->ItemDamage)) $nbt->ItemDamage = new IntTag("ItemDamage", 0);
		if(!isset($nbt->ItemRotation)) $nbt->ItemRotation = new ByteTag("ItemRotation", 0);
		if(!isset($nbt->Facing)) $nbt->Facing = new ByteTag("Facing", 0);
		parent::__construct($chunk, $nbt);
	}

	public function getName() : string{
		return "Item Frame";
	}

	public function initEntity(){
		$this->setMaxHealth(1);
		parent::initEntity();
	}

	public function spawnTo(Player $player){
		$pk = new AddEntityPacket();
		$pk->eid = $this->getId();
		$pk->type = self::NETWORK_ID;
		$pk->x = $this->x;
		$pk->y = $this->y;
		$pk->z = $this->z;
		$pk->speedX = 0;
		$pk->speedY = 0;
		$pk->speedZ = 0;
		$pk->yaw = ((int) $this->namedtag["Facing"]) * 90;
		$pk->pitch = 0;
		$pk->metadata = $this->dataProperties;
		$player->dataPacket($pk);
		parent::spawnTo($player);
	}

	public function interact(Player $player, ItemItem $item) : bool{
		if((int) $this->namedtag["ItemId"] === 0){
			if($item->getId() === ItemItem::AIR){
				return true;
			}
			$this->namedtag->ItemId = new IntTag("ItemId", $item->getId());
			$this->namedtag->ItemDamage = new IntTag("ItemDamage", $item->getDamage());
			if($player->isSurvival()){
				$count = $item->getCount() - 1;
				$player->getInventory()->setItemInHand($count > 0 ? ItemItem::get($item->getId(), $item->getDamage(), $count) : ItemItem::get(ItemItem::AIR, 0, 1));
			}
		}else{
			$rot = ((int) $this->namedtag["ItemRotation"] + 1) % 8;
			$this->namedtag->ItemRotation = new ByteTag("ItemRotation", $rot);
		}
		return true;
	}

	public function attack($damage, EntityDamageEvent $source){
		if($source->isCancelled()){
			return false;
		}
		$id = (int) $this->namedtag["ItemId"];
		if($id !== 0){
			$this->getLevel()->dropItem($this, ItemItem::get($id, (int) $this->namedtag["ItemDamage"], 1));
			$this->namedtag->ItemId = new IntTag("ItemId", 0);
			return true;
		}
		$this->getLevel()->dropItem($this, ItemItem::get(ItemItem::ITEM_FRAME, 0, 1));
		$this->close();
		return true;
	}

	public function getDrops(){
		$drops = [ItemItem::get(ItemItem::ITEM_FRAME, 0, 1)];
		$id = (int) $this->namedtag["ItemId"];
		if($id !== 0){
			$drops[] = ItemItem::get($id, (int) $this->namedtag["ItemDamage"], 1);
		}
		return $drops;
	}
}
