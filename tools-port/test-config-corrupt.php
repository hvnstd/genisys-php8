<?php
/*
 * 损坏配置静默覆盖离线回归测试:
 * 背景:无 yaml 扩展时走 compat/yaml-polyfill(Spyc),损坏内容
 * "this is not a config map at all" 被解析成数字键数组
 * [0 => "..."],绕过 Config 的 is_array 检查,不备份就被
 * fillDefaults()+save() 静默覆盖。修复后:polyfill 顶层标量
 * 返回标量本身(与真扩展一致),且 Config 把 YAML/JSON/SERIALIZED
 * 的「非空结果无字符串键」判损坏走 .broken-* 备份。
 */

namespace pocketmine{
	class Server{
		private static $instance;
		public function __construct(){ self::$instance = $this; }
		public static function getInstance(){ return self::$instance; }
		public function getLogger(){ return new class{
			public function critical($m){}
			public function logException($e){}
		}; }
	}
}

namespace pocketmine\scheduler{
	class FileWriteTask{
		public static function writeAtomically($path, $contents, $flags = 0){
			return file_put_contents($path, $contents, $flags) !== false;
		}
	}
}

namespace{
	use pocketmine\utils\Config;

	if(!function_exists("yaml_parse")){
		require __DIR__ . "/../src/pocketmine/compat/yaml-polyfill.php";
	}
	require __DIR__ . "/../src/pocketmine/utils/Config.php";

	new \pocketmine\Server();

	$fail = 0;
	$check = function($name, $cond) use (&$fail){
		echo ($cond ? "[ok] " : "[FAIL] ") . $name . "\n";
		if(!$cond){ ++$fail; }
	};

	$dir = sys_get_temp_dir() . "/genisys-config-test-" . getmypid();
	@mkdir($dir, 0777, true);

	//每个用例独立文件;返回 [Config, 备份文件列表]
	$load = function($name, $content, $default = ["motd" => "default-motd"]) use ($dir){
		$file = $dir . "/" . $name;
		file_put_contents($file, $content);
		$config = new Config($file, Config::DETECT, $default);
		return [$config, glob($file . ".broken-*") ?: [], $file];
	};

	// --- polyfill/真扩展:顶层标量返回标量本身 ---
	$check("yaml_parse plain scalar", yaml_parse("this is not a config map at all\n") === "this is not a config map at all");
	$check("yaml_parse int scalar", yaml_parse("42\n") === 42);
	$check("yaml_parse bool scalar", yaml_parse("true\n") === true);
	$check("yaml_parse quoted scalar stays string", yaml_parse("\"42\"\n") === "42");
	$map = yaml_parse("motd: hello\nmax-players: 20\n");
	$check("yaml_parse map untouched", is_array($map) and ($map["motd"] ?? null) === "hello" and (int) ($map["max-players"] ?? 0) === 20);

	// --- 损坏内容:必须备份 + 用默认值 ---
	list($c, $backups, $file) = $load("scalar.yml", "this is not a config map at all\n");
	$check("scalar yml backed up", count($backups) === 1);
	$check("scalar yml backup keeps original", count($backups) === 1 and file_get_contents($backups[0]) === "this is not a config map at all\n");
	$check("scalar yml falls back to defaults", $c->get("motd") === "default-motd");

	list($c, $backups) = $load("list.yml", "- alpha\n- beta\n");
	$check("top-level list yml backed up", count($backups) === 1);
	$check("top-level list yml defaults", $c->get("motd") === "default-motd");

	list($c, $backups) = $load("numeric.yml", "0: alpha\n1: beta\n");
	$check("all-integer-keys yml backed up", count($backups) === 1);

	list($c, $backups) = $load("list.json", "[1, 2, 3]\n");
	$check("top-level list json backed up", count($backups) === 1);

	// --- 合法内容:不备份、不丢值 ---
	list($c, $backups) = $load("valid.yml", "motd: hello\nmax-players: 20\n");
	$check("valid yml no backup", count($backups) === 0);
	$check("valid yml values kept", $c->get("motd") === "hello" and (int) $c->get("max-players") === 20);

	list($c, $backups) = $load("mixed.yml", "0: alpha\nmotd: hello\n");
	$check("mixed int+string keys yml no backup", count($backups) === 0 and $c->get("motd") === "hello");

	list($c, $backups) = $load("empty.yml", "");
	$check("empty yml no backup, defaults", count($backups) === 0 and $c->get("motd") === "default-motd");

	list($c, $backups) = $load("comment.yml", "# just a comment\n");
	$check("comment-only yml no backup, defaults", count($backups) === 0 and $c->get("motd") === "default-motd");

	list($c, $backups) = $load("valid.json", "{\"motd\": \"hello\"}\n");
	$check("valid json no backup", count($backups) === 0 and $c->get("motd") === "hello");

	//ENUM 数字条目合法,不判损坏
	list($c, $backups) = $load("numbers.txt", "123\n456\n", []);
	$check("enum numeric entries no backup", count($backups) === 0 and $c->exists(123) and $c->exists(456));

	foreach(glob($dir . "/*") ?: [] as $f){
		@unlink($f);
	}
	@rmdir($dir);

	echo $fail === 0 ? "ALL PASS\n" : "$fail FAILURES\n";
	exit($fail === 0 ? 0 : 1);
}
