<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 *
 *
*/

namespace pocketmine\scheduler;

use pocketmine\event\Timings;
use pocketmine\Server;

class AsyncPool{

	/** @var Server */
	private $server;

	protected $size;

	/** @var AsyncTask[] */
	private $tasks = [];
	/** @var int[] */
	private $taskWorkers = [];

	/** @var AsyncWorker[] */
	private $workers = [];
	/** @var int[] */
	private $workerUsage = [];

	public function __construct(Server $server, $size){
		$this->server = $server;
		//配置 async-workers<=0 或非数字时钳到 1:池大小 0 会让 submitTask 的
		//mt_rand(0, -1) 在 PHP 8 直接抛 ValueError,整个异步子系统不可用
		$this->size = max(1, (int) $size);

		for($i = 0; $i < $this->size; ++$i){
			$this->workerUsage[$i] = 0;
			$this->workers[$i] = new AsyncWorker($this->server->getLogger(), $i + 1);
			$this->workers[$i]->setClassLoader($this->server->getLoader());
			$this->workers[$i]->start();
		}
	}

	public function getSize(){
		return $this->size;
	}

	public function increaseSize($newSize){
		$newSize = (int) $newSize;
		if($newSize > $this->size){
			for($i = $this->size; $i < $newSize; ++$i){
				$this->workerUsage[$i] = 0;
				$this->workers[$i] = new AsyncWorker($this->server->getLogger(), $i + 1);
				$this->workers[$i]->setClassLoader($this->server->getLoader());
				$this->workers[$i]->start();
			}
			$this->size = $newSize;
			//新 worker 的 thread store 为空:给它补发全部 Level 的生成器注册,
			//否则落到新 worker 的 Generation/Population 任务必然 state=false 白死一次
			foreach($this->server->getLevels() as $level){
				$level->registerGenerator();
			}
		}
	}

	public function submitTaskToWorker(AsyncTask $task, $worker){
		if(isset($this->tasks[$task->getTaskId()]) or $task->isGarbage()){
			//静默丢弃会让调用方以为已提交、onCompletion/onFailure 永不来
			$this->server->getLogger()->warning("AsyncTask " . (new \ReflectionClass($task))->getShortName() . " dropped: duplicate taskId or already garbage");
			if(!isset($this->tasks[$task->getTaskId()])){
				$this->deliverFailure($task);
			}
			return;
		}

		$worker = (int) $worker;
		if($worker < 0 or $worker >= $this->size){
			throw new \InvalidArgumentException("Invalid worker $worker");
		}

		$this->ensureWorkerAlive($worker);

		$this->tasks[$task->getTaskId()] = $task;
		$this->taskWorkers[$task->getTaskId()] = $worker;

		try{
			$this->workers[$worker]->stack($task);
		}catch(\Throwable $e){
			//stack 失败(worker 已终止等)必须回滚登记,否则任务永远留在池里:
			//既不 finished 也不 terminated,collectTasks 永不回收,结果丢失且泄漏
			unset($this->tasks[$task->getTaskId()]);
			unset($this->taskWorkers[$task->getTaskId()]);
			$this->deliverFailure($task);
			$task->setGarbage();
			$this->server->getLogger()->logException($e);
			return;
		}
		$this->workerUsage[$worker]++;
	}

	public function submitTask(AsyncTask $task){
		if(isset($this->tasks[$task->getTaskId()]) or $task->isGarbage()){
			//静默丢弃会让调用方以为已提交、onCompletion/onFailure 永不来
			$this->server->getLogger()->warning("AsyncTask " . (new \ReflectionClass($task))->getShortName() . " dropped: duplicate taskId or already garbage");
			if(!isset($this->tasks[$task->getTaskId()])){
				$this->deliverFailure($task);
			}
			return;
		}

		$selectedWorker = mt_rand(0, $this->size - 1);
		$selectedTasks = $this->workerUsage[$selectedWorker];
		for($i = 0; $i < $this->size; ++$i){
			if($this->workerUsage[$i] < $selectedTasks){
				$selectedWorker = $i;
				$selectedTasks = $this->workerUsage[$i];
			}
		}

		$this->submitTaskToWorker($task, $selectedWorker);
	}

