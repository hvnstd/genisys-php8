<?php

/*
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author iTX Technologies
 * @link https://mcper.cn
 *
 */

namespace pocketmine\inventory;

use pocketmine\tile\Hopper;

class HopperInventory extends ContainerInventory{
	public function __construct(Hopper $tile){
		parent::__construct($tile, InventoryType::get(InventoryType::HOPPER));
	}

	/** @return Hopper */
	public function getHolder(){
		return $this->holder;
	}
}
