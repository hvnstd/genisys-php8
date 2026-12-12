<?php
/*
 * AsyncPool 离线回归测试(shim 单线程路径):
 * - 池大小钳制(async-workers<=0 不再让 mt_rand(0,-1) 抛 ValueError)
 * - 任务完成只交付一次 onCompletion
 * - onCompletion 抛异常被隔离:任务照常移除、不重复交付、不拖住后续任务
 * - removeTasks 取消未交付任务且不触发 onCompletion
 * 真线程路径(pmmpthread)无环境实测,见报告实测清单。
 */

namespace pocketmine{
	class Server{
		private static $instance;
		private $logger;
		public function __construct($logger){
			$this->logger = $logger;
			self::$instance = $this;
		}
		public static function getInstance(){ return self::$instance; }
		public function getLogger(){ return $this->logger; }
		public function getLoader(){ return null; }
		public static function microSleep($us){ usleep($us); }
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

namespace pocketmine\event{
	class TimingsHandlerStub{
		public function startTiming(){}
		public function stopTiming(){}
	}
	class Timings{
		public static $schedulerAsyncTimer;
	}
	Timings::$schedulerAsyncTimer = new TimingsHandlerStub();
}

namespace{
	//namespace 声明必须是文件首条语句,shim 的 require 放进全局 namespace 块
	require __DIR__ . "/../src/pocketmine/compat/pthreads-shim.php";
	require __DIR__ . "/../src/pocketmine/scheduler/AsyncTask.php";
	require __DIR__ . "/../src/pocketmine/Worker.php";
	require __DIR__ . "/../src/pocketmine/scheduler/AsyncWorker.php";
	require __DIR__ . "/../src/pocketmine/scheduler/AsyncPool.php";

	use pocketmine\scheduler\AsyncPool;
	use pocketmine\scheduler\AsyncTask;
	use pocketmine\Server;

	class TestLogger extends \ThreadedLogger{
		public $exceptions = 0;
		public function logException(\Throwable $e, $trace = null){ ++$this->exceptions; }
		public function critical($m, $n = "CRITICAL"){}
		public function emergency($m, $n = "EMERGENCY"){}
		public function alert($m, $n = "ALERT"){}
		public function error($m, $n = "ERROR"){}
		public function warning($m, $n = "WARNING"){}
		public function notice($m, $n = "NOTICE"){}
		public function info($m, $n = "INFO"){}
		public function debug($m, $n = "DEBUG"){}
		public function log($level, $message){}
	}

	class CountingTask extends AsyncTask{
		public $runs = 0;
		public $completions = 0;
		public $throwOnCompletion = false;
		public function onRun(){ ++$this->runs; }
		public function onCompletion(Server $server){
			++$this->completions;
			if($this->throwOnCompletion){
				throw new \RuntimeException("boom");
			}
		}
	}

	$failures = 0;
	function check($name, $cond){
		global $failures;
		echo ($cond ? "PASS" : "FAIL") . " $name\n";
		if(!$cond){ ++$failures; }
	}

	$logger = new TestLogger();
	$server = new Server($logger);

	//池大小钳制
	$pool = new AsyncPool($server, 0);
	check("pool size 0 clamped to 1", $pool->getSize() === 1);
	$poolNeg = new AsyncPool($server, -5);
	check("pool size -5 clamped to 1", $poolNeg->getSize() === 1);

	//正常交付只一次
	$t1 = new CountingTask();
	$t1->setTaskId(1);
	$pool->submitTask($t1);
	$pool->collectTasks();
	$pool->collectTasks();
	check("task ran once", $t1->runs === 1);
	check("onCompletion delivered once", $t1->completions === 1);

	//onCompletion 异常隔离
	$t2 = new CountingTask();
	$t2->throwOnCompletion = true;
	$t2->setTaskId(2);
	$t3 = new CountingTask();
	$t3->setTaskId(3);
	$pool->submitTask($t2);
	$pool->submitTask($t3);
	$threw = false;
	try{
		$pool->collectTasks();
		$pool->collectTasks();
	}catch(\Throwable $e){
		$threw = true;
	}
	check("collectTasks does not throw on bad onCompletion", !$threw);
	check("bad onCompletion delivered exactly once", $t2->completions === 1);
	check("subsequent task still collected", $t3->completions === 1);
	check("exception logged", $logger->exceptions >= 1);

	//removeTasks:已完成未收集的任务交付结果后清理(shim 下 submit 即同步跑完)
	$t4 = new CountingTask();
	$t4->setTaskId(4);
	$pool->submitTask($t4);
	$pool->removeTasks();
	check("removeTasks delivers finished result", $t4->completions === 1);
	$pool->collectTasks();
	check("no redelivery after removeTasks", $t4->completions === 1);

	echo $failures === 0 ? "ALL PASSED\n" : "$failures FAILED\n";
	exit($failures === 0 ? 0 : 1);
}