	/**
	 * worker 线程死亡恢复:真线程下 worker 因 fatal/OOM 终止后,
	 * 旧实现从不替换,submitTask 还会因 usage 最低把新任务继续塞给死 worker,
	 * 任务全部丢失、区块生成停摆。检测到终止即原地重生同编号 worker,
	 * 其上未完成的任务重投到新 worker(任务 run() 会重置状态标志;
	 * 区块生成/FileWrite/压缩均为幂等,重复执行的副作用可接受,
	 * 远好于结果永不交付)。shim 下 isTerminated 恒 false,此路径不触发。
	 * 注意:重生 worker 的 thread store 为空,GenerationTask 会以 state=false
	 * 完成并触发 Level::registerGenerator() 自愈重注册。
	 */
	private function ensureWorkerAlive($worker){
		if(!isset($this->workers[$worker]) or !$this->workers[$worker]->isTerminated()){
			return;
		}
		$this->server->getLogger()->critical("Asynchronous worker #" . ($worker + 1) . " terminated unexpectedly, respawning");
		$orphans = [];
		foreach($this->taskWorkers as $taskId => $w){
			if($w === $worker and isset($this->tasks[$taskId]) and !$this->tasks[$taskId]->isFinished()){
				$orphans[] = $this->tasks[$taskId];
			}
		}
		$this->workers[$worker] = new AsyncWorker($this->server->getLogger(), $worker + 1);
		$this->workers[$worker]->setClassLoader($this->server->getLoader());
		$this->workers[$worker]->start();
		//新 worker store 为空:先补发全部 Level 生成器注册再重投孤儿,
		//FIFO 保证注册先于孤儿执行,Generation/Population 不再 state=false
		foreach($this->server->getLevels() as $level){
			$level->registerGenerator();
		}
		foreach($orphans as $task){
			try{
				$this->workers[$worker]->stack($task);
			}catch(\Throwable $e){
				$this->server->getLogger()->logException($e);
				$this->deliverFailure($task);
				$this->removeTask($task, true);
			}
		}
	}

	/**
	 * 从池中移除任务并清理。任务仍在 worker 上执行时(且非 $force)拒绝移除,
	 * 保持其在池中,等 collectTasks/removeTasks 在其真正结束后处理;
	 * 旧实现先 setGarbage() 再检查 isGarbage(),守卫恒不成立,
	 * 会把正在跑的任务抽走 cleanObject(),onCompletion 永不触发、结果丢失。
	 *
	 * @return bool 是否已移除
	 */
	private function removeTask(AsyncTask $task, $force = false){
		if(!$force and $task->isRunning()){
			return false;
		}

		$task->setGarbage();

		if(isset($this->taskWorkers[$task->getTaskId()])){
			$worker = $this->taskWorkers[$task->getTaskId()];
			if(isset($this->workerUsage[$worker]) and $this->workerUsage[$worker] > 0){
				$this->workerUsage[$worker]--;
			}
			if(isset($this->workers[$worker])){
				$this->workers[$worker]->collector($task);
			}
		}

		unset($this->tasks[$task->getTaskId()]);
		unset($this->taskWorkers[$task->getTaskId()]);

		$task->cleanObject();
		return true;
	}

