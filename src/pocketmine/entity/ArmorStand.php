<?php

namespace pocketmine\entity;

use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\item\Item as ItemItem;
use pocketmine\level\format\FullChunk;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;

/**
 * 盔甲架:PE 0.14 无模型,借铁傀儡(20)显示,Java 真身 armor_stand。
 * 装备存 NBT:Helmet/Chestplate/Leggings/Boots/Hand 各 [id,damage] 两 IntTag
 * (如 HelmetId/HelmetDamage)。右键装备手持盔甲/取下,攻击打碎掉落全部。
 */
class ArmorStand extends Living{

	const NETWORK_ID = 20;

	public $width = 0.5;
	public $length = 0.5;
	public $height = 1.975;
	protected $gravity = 0.04;

	const SLOTS = ["Helmet", "Chestplate", "Leggings", "Boots", "Hand"];

	public function __construct(FullChunk $chunk, CompoundTag $nbt){
		foreach(self::SLOTS as $slot){
			if(!isset($nbt->{$slot . "Id"})) $nbt->{$slot . "Id"} = new IntTag($slot . "Id", 0);
			if(!isset($nbt->{$slot . "Damage"})) $nbt->{$slot . "Damage"} = new IntTag($slot . "Damage", 0);
		}
		parent::__construct($chunk, $nbt);
	}

	public function getName() : string{
		return "Armor Stand";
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
		$pk->yaw = $this->yaw;
		$pk->pitch = 0;
		$pk->metadata = $this->dataProperties;
		$player->dataPacket($pk);
		parent::spawnTo($player);
	}

	private function slotForItem(int $itemId) : string{
		//按常见盔甲 id 段归类,其余放手持槽
		$helmets = [298, 302, 306, 310, 314];
		$chestplates = [299, 303, 307, 311, 315];
		$leggings = [300, 304, 308, 312, 316];
		$boots = [301, 305, 309, 313, 317];
		if(in_array($itemId, $helmets, true)) return "Helmet";
		if(in_array($itemId, $chestplates, true)) return "Chestplate";
		if(in_array($itemId, $leggings, true)) return "Leggings";
		if(in_array($itemId, $boots, true)) return "Boots";
		return "Hand";
	}

	public function interact(Player $player, ItemItem $item) : bool{
		if($item->getId() === ItemItem::AIR){
			//空手右键:取下手持槽物品
			$id = (int) $this->namedtag["HandId"];
			if($id !== 0){
				$player->getInventory()->setItemInHand(ItemItem::get($id, (int) $this->namedtag["HandDamage"], 1));
				$this->namedtag->HandId = new IntTag("HandId", 0);
				$this->namedtag->HandDamage = new IntTag("HandDamage", 0);
			}
			return true;
		}
		$slot = $this->slotForItem($item->getId());
		$oldId = (int) $this->namedtag[$slot . "Id"];
		$oldDamage = (int) $this->namedtag[$slot . "Damage"];
		$this->namedtag->{$slot . "Id"} = new IntTag($slot . "Id", $item->getId());
		$this->namedtag->{$slot . "Damage"} = new IntTag($slot . "Damage", $item->getDamage());
		if($player->isSurvival()){
			$count = $item->getCount() - 1;
			$player->getInventory()->setItemInHand($count > 0 ? ItemItem::get($item->getId(), $item->getDamage(), $count) : ItemItem::get(ItemItem::AIR, 0, 1));
		}
		if($oldId !== 0){
			$this->getLevel()->dropItem($this, ItemItem::get($oldId, $oldDamage, 1));
		}
		return true;
	}

	public function attack($damage, EntityDamageEvent $source){
		if($source->isCancelled()){
			return false;
		}
		foreach($this->getDrops() as $drop){
			$this->getLevel()->dropItem($this, $drop);
		}
		$this->close();
		return true;
	}

	public function getDrops(){
		$drops = [ItemItem::get(ItemItem::ARMOR_STAND, 0, 1)];
		foreach(self::SLOTS as $slot){
			$id = (int) $this->namedtag[$slot . "Id"];
			if($id !== 0){
				$drops[] = ItemItem::get($id, (int) $this->namedtag[$slot . "Damage"], 1);
			}
		}
		return $drops;
	}
}
