<?php

/*
 * 合成/容器深审计回归(P0/P1):
 * 1 双箱 hasPeViewer 2 实体存储锁/逐格 merge/限驴骡 3 杂项 carrier
 * 4 PE 有序合成空格/总量消耗 5 Java 酿造槽位翻译/燃料/tick
 * 6 附魔/铁砧整组结算 7 窗口距离复查/流浪商人 uses 持久化
 * 8 PE 酿造叠放/PUFFER_FISH/CookTime 9 Item::deepEquals NBT 绕过
 * 运行: php tools-port/test-deep-audit-craft.php(无需服务端)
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
$js = file_get_contents($root . "/src/pocketmine/network/java/JavaSession.php");
$cm = file_get_contents($root . "/src/pocketmine/inventory/CraftingManager.php");
$player = file_get_contents($root . "/src/pocketmine/Player.php");
$brew = file_get_contents($root . "/src/pocketmine/tile/BrewingStand.php");
$item = file_get_contents($root . "/src/pocketmine/item/Item.php");
$horse = file_get_contents($root . "/src/pocketmine/entity/AbstractHorse.php");
$craftData = file_get_contents($root . "/src/pocketmine/network/protocol/CraftingDataPacket.php");

function has(string $src, string $needle) : bool{
	return strpos($src, $needle) !== false;
}
function section(string $src, string $start, string $end) : string{
	$a = strpos($src, $start);
	if($a === false){
		return "";
	}
	$b = strpos($src, $end, $a);
	return $b === false ? substr($src, $a) : substr($src, $a, $b - $a);
}

// ---- 1. hasPeViewer 双箱 + 配对半 ----
$sec = section($js, "function hasPeViewer", "function openGenericTile");
check("1 hasPeViewer 查配对半", has($sec, "isPaired()") && has($sec, "getPair()"));
check("1 hasPeViewer 同时查 getInventory(DoubleChest) 与 getRealInventory",
	has($sec, '"getInventory"') && has($sec, '"getRealInventory"'));

// ---- 2. 实体存储 ----
$sec = section($js, "function openEntityStorage", "function saveGeneric");
check("2 实体存储限驴/骡", has($sec, "entity\\Donkey") && has($sec, "entity\\Mule"));
check("2 实体存储要求已挂箱", has($sec, "isChested()"));
check("2 实体存储按 eid 加锁", has($sec, "entityStorageLocks[\$eid]"));
check("2 实体存储记录窗口原点 eid", has($sec, "setWindowOrigin(null, \$eid)"));
$sec = section($js, "function saveGeneric", "流浪商人小交易表");
check("2 saveGeneric 逐格 merge 读现值", has($sec, "readEntityStorageGrid(\$entity"));
check("2 saveGeneric 不整表覆盖(merged 写回)", has($sec, "json_encode(\$merged)") && !has($sec, "json_encode(\$grid)"));
check("2 saveGeneric 释放 eid 锁", has($sec, "unset(self::\$entityStorageLocks[\$eid])"));
check("2 死亡掉落读 JavaChestItems 并清除防复制",
	has($horse, "JavaChestItems") && has($horse, "unset(\$this->namedtag->JavaChestItems)"));
check("2 手持箱子右键挂箱", has($js, '$heldName === "chest"') && has($js, 'ByteTag("Chested", 1)'));

// ---- 3. 杂项 carrier ----
$sec = section($cm, "function registerMiscContent", "\n}\n");
check("3 registerMiscContent 全走 carrierFor", has($sec, "BlockCarrier::carrierFor"));
check("3 registerMiscContent 无旧 STONE:7 铜块", !has($sec, "Item::STONE, 7") && !has($sec, "STONE,7"));
foreach(["copper_block", "cut_copper", "raw_copper_block", "barrel", "composter",
	"smoker", "blast_furnace", "grindstone", "loom", "lectern", "bell",
	"lodestone", "respawn_anchor", "jukebox", "stonecutter", "beehive",
	"honeycomb_block", "honey_block", "target"] as $name){
	check("3 carrierFor(\"$name\")", has($sec, "\"$name\""));
}
$recipes = json_decode(file_get_contents($root . "/src/pocketmine/resources/recipes.json"), true);
check("3 recipes.json 合法且 >=437 条", is_array($recipes) && count($recipes) >= 437);
$foundCopperBlock = false;
$foundCopperSplit = false;
$foundMudBricks = false;
$badOldCarrier = false;
foreach($recipes as $r){
	$out = $r["Result"] ?? null;
	if(is_array($out) && isset($out[0])){
		$out = $out[0];
	}
	if(!is_array($out)){
		continue;
	}
	$in = $r["Ingredients"] ?? [];
	if(is_array($in) && isset($in["ID"])){
		$in = [$in];
	}
	if(!is_array($in)){
		$in = [];
	}
	$nonEmpty = array_values(array_filter($in, function($x){
		return is_array($x) && ($x["ID"] ?? 0) !== 0;
	}));
	if(($out["ID"] ?? null) === 87 && ($out["Damage"] ?? null) === 7){
		$foundCopperBlock = true;
	}
	if(count($nonEmpty) === 1 && ($nonEmpty[0]["ID"] ?? null) === 87
		&& ($nonEmpty[0]["Damage"] ?? null) === 7 && ($out["Count"] ?? 0) === 9){
		$foundCopperSplit = true;
	}
	if(($out["ID"] ?? null) === 45 && ($out["Damage"] ?? null) === 12){
		$foundMudBricks = true;
	}
	if(($out["ID"] ?? null) === 45 && ($out["Damage"] ?? null) === 2 && ($r["Type"] ?? null) !== 1){
		$badOldCarrier = true;
	}
}
check("3 recipes.json 铜块=87:7", $foundCopperBlock);
check("3 recipes.json 铜块拆解原料同为 87:7 出 9", $foundCopperSplit);
check("3 recipes.json 泥砖=45:12", $foundMudBricks);
check("3 recipes.json 无 45:2 冒充泥砖结果", !$badOldCarrier);

// ---- 4. PE 有序合成(行为测试:桩 Item/Vector2/Recipe + 真实 ShapedRecipe) ----
check("4 Player 校验判 AIR 为空格", has($player, "Item::AIR"));
check("4 Player 消耗走 getConsumptionList", has($player, "getConsumptionList()"));
check("4 CraftingData 下发总量改写", has($craftData, "getConsumptionList()"));

eval('namespace pocketmine\item; class Item{
	const AIR = 0;
	private $id; private $damage; private $count;
	public function __construct($id = 0, $damage = 0, $count = 1){
		$this->id = $id; $this->damage = $damage; $this->count = $count;
	}
	public function getId(){ return $this->id; }
	public function getDamage(){ return $this->damage; }
	public function getCount(){ return $this->count; }
	public function setCount($c){ $this->count = $c; }
}');
eval('namespace pocketmine\math; class Vector2{
	public $x; public $y;
	public function __construct($x = 0, $y = 0){ $this->x = $x; $this->y = $y; }
}');
eval('namespace pocketmine\utils; class UUID{}');
eval('namespace pocketmine; class Server{
	public static function getInstance(){ return new self; }
	public function getCraftingManager(){ return new class{
		public function registerShapedRecipe($r){}
	}; }
}');
eval('namespace pocketmine\inventory; interface Recipe{
	public function getResult();
	public function registerToCraftingManager();
	public function getId();
}');
require $root . "/src/pocketmine/inventory/ShapedRecipe.php";

use pocketmine\item\Item;
use pocketmine\inventory\ShapedRecipe;

//黏土块式:4 格,符号总量 count=4 -> 只扣 4(旧逐格扣 16)
$r = new ShapedRecipe(new Item(82, 0, 1), "XX", "XX");
$r->setIngredient("X", new Item(337, 0, 4));
$list = $r->getConsumptionList();
check("4 满格旧配方总量只扣一次(4)", count($list) === 1 && $list[0]->getCount() === 4);

//雪层式:单格 count=3 -> 扣 3
$r = new ShapedRecipe(new Item(78, 0, 6), "XXX");
$r->setIngredient("X", new Item(80, 0, 3));
$list = $r->getConsumptionList();
check("4 单格 count>1 按总量扣(3)", count($list) === 1 && $list[0]->getCount() === 3);

//新配方:9 格 count=1 -> 扣 9
$r = new ShapedRecipe(new Item(87, 7, 1), "XXX", "XXX", "XXX");
$r->setIngredient("X", new Item(950, 0, 1));
$list = $r->getConsumptionList();
check("4 9 格 count=1 扣 9", count($list) === 1 && $list[0]->getCount() === 9);

//带空格配方:空格不进消耗清单
$r = new ShapedRecipe(new Item(50, 0, 4), "X", "#");
$r->setIngredient("X", new Item(263, 0, 1));
$r->setIngredient("#", new Item(280, 0, 1));
$list = $r->getConsumptionList();
check("4 带空格/双符号消耗清单 2 项各 1",
	count($list) === 2 && $list[0]->getCount() === 1 && $list[1]->getCount() === 1);

// ---- 5. Java 酿造 ----
$sec = section($js, "function openBrewingStand", "function brewGridToPe");
check("5 打开翻译 PE 原料0->Java4", has($sec, "tempSlots[4][4]") && has($sec, "getItem(0)"));
check("5 打开翻译 PE 瓶1-3->Java0-2", has($sec, "getItem(\$i + 1)"));
check("5 燃料槽 namedtag 恢复", has($sec, "JavaBrewFuel"));
$sec = section($js, "function brewGridToPe", "function sendBrewProperties");
check("5 brewGridToPe Java4->PE0,Java0-2->PE1-3",
	has($sec, '$grid[4]') && has($sec, '$grid[0]') && has($sec, '$grid[2]'));
$sec = section($js, "function saveBrewingStand", "打开附魔台");
check("5 保存按 PE 序 4 格 merge", has($sec, "brewGridToPe(\$grid)") && has($sec, "[\$tile], 4"));
check("5 tickBrewing 存在且 tick 调用", has($js, "function tickBrewing") && has($js, "\$this->tickBrewing();"));
$sec = section($js, "function tickBrewing", "function saveBrewingStand");
check("5 燃料烈焰粉 20 次", has($sec, '"blaze_powder"') && has($sec, "brewFuelCharges = 20"));
check("5 酿造叠放余量退回", has($sec, "addToInventory(\$rest)"));
$sec = section($js, "function mergeContainerSave", "function hasPeViewer");
check("5 merge 写回失败退回", has($sec, "setItem(\$i, \$peItem) === false") && has($sec, "addToInventory(\$slot)"));
check("5 药水 meta tag 往返", has($js, '$tag["potion"]') && has($js, '$slot[2]["potion"]'));

// ---- 6. 附魔/铁砧整组 ----
$sec = section($js, "function handleEnchantClick", "function openAnvil");
check("6 附魔 offers 签名复查", has($sec, "enchantOfferSig"));
check("6 附魔适用/冲突校验", has($sec, "enchantApplicable") && has($sec, "enchantsConflict"));
check("6 附魔只处理 1 件余量退回",
	has($sec, "tempSlots[5][0] = [\$itemId, 1, \$tag]") && has($sec, "addToInventory(\$rest)"));
$hw = substr($js, strpos($js, "function handleWindowClick"), 12000);
check("6 铁砧输出只 1 件", has($hw, "[\$input[0], 1, \$tag]"));
check("6 铁砧书只耗 1 本余量留槽", has($hw, "bookRest") && has($hw, "tempSlots[6][1] = \$bookRest"));
check("6 铁砧输入余量留槽", has($hw, "tempSlots[6][0] = \$rest"));
check("6 铁砧附魔适用/冲突跳过", has($hw, "mergeEnch") && has($hw, "enchantApplicable(\$peInput"));

// ---- 7. 窗口复查 + 流浪商人 uses ----
check("7 windowStillValid 实体存活+8格", has($js, "function windowStillValid") && has($js, "<= 64.0"));
check("7 click 复查", has($hw, "requireWindowValid()"));
check("7 selectTrade 复查", has(section($js, "function selectTrade", "function fillMerchantPayment"), "requireWindowValid()"));
check("7 附魔点击复查", has(section($js, "function handleEnchantClick", "function openAnvil"), "requireWindowValid()"));
check("7 name_item 复查", has($js, '$this->windowId === 6 and $this->requireWindowValid()'));
check("7 tick 超距关窗", has($js, "windowStillValid()") && has($js, "超距/原点实体死亡/容器被挖"));
check("7 流浪商人 uses 读 namedtag", has(section($js, "function openWanderingMerchant", "function handleSelectTrade"), "JavaWanderingUses"));
check("7 流浪商人 uses 成交写回", has($js, "function saveWanderingUses") && has($js, "\$this->saveWanderingUses();"));

// ---- 8. PE 酿造 ----
check("8 PUFFER_FISH => 0", has($brew, "PUFFER_FISH => 0"));
check("8 CookTime 初始化为 MAX_BREW_TIME", has($brew, 'ShortTag("CookTime", self::MAX_BREW_TIME)'));
check("8 无 CookedTime 误写", !has($brew, "->CookedTime") && !has($brew, '"CookedTime"'));
check("8 叠放药水余量掉落不蒸发", has($brew, "dropItem") || has($brew, "addItem"));

// ---- 9. deepEquals ----
$sec = section($item, "function deepEquals", "\n}\n");
check("9 deepEquals 先查 id", has($sec, '$this->id !== $item->getId()'));
check("9 deepEquals 先查 damage", has($sec, "checkDamage") && has($sec, "getDamage() !=="));
check("9 deepEquals 先查 count", has($sec, "checkCount") && has($sec, "getCount() !=="));
check("9 deepEquals NBT 匹配在字段校验之后",
	strpos($sec, "getCount() !==") < strpos($sec, "matchTree"));

echo $fail === 0 ? "ALL PASS\n" : "$fail FAILURES\n";
exit($fail === 0 ? 0 : 1);
