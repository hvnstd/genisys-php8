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
use pocketmine\Player;

//TODO: check orientation
class Workbench extends Solid{

	/**
	 * 载体约定(回移植):meta 1 = 锻造台(smithing_table)。
	 * PE 0.14 客户端借工作台 id 58 的空闲 meta 1 渲染(工作台 meta 恒为 0,
	 * 不参与朝向);Java 端由 JavaBlockMap::META[58] 翻译成真身 smithing_table。
	 * PE 无锻造台界面,右键降级为 Smithing::tryUpgrade() 直接升级手持装备。
	 */
	const META_SMITHING_TABLE = 1;

	protected $id = self::WORKBENCH;

	public function __construct($meta = 0){
		$this->meta = $meta;
	}

	public function isSmithingTable() : bool{
		return $this->meta === self::META_SMITHING_TABLE;
	}

	public function canBeActivated() : bool {
		return true;
	}

	public function getHardness() {
		return 2.5;
	}

	public function getName() : string{
		return $this->isSmithingTable() ? "Smithing Table" : "Crafting Table";
	}

	public function getToolType(){
		return Tool::TYPE_AXE;
	}

	public function onActivate(Item $item, ?Player $player = null){
		if($player instanceof Player){
			if($this->isSmithingTable()){
				Smithing::tryUpgrade($player);
				return true;
			}
			if($player->getServer()->limitedCreative and $player->isCreative()) return true;
			$player->craftingType = 1;
		}

		return true;
	}

	public function getDrops(Item $item) : array {
		return [
			[$this->id, $this->isSmithingTable() ? self::META_SMITHING_TABLE : 0, 1],
		];
	}
}