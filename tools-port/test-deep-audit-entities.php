<?php
/* 实体/红石/载体深审回归断言(源码级,无需服务端) */
$fail = 0;
function check(string $name, bool $cond){
	global $fail;
	echo ($cond ? "PASS " : "FAIL ") . $name . "\n";
	if(!$cond) $fail++;
}
$root = __DIR__ . "/..";
$src = function($p) use ($root){ return file_get_contents($root . "/" . $p); };
$has = function($p, $needle) use ($src){ return strpos($src($p), $needle) !== false; };

// 1. 袭击状态机
$raid = "src/pocketmine/entity/ai/RaidAI.php";
check("袭击村民快照ID判活", $has($raid, '"villagers" => $snapshot') && $has($raid, 'array_keys($raid["villagers"]'));
check("袭击排除流浪商人", substr_count($src($raid), "WanderingTrader") >= 3);
check("恼鬼登记raid", $has($raid, 'self::$raids[$raidId]["raiders"][$vex->getId()] = true'));
check("spawnWave生成0不推进", $has($raid, 'if($spawned === 0)') && $has($raid, "生成 0 只"));
check("波次结束要求曾生成", $has($raid, '($raid["spawnedThisWave"] ?? 0) > 0'));
check("袭击超时回收", $has($raid, "RAID_TIMEOUT_TICKS") && $has($raid, "袭击超时"));
check("袭击生成点找地面", $has($raid, "function findGroundY"));

// 2. 蜂箱/砂轮
$carrier = "src/pocketmine/block/BlockCarrier.php";
check("蜂蜜等级0-5", $has($carrier, "function honeyLevel") && $has($carrier, "min(5, self::\$miscState"));
check("满级收割清零", $has($carrier, 'if($honey < 5)') && $has($carrier, 'self::$miscState[$key] = 0'));
check("剪刀扣耐久", $has($carrier, "剪刀扣耐久"));
check("砂轮限单件工具盔甲", $has($carrier, 'getCount() !== 1 or (!$item->isTool() and !$item->isArmor())'));
check("砂轮保留诅咒", $has($carrier, '$enchId === 27 or $enchId === 28'));
check("砂轮返经验", $has($carrier, "addExperience(\$xp)"));

// 3. 台阶载体复制变形
check("泥砖台阶掉落特判", $has("src/pocketmine/block/DoubleWoodSlab.php", "return [[\$this->id, 7, 1]]")
	&& $has("src/pocketmine/block/DoubleWoodSlab.php", "return [[\$this->id, 7, 2]]"));
check("红树台阶掉落特判", $has("src/pocketmine/block/DoubleSlab.php", "return [[\$this->id, 10, 1]]")
	&& $has("src/pocketmine/block/DoubleSlab.php", "return [[\$this->id, 10, 2]]"));
check("台阶单台阶放置合并", $has("src/pocketmine/block/DoubleWoodSlab.php", "合并为双台阶 157:6")
	&& $has("src/pocketmine/block/DoubleSlab.php", "合并为双台阶 43:12"));
$jbm = "src/pocketmine/network/java/JavaBlockMap.php";
check("Java台阶载体state特判", $has($jbm, '"mangrove_slab", ["type" => $m === 10 ? "bottom"')
	&& $has($jbm, '"mud_brick_slab", ["type" => "double"]'));
check("Java双台阶掉落不变形", $has($jbm, 'return ["mud_brick_slab", 2]') && $has($jbm, 'return ["mangrove_slab", 2]'));

// 4. 观察者/比较器/标靶
$obs = "src/pocketmine/block/Observer.php";
check("观察者tempData恒假修复", $has($obs, "empty(\$this->getLevel()->getBlockTempData(\$this))")
	&& !$has($obs, "getBlockTempData(\$this) === null"));
check("观察者onBreak清理tempData", $has($obs, "setBlockTempData(\$this, null)"));
check("比较器读标靶", $has("src/pocketmine/block/Comparator.php", "Bricks::targetStrength(\$block)"));
check("比较器库存变化通知", $has("src/pocketmine/inventory/ContainerInventory.php", "库存变化通知邻近比较器"));
$bricks = "src/pocketmine/block/Bricks.php";
check("标靶通知全套", $has($bricks, "RedstoneSource::powerNeighbor"));
check("标靶强度下降OFF再ON", $has($bricks, 'if($strength < $oldStrength)'));
check("标靶破坏清表", $has($bricks, "破坏清表") && $has($bricks, "unset(self::\$targetPower[\$key])"));

// 5. MobGenerate
$holder = "src/pocketmine/entity/ai/AIHolder.php";
check("MobGenerate维度三分支", $has($holder, "DIMENSION_NETHER") && $has($holder, "DIMENSION_END")
	&& $has($holder, "function generateOverworld") && $has($holder, "function generateNether") && $has($holder, "function generateEnd"));
check("水生找水体", $has($holder, "function findFluidNear") && $has($holder, "水生生物:先找水体"));
check("超限不删已有实体", !$has($holder, "超限清理") && $has($holder, "超限只阻止生成,不删已有实体"));

// 6. AI状态/功能方块/载体宿主/溺尸
check("AI状态统一close清理", $has($holder, "function forgetEntity")
	&& $has("src/pocketmine/entity/Entity.php", "forgetEntity(\$this->getId())"));
check("array_clear多世界误清修复", $has("src/pocketmine/entity/ai/ZombieAI.php", "任一世界存在即保留")
	&& $has("src/pocketmine/entity/ai/ChickenAI.php", "任一世界存在即保留"));
check("功能方块状态键类型+level", $has("src/pocketmine/block/FunctionalBlocks.php", '"45:" . $type . "@" . $level->getId()')
	&& $has($carrier, '$name . "@" . ($level !== null ? $level->getId()'));
check("功能方块onBreak清理掉落", $has("src/pocketmine/block/FunctionalBlocks.php", "讲台上的书")
	&& $has($bricks, "FunctionalBlocks::onBreak"));
check("addItem剩余掉落", $has($carrier, "function giveItem") && $has($carrier, "放不下的剩余掉落"));
check("杜鹃叶归一化", $has($carrier, 'if($peId === 161 and ($m & 3) >= 2)'));
check("菌丝蔓延meta==0", $has("src/pocketmine/block/Mycelium.php", 'if($this->meta !== 0)')
	&& $has("src/pocketmine/block/Mycelium.php", '$block->getDamage() === 0'));
check("深层红石发光保身份", $has("src/pocketmine/block/GlowingRedstoneOre.php", "发光态保身份"));
check("溺尸双驱动排除", substr_count($src("src/pocketmine/entity/ai/ZombieAI.php"), "instanceof \\pocketmine\\entity\\Drowned") >= 4
	&& $has("src/pocketmine/entity/ai/DrownedAI.php", "独占 AI"));

// 7. P3崩溃面
check("Stair null player", $has("src/pocketmine/block/Stair.php", '$player !== null ? $player->getDirection()'));
check("Sapling null player", $has("src/pocketmine/block/Sapling.php", '$player === null or ($player->gamemode'));
check("spawnCow/Zombie null判空", $has($holder, "getZombie 返回 null") && $has($holder, "getCow 返回 null"));
check("RedstoneSource level null判空", $has("src/pocketmine/block/RedstoneSource.php", "return \$this->getLevel() !== null and"));
check("Observer level null判空", substr_count($src($obs), "getLevel() === null") >= 3);

echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
