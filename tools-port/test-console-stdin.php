<?php
/*
 * 控制台 stdin 离线回归测试(shim 单线程 + 非 Windows 路径):
 * 背景:shim 下 Thread::start() 是空操作、CommandReader::run() 永不执行,
 * getLine() 此前只调 Windows FFI 键盘轮询(pollKeyboard),Linux 上
 * msvcrt.dll 加载必失败,管道/重定向喂入的命令永远无人消费
 * (ci.sh 冒烟 version/ms/stop 120s 一条不执行)。
 * 本测试以子进程真实走 STDIN:父进程经管道延迟喂行,断言子进程
 * 秒级逐行拿到、半行不提前交付、EOF 时残行交出。
 */

namespace pocketmine{
	class Server{
		private static $instance;
		public function __construct(){ self::$instance = $this; }
		public static function getInstance(){ return self::$instance; }
		public function getLoader(){ return null; }
	}
	class ThreadManager{
		private static $instance;
		public static function getInstance(){
			if(self::$instance === null){ self::$instance = new self(); }
			return self::$instance;
		}
		public function add($t){}
		public function remove($t){}
	}
}

namespace pocketmine\utils{
	class Utils{
		public static function getOS(){ return "linux"; }
	}
}

namespace{
	if(in_array("--child", $argv ?? [], true)){
		require __DIR__ . "/../src/pocketmine/compat/" . (extension_loaded("pmmpthread") ? "pmmpthread-adapter.php" : "pthreads-shim.php");
		//真实 MainLogger 是 ThreadSafe 派生;stub 必须同样 extends Threaded,
		//否则真线程下存入 CommandReader 属性抛 NonThreadSafeValueError
		eval('namespace pocketmine\\utils; class MainLogger extends \\Threaded{ public function setConsoleCallback($c){} }');
		require __DIR__ . "/../src/pocketmine/Thread.php";
		require __DIR__ . "/../src/pocketmine/command/CommandReader.php";

		new \pocketmine\Server();
		$reader = new \pocketmine\command\CommandReader(new \pocketmine\utils\MainLogger());
		$deadline = microtime(true) + 10;
		$got = 0;
		while(microtime(true) < $deadline and $got < 3){
			$line = $reader->getLine();
			if($line !== null){
				echo "GOT:" . $line . "\n";
				fflush(STDOUT);
				++$got;
			}else{
				usleep(10000); //模拟主循环 tick 间隔
			}
		}
		echo "DONE:" . $got . "\n";
		exit($got === 3 ? 0 : 1);
	}

	$fail = 0;
	$check = function($name, $cond) use (&$fail){
		echo ($cond ? "[ok] " : "[FAIL] ") . $name . "\n";
		if(!$cond){ ++$fail; }
	};

	$proc = proc_open(
		[PHP_BINARY, __FILE__, "--child"],
		[["pipe", "r"], ["pipe", "w"], ["pipe", "w"]],
		$pipes
	);
	if(!is_resource($proc)){
		echo "[FAIL] cannot spawn child\n";
		exit(1);
	}
	stream_set_blocking($pipes[1], false);
	$out = "";
	$waitFor = function($needle, $timeout) use (&$out, $pipes){
		$deadline = microtime(true) + $timeout;
		while(microtime(true) < $deadline){
			$chunk = fread($pipes[1], 8192);
			if($chunk !== false and $chunk !== ""){
				$out .= $chunk;
				if(strpos($out, $needle) !== false){
					return true;
				}
			}else{
				usleep(10000);
			}
		}
		return strpos($out, $needle) !== false;
	};

	//延迟喂入:子进程先空转轮询,命令到达后须秒级交付(此前永不交付)
	usleep(300000);
	fwrite($pipes[0], "version\n");
	fflush($pipes[0]);
	$check("delayed line delivered promptly", $waitFor("GOT:version\n", 2));

	//半行不提前交付,补齐换行后交付
	fwrite($pipes[0], "st");
	fflush($pipes[0]);
	usleep(300000);
	$chunk = fread($pipes[1], 8192);
	if($chunk !== false and $chunk !== ""){ $out .= $chunk; }
	$check("partial line held", strpos($out, "GOT:st") === false);
	fwrite($pipes[0], "op\n");
	fflush($pipes[0]);
	$check("completed line delivered", $waitFor("GOT:stop\n", 2));

	//无换行残行在 EOF 时交出
	fwrite($pipes[0], "tail-no-newline");
	fflush($pipes[0]);
	fclose($pipes[0]);
	$check("EOF residual line delivered", $waitFor("GOT:tail-no-newline\n", 2));
	$check("child finished all lines", $waitFor("DONE:3\n", 2));

	fclose($pipes[1]);
	fclose($pipes[2]);
	$status = proc_close($proc);
	$check("child exit 0", $status === 0);

	echo $fail === 0 ? "ALL PASSED\n" : "$fail FAILED\n";
	exit($fail === 0 ? 0 : 1);
}
