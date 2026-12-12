<?php

/*
 * 已知 bug 回归:①弹射物 metadata DATA_TYPE_LONG 溢出 ②CraftingData 非方形配方转置
 * 运行: bin\php\php.exe tools-port\test-known-bugs.php
 * 无需启动服务端;Entity 常量从源码解析后注入桩类,再测 Binary 真实编解码。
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
$entitySrc = file_get_contents($root . "/src/pocketmine/entity/Entity.php");

//解析全部 DATA_TYPE_* 常量,断言都在协议70的3位type范围内且互不重复
preg_match_all('/const (DATA_TYPE_[A-Z_]+) = (\d+);/', $entitySrc, $m, PREG_SET_ORDER);
$types = [];
foreach($m as $row){
	$types[$row[1]] = (int)$row[2];
}
check("DATA_TYPE_* 全部在0-7内", count($types) > 0 && max($types) <= 7 && min($types) >= 0);
check("DATA_TYPE_* 无重复值", count($types) === count(array_unique($types)));
check("DATA_TYPE_LONG === 7 (协议70)", ($types["DATA_TYPE_LONG"] ?? -1) === 7);
check("不存在 DATA_TYPE_ROTATION 伪类型", !isset($types["DATA_TYPE_ROTATION"]));

//用源码解析出的常量定义桩 Entity,再加载真实 Binary 做往返
$constCode = "";
foreach($types as $name => $value){
	$constCode .= "const $name = $value;";
}
eval("namespace pocketmine\\entity; class Entity{ $constCode }");
require $root . "/src/pocketmine/utils/Binary.php";

use pocketmine\entity\Entity;
use pocketmine\utils\Binary;

//弹射物 shooter id: key=17, LONG, 值12345;header应为 (7<<5)|17 = 0xF1
$wire = Binary::writeMetadata([17 => [Entity::DATA_TYPE_LONG, 12345]]);
check("shooter metadata header = 0xF1", ord($wire[0]) === 0xF1);
check("shooter metadata 总长 = 1+8+1", strlen($wire) === 10 && ord($wire[9]) === 0x7F);
$back = Binary::readMetadata($wire);
check("shooter metadata 往返 = 12345", ($back[17] ?? null) === 12345);

//LONG 后跟普通项,验证不污染后续解析(旧bug会把后续字节当header)
$wire2 = Binary::writeMetadata([
	17 => [Entity::DATA_TYPE_LONG, 987654321],
	0 => [Entity::DATA_TYPE_BYTE, 5],
	2 => [Entity::DATA_TYPE_STRING, "hi"],
]);
$back2 = Binary::readMetadata($wire2);
check("LONG+BYTE+STRING 混合往返", ($back2[17] ?? null) === 987654321 && ($back2[0] ?? null) === 5 && ($back2[2] ?? null) === "hi");

//越界 type/key 应被丢弃而不是溢出污染
$wire3 = Binary::writeMetadata([17 => [8, 1], 0 => [Entity::DATA_TYPE_BYTE, 3]]);
$back3 = Binary::readMetadata($wire3);
check("越界type被丢弃且不污染", !isset($back3[17]) && ($back3[0] ?? null) === 3);

//CraftingData: 断言下发循环为行优先(外层height/内层width/getIngredient(x,y))
$packetSrc = file_get_contents($root . "/src/pocketmine/network/protocol/CraftingDataPacket.php");
check(
	"CraftingData shaped 行优先下发",
	preg_match('/for\(\$y = 0; \$y < \$recipe->getHeight\(\); \+\+\$y\)\{\s*for\(\$x = 0; \$x < \$recipe->getWidth\(\); \+\+\$x\)\{\s*\$stream->putSlot\(\$recipe->getIngredient\(\$x, \$y\)\);/', $packetSrc) === 1
);

echo $fail === 0 ? "ALL PASSED\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
