<?php

/*
 * 村民交易回归:交易表完整性/等级阈值/修补书来源/条目合法性。
 * 运行: php tools-port/test-villager-trades.php(无需启动服务端)
 * Item/Enchantment/Villager 用桩类(常量从源码解析),VillagerTrades 本体真实加载。
 */

$fail = 0;
function check(string $name, bool $cond){
	global $fail;
	echo ($cond ? "PASS " : "FAIL ") . $name . "\n";
	if(!$cond){
		$fail++;
	}
}

$root = __DIR__ . "/..";

//从 Item.php 解析物品常量注入桩
$itemSrc = file_get_contents($root . "/src/pocketmine/item/Item.php");
preg_match_all('/const ([A-Z_]+) = (\d+);/', $itemSrc, $m, PREG_SET_ORDER);
$itemConsts = "";
foreach($m as $row){
	$itemConsts .= "const {$row[1]} = {$row[2]};";
}
eval("namespace pocketmine\\item; class Item{ $itemConsts
	public \$id; public \$meta; public \$count; public \$ench = null;
	public static function get(\$id, \$meta = 0, \$count = 1){ \$i = new self(); \$i->id = \$id; \$i->meta = \$meta; \$i->count = \$count; return \$i; }
	public function getName(){ return 'Item#' . \$this->id; }
	public function addEnchantment(\$e){ \$this->ench = \$e; }
}");

//从 Enchantment.php 解析 TYPE_* 注入桩
$enchSrc = file_get_contents($root . "/src/pocketmine/item/enchantment/Enchantment.php");
preg_match_all('/const (TYPE_[A-Z_]+) = (\d+);/', $enchSrc, $m2, PREG_SET_ORDER);
$enchConsts = "";
foreach($m2 as $row){
	$enchConsts .= "const {$row[1]} = {$row[2]};";
}
eval("namespace pocketmine\\item\\enchantment; class Enchantment{ $enchConsts
	public \$id; public \$lvl = 1;
	public static function getEnchantment(\$id){ \$e = new self(); \$e->id = \$id; return \$e; }
	public function setLevel(\$l){ \$this->lvl = \$l; }
	public static function getEnchantMaxLevel(\$id){ return \$id === self::TYPE_MENDING ? 1 : 5; }
}");

eval("namespace pocketmine\\entity; class Villager{
	const PROFESSION_FARMER = 0; const PROFESSION_LIBRARIAN = 1;
	const PROFESSION_PRIEST = 2; const PROFESSION_BLACKSMITH = 3;
	const PROFESSION_BUTCHER = 4;
}");

require $root . "/src/pocketmine/entity/VillagerTrades.php";

use pocketmine\entity\Villager;
use pocketmine\entity\VillagerTrades;
use pocketmine\item\Item;
use pocketmine\item\enchantment\Enchantment;

//等级阈值
check("xp0=1级", VillagerTrades::levelForXp(0) === 1);
check("xp10=2级", VillagerTrades::levelForXp(10) === 2);
check("xp69=2级", VillagerTrades::levelForXp(69) === 2);
check("xp70=3级", VillagerTrades::levelForXp(70) === 3);
check("xp250=5级", VillagerTrades::levelForXp(250) === 5);
check("xp9999=5级封顶", VillagerTrades::levelForXp(9999) === 5);

$books = [[Enchantment::TYPE_MENDING, 1], [Enchantment::TYPE_WEAPON_SHARPNESS, 5]];
foreach([0, 1, 2, 3, 4] as $prof){
	$offers = VillagerTrades::offersFor($prof, $books);
	check("职业$prof 有10条交易", count($offers) === 10);
	$perLevel = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
	$valid = true;
	$emeraldInvolved = true;
	foreach($offers as $o){
		$perLevel[$o["level"]]++;
		foreach([$o["buy"], $o["buy2"], $o["sell"]] as $spec){
			if($spec !== null and ($spec[0] <= 0 or $spec[2] <= 0 or $spec[2] > 64)){
				$valid = false;
			}
		}
		if($o["maxUses"] <= 0 or $o["xp"] <= 0){
			$valid = false;
		}
		//每条交易至少一侧涉及绿宝石(货币)
		if($o["buy"][0] !== Item::EMERALD and $o["sell"][0] !== Item::EMERALD){
			$emeraldInvolved = false;
		}
	}
	check("职业$prof 每级2条", $perLevel === [1 => 2, 2 => 2, 3 => 2, 4 => 2, 5 => 2]);
	check("职业$prof 条目合法", $valid);
	check("职业$prof 绿宝石为货币", $emeraldInvolved);
}

//图书管理员:修补书来源(1级随机池含修补,5级固定修补书)
$lib = VillagerTrades::offersFor(Villager::PROFESSION_LIBRARIAN, $books);
check("图书管理员1级书用抽定附魔", $lib[1]["ench"] === $books[0]);
check("图书管理员4级书用抽定附魔", $lib[6]["ench"] === $books[1]);
check("图书管理员5级固定修补书", $lib[8]["ench"] === [Enchantment::TYPE_MENDING, 1]
	and $lib[8]["sell"][0] === Item::ENCHANTED_BOOK);
$seenMending = false;
for($i = 0; $i < 300; ++$i){
	$e = VillagerTrades::randomBookEnchantment(false);
	if($e[0] === Enchantment::TYPE_MENDING){
		$seenMending = true;
		check("修补书等级恒1", $e[1] === 1);
		break;
	}
}
check("随机书池能抽到修补", $seenMending);

//sellItem 附魔书带附魔
$sell = VillagerTrades::sellItem($lib[8]);
check("sellItem 修补书", $sell->id === Item::ENCHANTED_BOOK and $sell->ench !== null
	and $sell->ench->id === Enchantment::TYPE_MENDING);

echo $fail === 0 ? "ALL PASSED\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
