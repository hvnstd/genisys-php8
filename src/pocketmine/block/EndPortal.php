<?php

namespace pocketmine\block;

use pocketmine\item\Item;

/**
 * 末地传送门方块(119)。PE 0.14 客户端原生认识此 id(与 Java 同号),
 * 此前服务端未注册。站进去由 Player/JavaSession 的传送逻辑处理:
 * 主世界 -> 末地出生台,末地出口 -> 主世界出生点。
 */
class EndPortal extends Transparent{

	protected $id = self::END_PORTAL;

	public function __construct($meta = 0){
		$this->meta = $meta;
	}

	public function getName() : string{
		return "End Portal";
	}

	public function getHardness(){
		return -1;
	}

	public function getResistance(){
		return 18000000;
	}

	public function isBreakable(Item $item){
		return false;
	}

	public function canPassThrough(){
		return true;
	}

	public function hasEntityCollision(){
		return true;
	}

	public function getLightLevel(){
		return 15;
	}

	public function getDrops(Item $item) : array{
		return [];
	}
}
