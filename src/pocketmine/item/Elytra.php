<?php

/*
 * PocketMine-iTX Genisys
 * @author PocketMine-iTX Team & iTX Technologies LLC.
 * @link http://mcper.cn
 *
*/

namespace pocketmine\item;

/**
 * 鞘翅(canonical 1013):胸甲位穿戴,护甲值 0,耐久 432(1.19.2)。
 * PE 端替身钻石胸甲贴图+改名;滑翔物理:Java 客户端原生模拟,
 * 服务端在 JavaSession 移动校验里给滑翔豁免并扣耐久;
 * PE 客户端无滑翔,服务端按视线方向发速度包模拟(见 Player::tickElytra)。
 */
class Elytra extends Armor{

	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::ELYTRA, $meta, $count, "Elytra");
	}

	public function getArmorTier(){
		return Armor::TIER_DIAMOND; //无专属档位,仅供旧代码比较
	}

	public function getArmorType(){
		return Armor::TYPE_CHESTPLATE;
	}

	public function getMaxDurability(){
		return 432;
	}

	public function getArmorValue(){
		return 0;
	}

	public function isChestplate(){
		return true;
	}
}
