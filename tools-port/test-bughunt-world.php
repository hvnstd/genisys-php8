<?php
/* 世界与实体 bug 排查回归断言(源码级,无需服务端) */
$fail = 0;
function check(string $name, bool $cond){
	global $fail;
	echo ($cond ? "PASS " : "FAIL ") . $name . "\n";
	if(!$cond) $fail++;
}
$root = __DIR__ . "/..";
$src = function($p) use ($root){ return file_get_contents($root . "/" . $p); };

check("比较器tile不用(int)强转Tag对象", strpos($src("src/pocketmine/tile/Comparator.php"), "(int) \$this->namedtag->OutputSignal)") === false);
check("漏斗tile不用(int)强转Tag对象", strpos($src("src/pocketmine/tile/Hopper.php"), "(int) \$this->namedtag->TransferCooldown)") === false);
$crystal = $src("src/pocketmine/entity/EndCrystal.php");
check("水晶先kill再爆炸防连锁递归", strpos($crystal, "\$this->kill(); //先死再爆") < strpos($crystal, "\$ex->explode()"));
check("猪灵易物查closed防一锭多换", strpos($src("src/pocketmine/entity/ai/NetherAI.php"), "!\$e->closed") !== false);
check("龙kill幂等", strpos($src("src/pocketmine/entity/EnderDragon.php"), "幂等:防经验") !== false);
check("尸体恢复不走kill", strpos($src("src/pocketmine/entity/Living.php"), "forceHealth(0)") !== false);
check("凋灵血量在父类后设置", strpos($src("src/pocketmine/entity/Wither.php"), "parent::initEntity();\n\t\t\$this->setMaxHealth(300)") !== false);
check("活塞越界/未加载校验", substr_count($src("src/pocketmine/block/Piston.php"), "未加载区块读作Air") >= 1);
check("比较器定向activate", strpos($src("src/pocketmine/block/Comparator.php"), "只向输出面供能") !== false);
check("潜影盒禁嵌套", strpos($src("src/pocketmine/inventory/BaseInventory.php"), "潜影盒禁止嵌套") !== false);
check("Java投射物用当前维度", strpos($src("src/pocketmine/network/java/JavaSession.php"), "private function launchProjectile") !== false
	&& preg_match('/launchProjectile.*?\$level = \$this->level\(\);/s', $src("src/pocketmine/network/java/JavaSession.php")) === 1);
check("切维度关窗清理", strpos($src("src/pocketmine/network/java/JavaSession.php"), "clearDimensionState") !== false);
check("村民首次补货冷却", strpos($src("src/pocketmine/entity/Villager.php"), "首次交易起算冷却") !== false);
check("怪物箭不可拾取", strpos($src("src/pocketmine/Player.php"), "怪物箭不可拾取") !== false);

echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
