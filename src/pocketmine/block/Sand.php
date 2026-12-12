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


use pocketmine\item\Tool;

class Sand extends Fallable{

	protected $id = self::SAND;

	public function __construct($meta = 0){
		$this->meta = $meta;
	}

	public function getHardness() {
		return 0.5;
	}

	public function getToolType(){
		return Tool::TYPE_SHOVEL;
	}

	public function getName() : string{
		$carrier = BlockCarrier::displayName($this->id, $this->meta);
		if($carrier !== null){
			return $carrier; //meta 2 为黑色混凝土粉末载体
		}
		if($this->meta === 0x01){
			return "Red Sand";
		}

		return "Sand";
	}

	public function onUpdate($type){
		//混凝土粉末载体遇水先硬化,不再走下落逻辑
		if(BlockCarrier::tryHarden($this)){
			return;
		}
		parent::onUpdate($type);
	}
}
