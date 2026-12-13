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

namespace pocketmine\entity;

use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\level\format\FullChunk;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;

class Villager extends Creature implements NPC, Ageable{
	const PROFESSION_FARMER = 0;
	const PROFESSION_LIBRARIAN = 1;
	const PROFESSION_PRIEST = 2;
	const PROFESSION_BLACKSMITH = 3;
	const PROFESSION_BUTCHER = 4;
	//const PROFESSION_GENERIC = 5;

	const NETWORK_ID = 15;

	const DATA_PROFESSION_ID = 16;

	public $width = 0.6;
	public $length = 0.6;
	public $height = 1.8;

	public function getName() : string{
		return "Villager";
	}

	public function __construct(FullChunk $chunk, CompoundTag $nbt){
		if(!isset($nbt->Profession)){
			$nbt->Profession = new ByteTag("Profession", mt_rand(0, 4));
		}

		parent::__construct($chunk, $nbt);

		$this->setDataProperty(self::DATA_PROFESSION_ID, self::DATA_TYPE_BYTE, $this->getProfession());
	}

	protected function initEntity(){
		parent::initEntity();
		if(!isset($this->namedtag->Profession)){
			$this->setProfession(self::PROFESSION_FARMER);
		}
	}

	public function spawnTo(Player $player){
		$pk = new AddEntityPacket();
		$pk->eid = $this->getId();
		$pk->type = Villager::NETWORK_ID;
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
	 * Sets the villager profession
	 *
	 * @param int $profession
	 */
	public function setProfession(int $profession){
		$this->namedtag->Profession = new ByteTag("Profession", $profession);
	}

	public function getProfession() : int{
		$pro = (int) $this->namedtag["Profession"];
		return min(4, max(0, $pro));
	}

	public function isBaby(){
		return $this->getDataFlag(self::DATA_AGEABLE_FLAGS, self::DATA_FLAG_BABY);
	}

	// ---- 村民交易(状态存 namedtag 的 TradeState JSON,随实体持久化) ----

	/** @var array|null 交易状态缓存:{xp,uses,books,restockDay,restocks,lastRestock} */
	private $tradeState = null;

	private function loadTradeState() : array{
		if($this->tradeState !== null){
			return $this->tradeState;
		}
		$state = null;
		if(isset($this->namedtag->TradeState)){
			$state = json_decode((string)$this->namedtag->TradeState, true);
		}
		if(!is_array($state)){
			$state = [
				"xp" => 0,
				"uses" => [],
				//图书管理员附魔书抽定后终身不变(1 级书 / 4 级书)
				"books" => [
					VillagerTrades::randomBookEnchantment(false),
					VillagerTrades::randomBookEnchantment(true),
				],
				"restockDay" => -1,
				"restocks" => 0,
				"lastRestock" => 0,
			];
			$this->tradeState = $state;
			$this->saveTradeState();
			return $state;
		}
		$state += ["xp" => 0, "uses" => [], "books" => [], "restockDay" => -1, "restocks" => 0, "lastRestock" => 0];
		$this->tradeState = $state;
		return $state;
	}

	private function saveTradeState(){
		if($this->tradeState !== null){
			$this->namedtag->TradeState = new StringTag("TradeState", json_encode($this->tradeState));
		}
	}

	public function getTradeXp() : int{
		return (int)$this->loadTradeState()["xp"];
	}

	public function getTradeLevel() : int{
		return VillagerTrades::levelForXp($this->getTradeXp());
	}

	public function getProfessionName() : string{
		return VillagerTrades::PROFESSION_NAMES[$this->getProfession()] ?? "Villager";
	}

	/**
	 * 当前已解锁交易(按等级过滤),每条附 uses/disabled。
	 * 打开交易界面前调用,会先尝试补货。
	 */
	public function getOffers() : array{
		$this->maybeRestock();
		$state = $this->loadTradeState();
		$level = VillagerTrades::levelForXp((int)$state["xp"]);
		$offers = [];
		foreach(VillagerTrades::offersFor($this->getProfession(), $state["books"]) as $i => $offer){
			if($offer["level"] > $level){
				continue;
			}
			$offer["index"] = $i;
			$offer["uses"] = (int)($state["uses"][$i] ?? 0);
			$offer["disabled"] = $offer["uses"] >= $offer["maxUses"];
			$offers[] = $offer;
		}
		return $offers;
	}

	/**
	 * 记录一次成功交易(付款/给货由双端前端完成且已校验)。
	 * 返回 [村民经验奖励(给玩家), 是否升级];交易不可用返回 null。
	 */
	public function recordTrade(int $offerIndex) : ?array{
		$offers = $this->getOffers();
		$found = null;
		foreach($offers as $offer){
			if($offer["index"] === $offerIndex){
				$found = $offer;
				break;
			}
		}
		if($found === null or $found["disabled"]){
			return null;
		}
		$state = $this->loadTradeState();
		$oldLevel = VillagerTrades::levelForXp((int)$state["xp"]);
		$state["uses"][$offerIndex] = (int)($state["uses"][$offerIndex] ?? 0) + 1;
		$state["xp"] = (int)$state["xp"] + (int)$found["xp"];
		$this->tradeState = $state;
		$this->saveTradeState();
		$newLevel = VillagerTrades::levelForXp((int)$state["xp"]);
		//玩家经验奖励:与村民经验同量级(原版 3-6 点上下)
		return ["playerXp" => max(3, (int)$found["xp"]), "leveledUp" => $newLevel > $oldLevel, "level" => $newLevel];
	}

	/**
	 * 补货:有交易被用过时,距上次补货 >=6000 tick(5 分钟)且
	 * 当天补货 <2 次则重置 uses(原版每天最多补 2 次的简化版)。
	 */
	public function maybeRestock() : bool{
		$state = $this->loadTradeState();
		$anyUsed = false;
		foreach($state["uses"] as $u){
			if((int)$u > 0){
				$anyUsed = true;
				break;
			}
		}
		if(!$anyUsed or $this->level === null){
			return false;
		}
		$time = $this->level->getTime();
		$day = intdiv($time, 24000);
		if($day !== (int)$state["restockDay"]){
			$state["restockDay"] = $day;
			$state["restocks"] = 0;
			$this->tradeState = $state;
		}
		if((int)$state["restocks"] >= 2){
			$this->saveTradeState();
			return false;
		}
		if((int)$state["lastRestock"] <= 0){
			$state["lastRestock"] = $time; //首次交易起算冷却,防立即补货多用一次
			$this->tradeState = $state;
			$this->saveTradeState();
			return false;
		}
		if($time - (int)$state["lastRestock"] < 6000){
			$this->saveTradeState();
			return false;
		}
		$state["uses"] = [];
		$state["restocks"] = (int)$state["restocks"] + 1;
		$state["lastRestock"] = $time;
		$this->tradeState = $state;
		$this->saveTradeState();
		return true;
	}
}
