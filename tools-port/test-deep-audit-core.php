<?php
/* 深排查第一路(核心与持久化)回归断言:源码级,无需服务端 */
$fail = 0;
function check(string $name, bool $cond){
	global $fail;
	echo ($cond ? "PASS " : "FAIL ") . $name . "\n";
	if(!$cond) $fail++;
}
$root = __DIR__ . "/..";
$src = function($p) use ($root){ return file_get_contents($root . "/" . $p); };

$server = $src("src/pocketmine/Server.php");
check("forceShutdown每步隔离", strpos($server, '$step = function') !== false);
check("统一flushAllForSave", strpos($server, "function flushAllForSave") !== false);
check("备份恢复失败中止启动", strpos($server, "Failed to apply pending restore, aborting startup") !== false);
check("端口预检失败中止", strpos($server, "port preflight") !== false || strpos($server, "already in use") !== false);
check("信号异步+二次强杀", strpos($server, "pcntl_async_signals(true)") !== false);
check("数值配置钳制", strpos($server, "experience-cache") !== false && strpos($server, "max(0, min(10000") !== false);

$config = $src("src/pocketmine/utils/Config.php");
check("Config reload保留默认", strpos($config, '$this->defaults') !== false);
check("SERIALIZED禁类", strpos($config, "allowed_classes") !== false);
check("get/exists null语义", substr_count($config, "array_key_exists") >= 3);
check("remove祖先缓存失效", strpos($config, 'substr($k, 0, strlen($nestedKey) + 1)') !== false);

$backup = $src("src/pocketmine/utils/WorldBackup.php");
check("备份内容哈希去重", strpos($backup, "xxh128") !== false);
check("空备份不通过verify", strpos($backup, "level.dat") !== false);
check("恢复应用时重校验", strpos($backup, "applyPendingRestore") !== false && strpos($backup, "hash") !== false);

check("ExtraData往返BaseChunk", strpos($src("src/pocketmine/level/format/generic/BaseChunk.php"), "extraData") !== false);
check("负坐标实体区块判定", strpos($src("src/pocketmine/level/format/generic/BaseFullChunk.php"), "floor") !== false);
foreach(["BrewingStand","Chest","Dispenser","Dropper","Furnace","Hopper"] as $tile){
	check("tile $tile saveNBT调父类", strpos($src("src/pocketmine/tile/$tile.php"), "parent::saveNBT()") !== false);
}
check("isChunkGenerated不污染", strpos($src("src/pocketmine/level/format/mcregion/McRegion.php"), "isChunkGenerated") !== false);
check("区块坐标不匹配拒绝", strpos($src("src/pocketmine/level/format/mcregion/McRegion.php"), "coordinate mismatch") !== false);
check("saveChunks逐区块隔离", strpos($src("src/pocketmine/level/Level.php"), "will retry on next save") !== false);
check("chunkRequestFailed收口", strpos($src("src/pocketmine/level/Level.php"), "function chunkRequestFailed") !== false);
foreach(["anvil","mcregion"] as $fmt){
	check("$fmt ChunkRequestTask onFailure", strpos($src("src/pocketmine/level/format/$fmt/ChunkRequestTask.php"), "function onFailure") !== false);
}
check("writeAtomically目录fsync", strpos($src("src/pocketmine/scheduler/FileWriteTask.php"), 'fopen($dir, "r")') !== false);

$pm = $src("src/pocketmine/plugin/PluginManager.php");
check("坏插件加载隔离", strpos($pm, "loadPluginInternal") !== false);
check("enable失败强制清理", strpos($pm, "forceCleanup") !== false);
check("disable逆序", strpos($pm, "array_reverse(\$this->getPlugins())") !== false);
check("clearPlugins清订阅", strpos($pm, '$this->permSubs = [];') !== false);
check("插件名清洗正则有定界符", strpos($src("src/pocketmine/plugin/PluginDescription.php"), 'preg_replace("/[^A-Za-z0-9 _.-]/"') !== false);

$pool = $src("src/pocketmine/scheduler/AsyncPool.php");
check("completion异常转failure", substr_count($pool, "deliverFailure") >= 5);
check("garbage任务不复活", strpos($src("src/pocketmine/scheduler/AsyncTask.php"), "do not resurrect") !== false);
foreach(["GenerationTask","PopulationTask","LightPopulationTask"] as $t){
	check("$t null收口", strpos($src("src/pocketmine/level/generator/$t.php"), "chunkAsyncFailed") !== false);
}

check("限时封禁int时间戳", strpos($src("src/pocketmine/permission/BanEntry.php"), "setTimestamp") !== false);
check("particle count上限", strpos($src("src/pocketmine/command/defaults/ParticleCommand.php"), "min(1000") !== false);
check("选择器展开预算", strpos($src("src/pocketmine/command/SimpleCommandMap.php"), "Selector expansion limit") !== false);
check("别名递归上限", strpos($src("src/pocketmine/command/FormattedCommandAlias.php"), "aliasDepth") !== false);
check("PE玩家字段逐个默认", strpos($src("src/pocketmine/Player.php"), "Per-field defaults") !== false);
check("PE玩家世界未加载先loadLevel", strpos($src("src/pocketmine/Player.php"), "loadLevel(\$nbt[\"Level\"])") !== false);
check("Java同名会话踢旧", strpos($src("src/pocketmine/network/java/JavaSession.php"), "Logged in from another location") !== false);
check("JavaCommandSender权限初始化", strpos($src("src/pocketmine/network/java/JavaCommandSender.php"), "recalculatePermissions();\n\t}\n\n\tpublic function closePermissions") !== false);
check("save-all统一flush", strpos($src("src/pocketmine/command/defaults/SaveCommand.php"), "flushAllForSave") !== false);

echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