	/**
	 * 关机/取消全部任务:尚未开始的取消执行;已经在 worker 上跑的等它真正结束,
	 * 并把结果经 onCompletion 交付(不丢区块生成/压缩结果),然后才清理。
	 * 单个任务卡死超过时限则强制移除并记 critical,避免关机无限挂起。
	 */
	public function removeTasks(){
		foreach($this->tasks as $task){
			//只取消尚未跑完的:已完成的任务 isRunning 同样为 false,
			//旧实现无差别 cancelRun 会让下面 deliverCompletion 跳过交付,
			//关机时区块生成/压缩结果被白白丢弃,与本方法注释承诺相反
			if(!$task->isRunning() and !$task->isFinished()){
				$task->cancelRun();
			}
		}

		$deadline = microtime(true) + 30.0;
		while(count($this->tasks) > 0){
			if(count($this->tasks) === 0){
			return;
		}
		foreach(array_values($this->tasks) as $task){
				if($task->isRunning()){
					continue;
				}
				if(!$task->isFinished()){
					//onCompletion 期间新提交的任务也一并取消,避免等到超时
					$task->cancelRun();
				}
				if($task->isFinished() and !$task->isCrashed() and !$task->hasSkippedRun()){
					$this->deliverCompletion($task);
					$this->removeTask($task);
				}elseif($task->isFinished() and $task->hasSkippedRun() and !$task->isCrashed()){
					$this->deliverFailure($task);
					$this->removeTask($task);
				}elseif($task->isTerminated() or $task->isCrashed()){
					if($task->isCrashed() and !$task->hasLoggedException()){
						$this->server->getLogger()->critical("Could not execute asynchronous task " . (new \ReflectionClass($task))->getShortName() . ": Task crashed");
					}
					$this->deliverFailure($task);
					$this->removeTask($task, true);
				}elseif($task->hasCancelledRun()){
					//已取消且未在运行:可能还没被 worker 取走,run() 会直接跳过 onRun;
					//等它被取走并置 isFinished,超时兜底见下
					continue;
				}
			}

			if(count($this->tasks) === 0){
				break;
			}
			if(microtime(true) >= $deadline){
				foreach(array_values($this->tasks) as $task){
					$this->server->getLogger()->critical("Force-removing asynchronous task " . (new \ReflectionClass($task))->getShortName() . " after waiting 30s in removeTasks()");
					$task->cancelRun();
					$this->deliverFailure($task);
					$this->removeTask($task, true);
				}
				break;
			}
			Server::microSleep(25000);
		}

		for($i = 0; $i < $this->size; ++$i){
			$this->workerUsage[$i] = 0;
		}

		$this->taskWorkers = [];
		$this->tasks = [];
	}

	/**
	 * onCompletion 异常隔离:旧实现直接调用,回调抛异常时任务永不移除,
	 * 每 tick 重复触发 onCompletion(副作用重复执行)且 collectTasks 后续任务全被拖住。
	 */
	private function deliverCompletion(AsyncTask $task){
		//只跳过"开始前被取消"的:运行中/完成窗口内 cancelRun 不丢已算出的结果
		if($task->hasSkippedRun()){
			return;
		}
		try{
			$task->onCompletion($this->server);
		}catch(\Throwable $e){
			$this->server->getLogger()->logException($e);
			//Completion blew up before releasing queues/waiters:
			//route through onFailure (implementations are idempotent).
			$this->deliverFailure($task);
		}
	}

	/** 失败收口:crash/开始前取消/worker 终止时给子类释放 waiter 与队列状态的机会 */
	private function deliverFailure(AsyncTask $task){
		try{
			$task->onFailure($this->server);
		}catch(\Throwable $e){
			$this->server->getLogger()->logException($e);
		}
	}

	public function collectTasks(){
		Timings::$schedulerAsyncTimer->startTiming();
		try{
			$this->collectTasksInternal();
		}finally{
			Timings::$schedulerAsyncTimer->stopTiming();
		}
	}

	private function collectTasksInternal(){
		for($i = 0; $i < $this->size; ++$i){
			$this->ensureWorkerAlive($i);
		}

		foreach(array_values($this->tasks) as $task){
			if($task->isFinished() and !$task->isRunning() and !$task->isCrashed() and !$task->hasSkippedRun()){

				$this->deliverCompletion($task);

				$this->removeTask($task);
			}elseif($task->isFinished() and !$task->isRunning() and $task->hasSkippedRun() and !$task->isCrashed()){
				$this->deliverFailure($task);
				$this->removeTask($task);
			}elseif(!$task->isRunning() and ($task->isTerminated() or $task->isCrashed())){
				//异常详情已由 worker 的 handleException 记录时不再重复记 critical
				if($task->isCrashed() and !$task->hasLoggedException()){
					$this->server->getLogger()->critical("Could not execute asynchronous task " . (new \ReflectionClass($task))->getShortName() . ": Task crashed");
				}
				$this->deliverFailure($task);
				$this->removeTask($task, true);
			}
		}
	}
}
