<?php

/*
 * Java 玩家命令自目标回归:会话命令面 API + 发送者适配器 + 命令目标解析。
 * 运行: php tools-port/test-java-command-sender.php(无需启动服务端,源码断言)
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
$session = file_get_contents($root . "/src/pocketmine/network/java/JavaSession.php");
$sender = file_get_contents($root . "/src/pocketmine/network/java/JavaCommandSender.php");
$vanilla = file_get_contents($root . "/src/pocketmine/command/defaults/VanillaCommand.php");

foreach(["getCommandSender", "setGamemode", "teleport", "setHealth", "givePeItem",
	"getHeldPeItem", "setHeldPeItem", "clearInventory", "addCommandEffect",
	"removeCommandEffect", "getCommandEffects", "setSpawnPoint", "addExperience",
	"addExpLevel", "kick", "getYaw", "getPitch"] as $method){
	check("JavaSession::$method 存在", strpos($session, "function $method(") !== false);
}
foreach(["getLevel", "getPosition", "teleport", "setGamemode", "setHealth",
	"getInventory", "clearInventory", "addEffect", "getEffects", "setSpawn",
	"getAddress", "kick", "canSee", "isOnline", "__get"] as $method){
	check("JavaCommandSender::$method 存在", strpos($sender, "function $method(") !== false);
}
check("VanillaCommand::isPlayerSender", strpos($vanilla, "function isPlayerSender(") !== false);
check("VanillaCommand::resolvePlayerTarget", strpos($vanilla, "function resolvePlayerTarget(") !== false);
check("命令分发用缓存 sender(保 === 身份)", strpos($session, 'dispatchCommand($this->getCommandSender(), $command)') !== false);
check("getCommandSender 缓存实例", strpos($session, '$this->commandSender = new JavaCommandSender($this);') !== false);
check("个人出生点持久化", strpos($session, '"spawnPoint" => $this->customSpawn') !== false);

//自目标命令必须走 isPlayerSender / resolvePlayerTarget,不能再只认 PE Player
$selfCommands = [
	"GamemodeCommand" => ["isPlayerSender", "resolvePlayerTarget"],
	"KillCommand" => ["isPlayerSender", "resolvePlayerTarget"],
	"TeleportCommand" => ["isPlayerSender", "resolvePlayerTarget"],
	"SpawnpointCommand" => ["isPlayerSender", "resolvePlayerTarget"],
	"GiveCommand" => ["resolvePlayerTarget"],
	"EffectCommand" => ["resolvePlayerTarget"],
	"EnchantCommand" => ["resolvePlayerTarget"],
	"XpCommand" => ["resolvePlayerTarget"],
	"TellCommand" => ["resolvePlayerTarget"],
	"KickCommand" => ["resolvePlayerTarget"],
	"SetBlockCommand" => ["isPlayerSender"],
	"SummonCommand" => ["isPlayerSender"],
	"SetWorldSpawnCommand" => ["isPlayerSender"],
];
foreach($selfCommands as $cmd => $needles){
	$src = file_get_contents($root . "/src/pocketmine/command/defaults/$cmd.php");
	foreach($needles as $needle){
		check("$cmd 使用 $needle", strpos($src, $needle) !== false);
	}
}

echo $fail === 0 ? "ALL PASSED\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
