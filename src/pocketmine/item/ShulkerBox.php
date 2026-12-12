<?php

/*
 * PocketMine-iTX Genisys
 * @author PocketMine-iTX Team & iTX Technologies LLC.
 * @link http://mcper.cn
 *
*/

namespace pocketmine\item;

use pocketmine\block\Chest as BlockChest;
use pocketmine\nbt\NBT;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\tile\Chest as TileChest;

/**
 * 潜影盒(canonical 1012,meta = 颜色:0 未染色,1-16 白..黑)。
 * 放置形态借箱子方块(54)+ tile 标记 genisys_shulker=color;
 * 内容存物品 NBT 的 BlockEntityTag.Items(与 Java 原版同构),
 * 放置时灌入 tile,破坏时打包回物品,内容不掉落。
 * PE 端替身箱子贴图+改名,Java 端真身 shulker_box/*_shulker_box。
 */
class ShulkerBox extends Item{

	const COLORS = [
		0 => ["shulker_box", "Shulker Box"],
		1 => ["white_shulker_box", "White Shulker Box"],
		2 => ["orange_shulker_box", "Orange Shulker Box"],
		3 => ["magenta_shulker_box", "Magenta Shulker Box"],
		4 => ["light_blue_shulker_box", "Light Blue Shulker Box"],
		5 => ["yellow_shulker_box", "Yellow Shulker Box"],
		6 => ["lime_shulker_box", "Lime Shulker Box"],
		7 => ["pink_shulker_box", "Pink Shulker Box"],
		8 => ["gray_shulker_box", "Gray Shulker Box"],
		9 => ["light_gray_shulker_box", "Light Gray Shulker Box"],
		10 => ["cyan_shulker_box", "Cyan Shulker Box"],
		11 => ["purple_shulker_box", "Purple Shulker Box"],
		12 => ["blue_shulker_box", "Blue Shulker Box"],
		13 => ["brown_shulker_box", "Brown Shulker Box"],
		14 => ["green_shulker_box", "Green Shulker Box"],
		15 => ["red_shulker_box", "Red Shulker Box"],
		16 => ["black_shulker_box", "Black Shulker Box"],
	];

	/** tile namedtag 标记键(ByteTag = 颜色 meta) */
	const TILE_MARKER = "genisys_shulker";

	public function __construct($meta = 0, $count = 1){
		$meta = max(0, min(16, (int)$meta));
		parent::__construct(self::SHULKER_BOX, $meta, $count, self::COLORS[$meta][1]);
		$this->block = new BlockChest(0); //放置走箱子方块 place(),潜影逻辑在 Chest::place 分支
	}

	public function getMaxStackSize() : int{
		return 1;
	}

	public static function javaName(int $meta) : string{
		return self::COLORS[max(0, min(16, $meta))][0];
	}

	public static function metaFromJavaName(string $name){
		foreach(self::COLORS as $meta => $c){
			if($c[0] === $name){
				return $meta;
			}
		}
		return null;
	}

	/** tile 是否潜影盒,返回颜色 meta 或 null */
	public static function tileColor($tile){
		if($tile instanceof TileChest and isset($tile->namedtag->{self::TILE_MARKER})){
			return max(0, min(16, (int)$tile->namedtag->{self::TILE_MARKER}->getValue()));
		}
		return null;
	}

	/**
	 * 物品内容 → tile:标记颜色 + BlockEntityTag.Items 灌入 tile 背包。
	 * Items 格式与 tile 存档一致(CompoundTag: Slot/id/Count/Damage)。
	 */
	public static function applyToTile(Item $item, TileChest $tile){
		$tile->namedtag->{self::TILE_MARKER} = new ByteTag(self::TILE_MARKER, max(0, min(16, (int)$item->getDamage())));
		$data = $item->getCustomBlockData();
		if($data !== null and isset($data->Items) and $data->Items instanceof ListTag){
			foreach($data->Items as $entry){
				if(!($entry instanceof CompoundTag) or !isset($entry->Slot)){
					continue;
				}
				$slot = (int)$entry->Slot->getValue();
				if($slot < 0 or $slot >= 27){
					continue;
				}
				$tile->getRealInventory()->setItem($slot, self::itemFromEntry($entry));
			}
		}
	}

	/**
	 * tile → 潜影盒物品:内容打包进 BlockEntityTag.Items,自定义名保留。
	 * 调用方负责清空 tile 背包防内容另行掉落。
	 */
	public static function packFromTile(TileChest $tile, int $color) : Item{
		$item = Item::get(self::SHULKER_BOX, $color, 1);
		$items = [];
		foreach($tile->getRealInventory()->getContents() as $slot => $content){
			if($content === null or $content->getId() === 0 or $content->getCount() <= 0){
				continue;
			}
			$items[] = self::entryFromItem((int)$slot, $content);
		}
		if($items !== []){
			$list = new ListTag("Items", $items);
			$list->setTagType(NBT::TAG_Compound);
			$item->setCustomBlockData(new CompoundTag("BlockEntityTag", ["Items" => $list]));
		}
		if(isset($tile->namedtag->CustomName)){
			$name = (string)$tile->namedtag->CustomName->getValue();
			if($name !== ""){
				$item->setCustomName($name);
			}
		}
		return $item;
	}

	/** tile Items 条目 → Item(与 tile\Chest::getItem 同格式) */
	public static function itemFromEntry(CompoundTag $entry) : Item{
		$id = isset($entry->id) ? (int)$entry->id->getValue() : 0;
		$count = isset($entry->Count) ? (int)$entry->Count->getValue() : 1;
		$damage = isset($entry->Damage) ? (int)$entry->Damage->getValue() : 0;
		$item = Item::get($id, $damage, max(1, $count));
		if(isset($entry->tag) and $entry->tag instanceof CompoundTag){
			$item->setNamedTag($entry->tag);
		}
		return $item;
	}

	/** Item → tile Items 条目 */
	public static function entryFromItem(int $slot, Item $item) : CompoundTag{
		$entry = new CompoundTag("", [
			"Slot" => new ByteTag("Slot", $slot),
			"id" => new IntTag("id", $item->getId()),
			"Count" => new ByteTag("Count", min(127, $item->getCount())),
			"Damage" => new IntTag("Damage", (int)$item->getDamage()),
		]);
		if($item->hasCompoundTag()){
			$tag = $item->getNamedTag();
			if($tag !== null and count($tag) > 0){
				$tag = clone $tag;
				$tag->setName("tag");
				$entry->tag = $tag;
			}
		}
		return $entry;
	}
}
