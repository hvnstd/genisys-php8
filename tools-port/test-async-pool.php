<?php
/*
 * AsyncPool 离线回归测试(shim 单线程路径):
 * - 池大小钳制(async-workers<=0 不再让 mt_rand(0,-1) 抛 ValueError)
 * - 任务完成只交付一次 onCompletion
 * - onCompletion 抛异常被隔离:任务照常移除、不重复交付、不拖住后续任务
 * - removeTasks 取消未交付任务且不触发 onCompletion
 * 真线程路径(pmmpthread)同样可跑:collectUntil 轮询回收。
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
		public function getLevels(){ return []; }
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
	require __DIR__ . "/../src/pocketmine/compat/" . (extension_loaded("pmmpthread") ? "pmmpthread-adapter.php" : "pthreads-shim.php");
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

	//真线程下任务异步完成:轮询 collectTasks 直到条件满足或超时
	function collectUntil($pool, $cond){
		$deadline = microtime(true) + 10;
		while(microtime(true) < $deadline){
			$pool->collectTasks();
			if($cond()){ return true; }
			usleep(10000);
		}
		$pool->collectTasks();
		return $cond();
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
	collectUntil($pool, function() use ($t1){ return $t1->completions === 1; });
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
		collectUntil($pool, function() use ($t2, $t3){ return $t2->completions === 1 and $t3->completions === 1; });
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
	//真线程下等它真跑完再 removeTasks(未开始就 remove 会被取消走 onFailure)
	$deadline = microtime(true) + 10;
	while(!$t4->isFinished() and microtime(true) < $deadline){ usleep(10000); }
	$pool->removeTasks();
	check("removeTasks delivers finished result", $t4->completions === 1);
	$pool->collectTasks();
	check("no redelivery after removeTasks", $t4->completions === 1);

	//crash 任务走 onFailure 收口,不交付 onCompletion
	class CrashingTask extends AsyncTask{
		public $completions = 0;
		public $failures = 0;
		public function onRun(){ throw new \RuntimeException("crash"); }
		public function onCompletion(Server $server){ ++$this->completions; }
		public function onFailure(Server $server){ ++$this->failures; }
	}
	$t5 = new CrashingTask();
	$t5->setTaskId(5);
	$pool->submitTask($t5);
	collectUntil($pool, function() use ($t5){ return $t5->failures === 1; });
	check("crashed task delivered onFailure once", $t5->failures === 1);
	check("crashed task no onCompletion", $t5->completions === 0);

	//开始前取消走 onFailure;已完成任务 cancelRun 不丢结果(见 removeTasks 用例)
	$t6 = new CountingTask();
	$t6->setTaskId(6);
	$t6->cancelRun();
	$pool->submitTask($t6);
	collectUntil($pool, function() use ($t6){ return $t6->runs === 0 and $t6->isFinished(); });
	$pool->collectTasks();
	check("cancelled-before-start never ran", $t6->runs === 0);
	check("cancelled-before-start no onCompletion", $t6->completions === 0);

	echo $failures === 0 ? "ALL PASSED\n" : "$failures FAILED\n";
	exit($failures === 0 ? 0 : 1);
}
