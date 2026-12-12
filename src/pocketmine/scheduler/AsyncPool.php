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
		$this->size = (int) $size;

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
		}
	}

	public function submitTaskToWorker(AsyncTask $task, $worker){
		if(isset($this->tasks[$task->getTaskId()]) or $task->isGarbage()){
			return;
		}

		$worker = (int) $worker;
		if($worker < 0 or $worker >= $this->size){
			throw new \InvalidArgumentException("Invalid worker $worker");
		}

		$this->tasks[$task->getTaskId()] = $task;

		$this->workers[$worker]->stack($task);
		$this->workerUsage[$worker]++;
		$this->taskWorkers[$task->getTaskId()] = $worker;
	}

	public function submitTask(AsyncTask $task){
		if(isset($this->tasks[$task->getTaskId()]) or $task->isGarbage()){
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
			if(!$task->isRunning()){
				$task->cancelRun();
			}
		}

		$deadline = microtime(true) + 30.0;
		while(count($this->tasks) > 0){
			foreach(array_values($this->tasks) as $task){
				if($task->isRunning()){
					continue;
				}
				if(!$task->isFinished()){
					//onCompletion 期间新提交的任务也一并取消,避免等到超时
					$task->cancelRun();
				}
				if($task->isFinished() and !$task->isCrashed()){
					if(!$task->hasCancelledRun()){
						$task->onCompletion($this->server);
					}
					$this->removeTask($task);
				}elseif($task->isTerminated() or $task->isCrashed()){
					if($task->isCrashed() and !$task->hasLoggedException()){
						$this->server->getLogger()->critical("Could not execute asynchronous task " . (new \ReflectionClass($task))->getShortName() . ": Task crashed");
					}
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

	public function collectTasks(){
		Timings::$schedulerAsyncTimer->startTiming();

		foreach(array_values($this->tasks) as $task){
			if($task->isFinished() and !$task->isRunning() and !$task->isCrashed()){

				if(!$task->hasCancelledRun()){
					$task->onCompletion($this->server);
				}

				$this->removeTask($task);
			}elseif(!$task->isRunning() and ($task->isTerminated() or $task->isCrashed())){
				//异常详情已由 worker 的 handleException 记录时不再重复记 critical
				if($task->isCrashed() and !$task->hasLoggedException()){
					$this->server->getLogger()->critical("Could not execute asynchronous task " . (new \ReflectionClass($task))->getShortName() . ": Task crashed");
				}
				$this->removeTask($task, true);
			}
		}

		Timings::$schedulerAsyncTimer->stopTiming();
	}
}
