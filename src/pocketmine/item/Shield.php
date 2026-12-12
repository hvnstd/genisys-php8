<?php
namespace pocketmine\item;

/*
 * 盾牌(回移植,1.9+ 内容)。canonical id 1012;PE 端借铁门贴图+NBT 标记
 * (Item::PE_SUBSTITUTES),Java 端真身 shield。耐久 336(原版)。
 * 格挡逻辑:Java 侧 JavaSession::damage,PE 侧 Player::attack 主手举盾。
 */
class Shield extends Tool{
	const MAX_DURABILITY = 336;
	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::SHIELD, $meta, $count, "Shield");
	}
}
