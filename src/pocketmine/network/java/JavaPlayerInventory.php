<?php

/*
 * Java 玩家背包的命令面适配器:让 /give、/enchant、/clear 等按 PE
 * PlayerInventory 语义操作 Java 会话背包(内部仍是 Java slot 数组)。
 */

namespace pocketmine\network\java;

use pocketmine\item\Item;

class JavaPlayerInventory{

	/** @var JavaSession */
	private $session;

	public function __construct(JavaSession $session){
		$this->session = $session;
	}

	/** @return bool 是否成功入包(无 Java 对应物为 false) */
	public function addItem(Item $item) : bool{
		return $this->session->givePeItem($item);
	}

	public function getItemInHand() : Item{
		return $this->session->getHeldPeItem();
	}

	public function setItemInHand(Item $item){
		$this->session->setHeldPeItem($item);
	}

	/** 清空全部(含盔甲/副手槽,与 /clear 语义一致) */
	public function clearAll(){
		$this->session->clearInventory();
	}
}
