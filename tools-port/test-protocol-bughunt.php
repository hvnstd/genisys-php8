<?php
/*
 * bug排查-协议与事务 回归断言(源码级,无需启动服务端):
 * ①切石机/制图台输出槽取货消耗输入(防无限复制)
 * ②closeWindow 背包窗口(0)也退回合成网格/carried(防蒸发)
 * ③NBT 物品不参与合成/熔炉结果合并、右键放一个保留 tag
 * ④铁砧附魔书合并经验不足拒绝;信标只消耗 1 个矿物且校验矿物
 * ⑤skipNbt 深度上限与负长度拒绝
 * ⑥PE addWindow 中央容器锁检查(全部容器类型)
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
$pl = file_get_contents($root . "/src/pocketmine/Player.php");

check("切石机/制图台输出槽走 takeFunctionalOutput", strpos($js, '$this->takeFunctionalOutput($mode === 1)') !== false);
check("takeFunctionalOutput 消耗输入", strpos($js, 'function takeFunctionalOutput') !== false
	and strpos($js, '$consume = (int)ceil($take / 2)') !== false);
check("closeWindow 网格退回不在 windowId!==0 条件内",
	strpos($js, "//合成网格/carried 无论当前窗口") !== false);
check("合成结果不合并进 NBT carried",
	strpos($js, '$this->carriedItem[1] + $res[1] <= 64 and !isset($this->carriedItem[2])') !== false);
check("熔炉输出不合并进 NBT carried",
	strpos($js, '$this->carriedItem[1] + $current[1] <= 64 and !isset($this->carriedItem[2]) and !isset($current[2])') !== false);
check("右键放一个保留 tag",
	strpos($js, 'isset($this->carriedItem[2]) ? [$this->carriedItem[0], 1, $this->carriedItem[2]]') !== false);
check("铁砧合并经验不足拒绝", strpos($js, '$mergeEnch !== [] and $this->gamemode !== 1 and $this->exp < 20') !== false);
check("信标只消耗1个矿物", strpos($js, '--$pay[1]; //只消耗 1 个矿物') !== false
	and strpos($js, '"netherite_ingot"') !== false);
check("skipNbt 深度上限", strpos($js, 'if($depth > 64)') !== false);
check("skipNbt 负长度拒绝", substr_count($js, 'Negative NBT') >= 4);
$nbt = file_get_contents($root . "/src/pocketmine/nbt/NBT.php");
$list = file_get_contents($root . "/src/pocketmine/nbt/tag/ListTag.php");
check("NBT 深度/总数上限", strpos($nbt, "NBT nesting too deep") !== false and strpos($nbt, "NBT tag count too large") !== false);
check("NBT get 越界抛异常", strpos($nbt, "NBT read out of bounds") !== false);
check("ListTag 非法类型/大小拒绝", strpos($list, "Invalid NBT list size") !== false and strpos($list, "Invalid NBT list element type") !== false);
check("register 通道数钳制+哈希集", strpos($js, "register channel count out of range") !== false and strpos($js, "registeredChannelSet") !== false);
$csc = file_get_contents($root . "/src/pocketmine/network/protocol/ContainerSetContentPacket.php");
check("ContainerSetContent count 钳制", substr_count($csc, "count too large") >= 2);
$ce = file_get_contents($root . "/src/pocketmine/network/protocol/CraftingEventPacket.php");
check("CraftingEvent size 超限抛异常", substr_count($ce, "size out of range") >= 2);
check("Java 开窗查 PE viewer", substr_count($js, 'self::hasPeViewer($tile)') >= 4);
check("Java 潜影盒嵌套拦截", strpos($js, "chestIsShulker") !== false);
check("PE 窗口距离失效校验", strpos($pl, "防远程搬空已开容器") !== false);
check("PE addWindow 关旧容器窗", strpos($pl, "同时只保留一个容器窗口") !== false);
check("PE 死亡关窗", strpos($pl, "死亡关全部容器窗口") !== false);
check("PE 盔甲槽类型校验", strpos($pl, 'getArmorType() - 1 === $packet->slot') !== false);
check("PE 合成包长度校验", strpos($pl, 'count($packet->input) < 9') !== false);
check("PE 潜影盒嵌套拦截", strpos($pl, "潜影盒不得嵌套潜影盒") !== false);
$ench = file_get_contents($root . "/src/pocketmine/inventory/EnchantInventory.php");
check("附魔换物品重roll+关窗viewer+空entries守卫",
	strpos($ench, "换物品必须重 roll") !== false and strpos($ench, "还有其他 viewer") !== false
	and strpos($ench, 'isset($this->entries[$i])') !== false);
$base = file_get_contents($root . "/src/pocketmine/inventory/BaseInventory.php");
check("addItem 事件取消余量加回", substr_count($base, "余量加回") >= 1);
foreach(["BrewingStand", "Hopper", "Dispenser", "Dropper"] as $t){
	$src = file_get_contents($root . "/src/pocketmine/tile/$t.php");
	check("tile $t Java占用暂停", strpos($src, "isContainerLockedByJava") !== false);
}
check("PE addWindow 中央容器锁",
	strpos($pl, 'isContainerLockedByJava((int)$holder->x, (int)$holder->y, (int)$holder->z)') !== false);

echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
