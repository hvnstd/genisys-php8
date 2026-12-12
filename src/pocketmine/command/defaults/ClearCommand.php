<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 *
 *
*/

namespace pocketmine\command\defaults;

use pocketmine\command\CommandSender;
use pocketmine\event\TranslationContainer;
use pocketmine\item\Item;
use pocketmine\Player;
use pocketmine\utils\TextFormat;

/**
 * /clear [player] [item] [data] [maxCount]
 * 无参数清自己(控制台必须给玩家);给 item 时只清该物品,maxCount>0 时最多清该数量。
 */
class ClearCommand extends VanillaCommand{

	public function __construct($name){
		parent::__construct(
			$name,
			"%pocketmine.command.clear.description",
			"%commands.clear.usage"
		);
		$this->setPermission("pocketmine.command.clear;pocketmine.command.clear.other");
	}

	public function execute(CommandSender $sender, $currentAlias, array $args){
		if(!$this->testPermission($sender)){
			return true;
		}

		$target = null;
		if(isset($args[0])){
			$target = $this->resolvePlayerTarget($sender, $args[0]); //PE 玩家或 Java 会话
			if($target === null){
				$sender->sendMessage(new TranslationContainer(TextFormat::RED . "%commands.generic.player.notFound"));
				return true;
			}
		}elseif($this->isPlayerSender($sender)){
			$target = $sender;
		}else{
			$sender->sendMessage(new TranslationContainer("commands.generic.usage", [$this->usageMessage]));
			return true;
		}

		if($target !== $sender and !$sender->hasPermission("pocketmine.command.clear.other")){
			$sender->sendMessage(new TranslationContainer(TextFormat::RED . "%commands.generic.permission"));
			return true;
		}

		if($target instanceof \pocketmine\network\java\JavaCommandSender){
			//Java 会话:走会话层 clearInventory(canonical 物品 id 过滤)
			$filterId = null;
			$data = -1;
			$maxCount = -1;
			if(isset($args[1])){
				$filter = Item::fromString($args[1]);
				if($filter->getId() === 0){
					$sender->sendMessage(new TranslationContainer(TextFormat::RED . "%commands.give.item.notFound", [$args[1]]));
					return true;
				}
				$filterId = $filter->getId();
				$data = isset($args[2]) ? (int) $args[2] : -1;
				$maxCount = isset($args[3]) ? (int) $args[3] : -1;
			}
			$removed = $target->clearInventory($filterId, $data >= 0 ? $data : null, $maxCount);
			$sender->sendMessage("Cleared " . $removed . " item(s) from " . $target->getName() . "'s inventory");
			return true;
		}

		$inventory = $target->getInventory();
		$removed = 0;

		if(isset($args[1])){
			$filter = Item::fromString($args[1]);
			if($filter->getId() === 0){
				$sender->sendMessage(new TranslationContainer(TextFormat::RED . "%commands.give.item.notFound", [$args[1]]));
				return true;
			}
			$data = isset($args[2]) ? (int) $args[2] : -1;
			$maxCount = isset($args[3]) ? (int) $args[3] : -1;
			$size = $inventory->getSize() + 4; //含盔甲栏
			for($i = 0; $i < $size; ++$i){
				$item = $inventory->getItem($i);
				if($item->getId() !== $filter->getId()){
					continue;
				}
				if($data >= 0 and $item->getDamage() !== $data){
					continue;
				}
				if($maxCount === 0){
					$removed += $item->getCount(); //maxCount=0 只计数不清除(原版语义)
					continue;
				}
				$take = $maxCount > 0 ? min($maxCount - $removed, $item->getCount()) : $item->getCount();
				if($take <= 0){
					break;
				}
				$removed += $take;
				if($take >= $item->getCount()){
					$inventory->clear($i);
				}else{
					$item->setCount($item->getCount() - $take);
					$inventory->setItem($i, $item);
				}
			}
		}else{
			$size = $inventory->getSize() + 4;
			for($i = 0; $i < $size; ++$i){
				$removed += $inventory->getItem($i)->getCount();
			}
			$inventory->clearAll();
		}

		$sender->sendMessage("Cleared " . $removed . " item(s) from " . $target->getName() . "'s inventory");
		return true;
	}
}
