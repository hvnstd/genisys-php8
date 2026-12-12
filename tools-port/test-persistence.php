<?php

/*
 * 持久化基底回归:原子写往返 / McRegion 区块写读往返 / 损坏隔离不静默覆盖 /
 * 截断 region 文件恢复。离线运行,无需启动服务端:
 *   php tools-port/test-persistence.php
 * RegionLoader 依赖用桩注入(LevelProvider/FullChunk/Chunk/MainLogger),
 * 被测的是真实 RegionLoader + Binary + FileWriteTask 代码。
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
$tmp = sys_get_temp_dir() . "/genisys-persist-test-" . getmypid();
@mkdir($tmp . "/region", 0777, true);

// ---- 桩:必须在加载真实类之前定义 ----
eval('
namespace pocketmine\level\format;
interface LevelProvider{
	public function getPath();
}
class FullChunk{
	public $x = 0;
	public $z = 0;
	public $payload = "";
	public function getX(){ return $this->x; }
	public function getZ(){ return $this->z; }
	public function toBinary(){ return $this->payload; }
}
');
eval('
namespace pocketmine\utils;
class ChunkException extends \RuntimeException{}
class MainLogger{
	private static $instance;
	public static function getLogger(){
		if(self::$instance === null){ self::$instance = new self(); }
		return self::$instance;
	}
	public function error($m){}
	public function warning($m){}
	public function notice($m){}
	public function info($m){}
	public function debug($m){}
}
');
eval('
namespace pocketmine\level\format\mcregion;
use pocketmine\level\format\FullChunk;
class Chunk extends FullChunk{
	public static function fromBinary($data, $provider = null){
		//真实 Chunk::fromBinary 语义:zlib 解压失败/结构不对返回 null
		$raw = @zlib_decode($data);
		if($raw === false or strpos($raw, "CHUNK:") !== 0){
			return null;
		}
		$c = new Chunk();
		$c->payload = $raw;
		return $c;
	}
}
');
eval('
namespace pocketmine\scheduler;
class AsyncTask{}
');

require $root . "/src/pocketmine/utils/Binary.php";
require $root . "/src/pocketmine/scheduler/FileWriteTask.php";
require $root . "/src/pocketmine/level/format/mcregion/RegionLoader.php";

use pocketmine\level\format\FullChunk;
use pocketmine\level\format\mcregion\RegionLoader;
use pocketmine\scheduler\FileWriteTask;

class StubProvider implements \pocketmine\level\format\LevelProvider{
	private $path;
	public function __construct($path){ $this->path = $path; }
	public function getPath(){ return $this->path; }
}
$provider = new StubProvider($tmp . "/");

// ---- FileWriteTask 原子写往返 ----
$target = $tmp . "/data.bin";
check("atomic write creates file", FileWriteTask::writeAtomically($target, "hello") and file_get_contents($target) === "hello");
check("atomic write overwrites", FileWriteTask::writeAtomically($target, str_repeat("x", 100000)) and strlen(file_get_contents($target)) === 100000);
check("atomic write empty", FileWriteTask::writeAtomically($target, "") and file_get_contents($target) === "");
$leftovers = glob($tmp . "/.*.tmp") ?: [];
check("no tmp leftovers", count($leftovers) === 0);

// ---- RegionLoader 区块写读往返 ----
$loader = new RegionLoader($provider, 0, 0);
$chunk = new FullChunk();
$chunk->x = 3;
$chunk->z = 5;
$chunk->payload = zlib_encode("CHUNK:hello-world", ZLIB_ENCODING_DEFLATE, 7);
$loader->writeChunk($chunk);
$back = $loader->readChunk(3, 5);
check("region chunk roundtrip", $back !== null and $back->payload === "CHUNK:hello-world");
check("region chunkExists", $loader->chunkExists(3, 5) and !$loader->chunkExists(4, 5));
check("region chunkExists out of bounds safe", !$loader->chunkExists(-1, 0) and !$loader->chunkExists(32, 0));

//大区块(多 sector)往返
$big = new FullChunk();
$big->x = 1;
$big->z = 1;
$big->payload = zlib_encode("CHUNK:" . str_repeat("A", 50000), ZLIB_ENCODING_DEFLATE, 7);
$loader->writeChunk($big);
$backBig = $loader->readChunk(1, 1);
check("region multi-sector roundtrip", $backBig !== null and strlen($backBig->payload) === 50006);
$loader->close();
$loader->close(); //幂等,不应警告/崩
check("region close idempotent", true);

//重开后数据仍在(落盘验证)
$loader2 = new RegionLoader($provider, 0, 0);
$back2 = $loader2->readChunk(3, 5);
check("region data survives reopen", $back2 !== null and $back2->payload === "CHUNK:hello-world");

// ---- 损坏区块:读为 null,覆盖前隔离原文件 ----
$regionFile = $tmp . "/region/r.0.0.mcr";
//手工把 (3,5) 的数据区写坏:定位表 index=3+5*32=163
$fp = fopen($regionFile, "r+b");
fseek($fp, 163 * 4);
$entry = unpack("N", fread($fp, 4))[1];
$sector = $entry >> 8;
fseek($fp, ($sector << 12) + 5);
fwrite($fp, "GARBAGEGARBAGE");
fclose($fp);
$loader2->close();

$loader3 = new RegionLoader($provider, 0, 0);
check("corrupt chunk reads as null", $loader3->readChunk(3, 5) === null);
$new = new FullChunk();
$new->x = 3;
$new->z = 5;
$new->payload = zlib_encode("CHUNK:replacement", ZLIB_ENCODING_DEFLATE, 7);
$loader3->writeChunk($new);
$quarantine = glob($regionFile . ".corrupt-*") ?: [];
check("corrupt region quarantined before overwrite", count($quarantine) >= 1);
$backNew = $loader3->readChunk(3, 5);
check("replacement chunk readable", $backNew !== null and $backNew->payload === "CHUNK:replacement");
$loader3->close();

// ---- 截断 region 文件:隔离 + 重初始化,不崩 ----
file_put_contents($tmp . "/region/r.1.0.mcr", str_repeat("\x01", 100));
$loader4 = new RegionLoader($provider, 1, 0);
check("truncated region reinitialized", !$loader4->chunkExists(0, 0));
check("truncated region quarantined", count(glob($tmp . "/region/r.1.0.mcr.corrupt-*") ?: []) >= 1);
$c = new FullChunk();
$c->x = 32;
$c->z = 0;
$c->payload = zlib_encode("CHUNK:after-truncation", ZLIB_ENCODING_DEFLATE, 7);
$loader4->writeChunk($c);
check("write after truncation works", $loader4->readChunk(0, 0) !== null);
$loader4->close();

//清理
foreach(glob($tmp . "/region/*") ?: [] as $f){
	@unlink($f);
}
@unlink($target);
@rmdir($tmp . "/region");
@rmdir($tmp);

echo $fail === 0 ? "ALL PASSED\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
