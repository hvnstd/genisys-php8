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

namespace pocketmine\block;

use pocketmine\item\Item;
use pocketmine\item\Tool;

class GoldOre extends Solid{

	protected $id = self::GOLD_ORE;

	public function __construct($meta = 0){
		$this->meta = $meta; //meta1 深层矿石载体,见 BlockCarrier
	}

	public function getName() : string{
		return BlockCarrier::displayName($this->id, $this->meta) ?? "Gold Ore";
	}

	public function getHardness() {
		return BlockCarrier::hardness($this->id, $this->meta) ?? 3;
	}

	public function getToolType(){
		return Tool::TYPE_PICKAXE;
	}

	public function getDrops(Item $item) : array {
		if($item->isPickaxe() >= 4 and BlockCarrier::isCarrier($this->id, $this->meta)
			and $item->getEnchantmentLevel(\pocketmine\item\enchantment\Enchantment::TYPE_MINING_SILK_TOUCH) === 0){
			return BlockCarrier::carrierDrops($this) ?? [[Item::GOLD_ORE, $this->meta, 1]]; //载体矿石掉粗矿
		}
		if($item->isPickaxe() >= 4){
			return [
				[Item::GOLD_ORE, $this->meta, 1],
			];
		}else{
			return [];
		}
	}
}