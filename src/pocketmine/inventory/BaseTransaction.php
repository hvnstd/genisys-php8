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

namespace pocketmine\inventory;

use pocketmine\item\Item;
use pocketmine\Player;

class BaseTransaction implements Transaction{
	/** @var Inventory */
	protected $inventory;
	/** @var int */
	protected $slot;
	/** @var Item */
	protected $sourceItem;
	/** @var Item */
	protected $targetItem;
	/** @var float */
	protected $creationTime;
	/** @var int */
	protected $transactionType = Transaction::TYPE_NORMAL;
	/** @var int */
	protected $failures = 0;
	/** @var bool */
	protected $wasSuccessful = false;
	/** @var string */
	protected $achievements = [];

	/**
	 * @param Inventory $inventory
	 * @param int       $slot
	 * @param Item      $sourceItem Item currently in the slot on the server side
	 * @param Item      $targetItem Item the client wants the slot to contain
	 * @param string[]  $achievements
	 * @param int       $transactionType
	 */
	public function __construct($inventory, $slot, Item $sourceItem, Item $targetItem, $achievements = [], $transactionType = Transaction::TYPE_NORMAL){
		$this->inventory = $inventory;
		$this->slot = (int) $slot;
		$this->sourceItem = clone $sourceItem;
		$this->targetItem = clone $targetItem;
		$this->creationTime = microtime(true);
		$this->transactionType = $transactionType;
		$this->achievements = $achievements;
	}

	public function getCreationTime(){
		return $this->creationTime;
	}

	public function getInventory(){
		return $this->inventory;
	}

	public function getSlot(){
		return $this->slot;
	}

	public function getSourceItem(){
		return clone $this->sourceItem;
	}

	public function setSourceItem(Item $item){
		$this->sourceItem = clone $item;
	}

	public function getTargetItem(){
		return clone $this->targetItem;
	}

	public function setTargetItem(Item $item){
		$this->targetItem = clone $item;
	}

	public function getFailures(){
		return $this->failures;
	}

	public function addFailure(){
		$this->failures++;
	}

	public function succeeded(){
		return $this->wasSuccessful;
	}

	public function setSuccess($value = true){
		$this->wasSuccessful = $value;
	}

	public function getTransactionType(){
		return $this->transactionType;
	}
	
	public function getAchievements(){
		return $this->achievements;
	}
	
	public function hasAchievements(){
		return count($this->achievements) !== 0;
	}
	
	public function addAchievement(string $achievementName){
		$this->achievements[] = $achievementName;
	}

	/**
	 * @param Player $source
	 *
	 * Sends a slot update to inventory viewers
	 * For successful transactions, update non-source viewers (source does not need updating)
	 * For failed transactions, update the source (non-source viewers will see nothing anyway)
	 */
	public function sendSlotUpdate(Player $source){
		$targets = [];
		if($this->wasSuccessful){
			$targets = $this->getInventory()->getViewers();
			unset($targets[spl_object_id($source)]);
		}else{
			$targets = [$source];
		}
		$this->inventory->sendSlot($this->slot, $targets);
	}

	/**
	 * Returns the change in inventory resulting from this transaction
	 * @return Item[
	 *				"in" => items added to the inventory
	 *				"out" => items removed from the inventory
	 * ]
	 */
	public function getSource(){
		$sourceItem = clone $this->sourceItem;

		if($sourceItem->deepEquals($this->targetItem, true, true, true)){
			//This should never happen, somehow a change happened where nothing changed
			return null;

		}elseif($sourceItem->deepEquals($this->targetItem)){ //Same item, change of count
			$item = clone $sourceItem;
			$countDiff = $this->targetItem->getCount() - $sourceItem->getCount();
			$item->setCount(abs($countDiff));

			if($countDiff < 0){	//Count decreased
				return ["in" => null,
						"out" => $item];
			}elseif($countDiff > 0){ //Count increased
				return [
						"in" => $item,
						"out" => null];
			}else{
				//Should be impossible (identical items and no count change)
				//This should be caught by the first condition even if it was possible
				return null;
			}
		}elseif($sourceItem->getId() !== Item::AIR and $this->targetItem->getId() === Item::AIR){
			//Slot emptied (item removed)
			return ["in" => null,
					"out" => clone $sourceItem];

		}elseif($sourceItem->getId() === Item::AIR and $this->targetItem->getId() !== Item::AIR){
			//Slot filled (item added)
			return ["in" => $this->getTargetItem(),
					"out" => null];

		}else{
			//Some other slot change - an item swap (tool damage changes will be ignored as they are processed server-side before any change is sent by the client
			return ["in" => $this->getTargetItem(),
					"out" => clone $sourceItem];
		}
	}

	/**
	 * @param Player $source
	 * @return bool
	 *
	 * Handles a single-slot transaction. A lone slot change cannot be
	 * balanced on its own (there is no floating/cursor inventory in this
	 * codebase), so anything other than a no-change is refused here;
	 * multi-slot moves must go through SimpleTransactionGroup, which
	 * verifies that items taken out exactly match items put in.
	 * Refusing is deliberate: executing an unbalanced change would let
	 * a client create or destroy items at will.
	 */
	public function execute(Player $source): bool{
		if(!$this->getInventory()->processSlotChange($this)){
			//The inventory handled this slot change itself
			return true;
		}

		//The claimed source must still be what the server has in the slot
		$currentItem = $this->getInventory()->getItem($this->slot);
		if($currentItem->getId() !== $this->sourceItem->getId() or $currentItem->getDamage() !== $this->sourceItem->getDamage() or $currentItem->getCount() !== $this->sourceItem->getCount() or !$currentItem->deepEquals($this->sourceItem)){
			return false;
		}

		if($this->targetItem->getId() === $this->sourceItem->getId() and $this->targetItem->getDamage() === $this->sourceItem->getDamage() and $this->targetItem->getCount() === $this->sourceItem->getCount() and $this->targetItem->deepEquals($this->sourceItem)){
			foreach($this->achievements as $achievement){
				$source->awardAchievement($achievement);
			}
			$this->wasSuccessful = true;
			return true;
		}

		return false;
	}
}
