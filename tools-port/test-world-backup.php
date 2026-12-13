<?php
//Offline test for WorldBackup: create/verify/rotate/restore-apply on temp dirs.
require __DIR__ . "/../src/pocketmine/utils/WorldBackup.php";

use pocketmine\utils\WorldBackup;

$fail = 0;
function check($name, $cond){
	global $fail;
	echo ($cond ? "PASS" : "FAIL") . " $name\n";
	if(!$cond){
		$fail++;
	}
}

$root = sys_get_temp_dir() . "/genisys-backup-test-" . getmypid();
WorldBackup::deleteTree($root);
mkdir($root . "/data/worlds/world/region", 0777, true);
mkdir($root . "/data/players/java", 0777, true);
file_put_contents($root . "/data/worlds/world/level.dat", "level-v1");
file_put_contents($root . "/data/worlds/world/region/r.0.0.mcr", str_repeat("A", 8192));
file_put_contents($root . "/data/players/steve.dat", "steve-v1");
file_put_contents($root . "/data/players/java/steve.json", "{}");

class BackupTestServer{
	public $root;
	public function getDataPath(){
		return $this->root . "/data/";
	}
	public function getProperty($k, $d = null){
		$props = ["backup.directory" => "backups", "backup.keep" => 2];
		return $props[$k] ?? $d;
	}
	public function getOnlinePlayers(){
		return [];
	}
	public function getLevels(){
		return [];
	}
	public function flushAllForSave($force = true){
	}
	public function getLogger(){
		return new class{
			public function info($m){
			}
			public function warning($m){
			}
			public function critical($m){
			}
		};
	}
}

$ref = new ReflectionClass(WorldBackup::class);
$backup = $ref->newInstanceWithoutConstructor();
$prop = $ref->getProperty("server");
$stub = new BackupTestServer();
$stub->root = $root;
$prop->setValue($backup, $stub);

$r1 = $backup->create("first");
check("create labelled backup", is_dir($r1["path"]) and $r1["files"] === 4);
check("verify clean backup", $backup->verify($r1["name"]) === []);

//second backup: unchanged files should hardlink (same fs in tmp)
$r2 = $backup->create("", true);
check("second backup created", $r2["name"] !== $r1["name"]);
check("unchanged files hardlinked", $r2["linked"] === 4);

//modify a file, third backup; rotation keep=2 unprotected, labelled protected stays
sleep(1);
file_put_contents($root . "/data/worlds/world/level.dat", "level-v2-longer");
touch($root . "/data/worlds/world/level.dat", time() + 2);
$r3 = $backup->create("", true);
//keep=2 指未受保护保留 2 份:此时未受保护正好 2 份(r2/r3)不轮换,
//再建第 4 份才把最旧的 r2 轮换掉,剩 labelled + 2 unprotected
sleep(1);
$r4 = $backup->create("", true);
$names = array_column($backup->listBackups(), "name");
check("rotation keeps labelled + 2 unprotected", count($names) === 3 and in_array($r1["name"], $names) and !in_array($r2["name"], $names));

//corrupt a backup file -> verify catches it
//steve.dat 在各备份间是硬链接共享 inode,必须先 unlink 再写,
//否则原地截断会连 labelled 备份一起损坏(后续 scheduleRestore(r1) 误抛)
unlink($r3["path"] . "/players/steve.dat");
file_put_contents($r3["path"] . "/players/steve.dat", "tampered-size-differs");
check("verify catches size mismatch", $backup->verify($r3["name"]) !== []);
$threw = false;
try{
	$backup->scheduleRestore($r3["name"]);
}catch(Throwable $e){
	$threw = true;
}
check("scheduleRestore refuses corrupt backup", $threw);

//restore the labelled v1 backup at "startup"
$backup->scheduleRestore($r1["name"]);
check("pending marker written", is_file($root . "/data/backups/.restore-pending"));
$applied = WorldBackup::applyPendingRestore($root . "/data/", $root . "/data/backups/", $stub->getLogger());
check("applyPendingRestore returns name", $applied === $r1["name"]);
check("level.dat restored to v1", file_get_contents($root . "/data/worlds/world/level.dat") === "level-v1");
check("marker consumed", !is_file($root . "/data/backups/.restore-pending"));
$pre = glob($root . "/data/backups/pre-restore-*");
check("pre-restore kept with manifest", $pre !== [] and WorldBackup::readManifest($pre[0]) !== null);
check("pre-restore has v2 level.dat", file_get_contents($pre[0] . "/worlds/world/level.dat") === "level-v2-longer");
check("no pending restore second time", WorldBackup::applyPendingRestore($root . "/data/", $root . "/data/backups/") === null);

WorldBackup::deleteTree($root);
echo $fail === 0 ? "ALL PASSED\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
