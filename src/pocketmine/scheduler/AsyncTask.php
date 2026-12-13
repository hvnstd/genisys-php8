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

use pocketmine\Server;

/**
 * Class used to run async tasks in other threads.
 *
 * WARNING: Do not call PocketMine-MP API methods, or save objects from/on other Threads!!
 */
abstract class AsyncTask extends \Collectable{

	/** @deprecated pthreads 魔法属性,pmmpthread 下恒 null;onRun 内用 Thread::getCurrentThread() */
	public $worker = null;

	private $result = null;
	private $serialized = false;
	private $cancelRun = false;
	/** @var bool run() 入口快照:取消发生在开始前才算跳过执行(运行中/完成后取消不丢结果) */
	private $skippedRun = false;
	/** @var int */
	private $taskId = null;

	private $crashed = false;

	private $isGarbage = false;

	private $isFinished = false;

	/** @var bool onRun() 正在 worker 线程执行中(与 Runnable::isRunning 互补:shim 下后者恒 false) */
	private $running = false;

	/** @var bool 异常已由 worker 的 handleException 记录,避免 collectTasks 重复记 critical */
	private $exceptionLogged = false;

	public function isGarbage() : bool{
		return $this->isGarbage;
	}

	public function setGarbage(){
		$this->isGarbage = true;
	}

	public function isFinished() : bool{
		return $this->isFinished;
	}

	public function isRunning() : bool{
		//真线程:Collectable extends pmmp\thread\Runnable,parent::isRunning() 为真状态;
		//shim:Collectable 提供恒 false 的 isRunning(),靠 $this->running 标志补齐。
		//旧实现硬编码 return false,导致 AsyncPool::removeTask 的守卫恒不成立,
		//关机时可把正在执行的任务抽走并 cleanObject(),结果被丢弃。
		return $this->running === true or parent::isRunning();
	}

	public function hasLoggedException() : bool{
		return $this->exceptionLogged === true;
	}

	public function run() : void{
		if($this->isGarbage){
			//Force-removed while queued: do not resurrect.
			$this->isFinished = true;
			return;
		}
		$this->result = null;
		$this->isFinished = false;
		$this->crashed = false;
		$this->exceptionLogged = false;
		$this->running = true;

		$this->skippedRun = $this->cancelRun === true;
		try{
			if(!$this->skippedRun){
				try{
					$this->onRun();
				}catch(\Throwable $e){
					$this->crashed = true;
					//pthreads 的魔法 worker 属性已移除,用 getCurrentThread 拿到执行本任务的 Worker
					$current = class_exists("\\pmmp\\thread\\Thread", false) ? \pmmp\thread\Thread::getCurrentThread() : null;
					if($current instanceof \pmmp\thread\Worker and method_exists($current, "handleException")){
						$current->handleException($e);
						$this->exceptionLogged = true;
					}
				}
			}
		}finally{
			$this->running = false;
			$this->isFinished = true;
		}
		//$this->setGarbage();
	}

	public function isCrashed(){
		return $this->crashed;
	}

	/**
	 * @return mixed
	 */
	public function getResult(){
		return $this->serialized ? (is_string($this->result) ? unserialize($this->result) : null) : $this->result;
	}

	public function cancelRun(){
		$this->cancelRun = true;
	}

	public function hasCancelledRun(){
		return $this->cancelRun === true;
	}

	/** 取消是否在 run() 开始前生效(即 onRun 被跳过);运行中取消只置标志供 onRun 轮询 */
	public function hasSkippedRun() : bool{
		return $this->skippedRun === true;
	}

	/**
	 * @return bool
	 */
	public function hasResult(){
		return $this->result !== null;
	}

	/**
	 * @param mixed $result
	 * @param bool  $serialize
	 */
	public function setResult($result, $serialize = true){
		if(!$serialize and !is_scalar($result) and $result !== null){
			//ThreadSafe 属性存数组/普通对象在 worker 里抛 NonThreadSafeValueError
			throw new \InvalidArgumentException("AsyncTask result must be scalar/null when not serialized");
		}
		$this->result = $serialize ? serialize($result) : $result;
		$this->serialized = $serialize;
	}

	public function setTaskId($taskId){
		$this->taskId = $taskId;
	}

	public function getTaskId(){
		return $this->taskId;
	}

	/**
	 * Gets something into the local thread store.
	 * You have to initialize this in some way from the task on run
	 *
	 * @param string $identifier
	 * @return mixed
	 */
	public function getFromThreadStore($identifier){
		global $store;
		if($this->isGarbage() or !isset($store) or !is_array($store) or !array_key_exists($identifier, $store)){
			return null;
		}
		return $store[$identifier];
	}

	/**
	 * Saves something into the local thread store.
	 * This might get deleted at any moment.
	 *
	 * @param string $identifier
	 * @param mixed  $value
	 */
	public function saveToThreadStore($identifier, $value){
		global $store;
		if(!$this->isGarbage()){
			if(!isset($store) or !is_array($store)){
				$store = [];
			}
			$store[$identifier] = $value;
		}
	}

	/**
	 * Actions to execute when run
	 *
	 * @return void
	 */
	public abstract function onRun();

	/**
	 * Actions to execute when completed (on main thread)
	 * Implement this if you want to handle the data in your AsyncTask after it has been processed
	 *
	 * @param Server $server
	 *
	 * @return void
	 */
	public function onCompletion(Server $server){

	}

	/**
	 * 失败收口(主线程):onRun 抛异常(crashed)、开始前被取消(skipped)、
	 * 或 worker 终止导致任务丢失时由 AsyncPool 调用,替代 onCompletion。
	 * 有 waiter/队列状态的子类必须在此释放,否则调用方永久卡死。
	 */
	public function onFailure(Server $server){

	}

	public function cleanObject(){
		//清理基类 + 子类全部声明属性(子类常持有 chunk/tiles 等大字符串,
		//旧实现只清基类 6 个,任务对象被池外引用时内存不释放)。
		//注意:
		// - pmmpthread 属性遍历会返回 \0 前缀的 mangled 名,不能靠遍历动态访问;
		//   这里用反射只枚举声明属性名,再经 Closure::bind 以声明类作用域正常赋值,
		//   赋值走 ThreadSafe 的常规写路径(写 null 是线程安全值)。
		// - isGarbage/isFinished/running 不清:保持"已回收、不可复用"语义,
		//   否则 submitTask 的 isGarbage 守卫失效,被清过的任务可被重新提交。
		// - typed 非 nullable 属性写 null 会抛 TypeError,逐个 catch 跳过。
		$keep = ["isGarbage" => true, "isFinished" => true, "running" => true, "skippedRun" => true, "crashed" => true];
		$class = new \ReflectionClass($this);
		while($class !== false){
			$names = [];
			foreach($class->getProperties() as $prop){
				if($prop->isStatic() or $prop->getDeclaringClass()->getName() !== $class->getName()){
					continue;
				}
				if(!isset($keep[$prop->getName()])){
					$names[] = $prop->getName();
				}
			}
			if(count($names) > 0){
				$clean = \Closure::bind(function() use ($names){
					foreach($names as $name){
						try{
							//只清占内存的值(数组/对象/字符串/资源:chunk 数据、tiles 等);
							//标量(int/float/bool)保留——清掉它们不省内存,却会让
							//onCompletion 交付后池外仍持有的任务状态(计数/标志/taskId)
							//全部变 null,交付结果不可再查(test-async-pool 6 FAIL 即此因:
							//任务其实跑了也交付了,事后读 runs/completions 全是 null)
							$value = $this->{$name};
							if(is_int($value) or is_float($value) or is_bool($value) or $value === null){
								continue;
							}
							$this->{$name} = null;
						}catch(\Throwable $e){
							//typed 属性等写不进去的跳过,不中断其余清理
						}
					}
				}, $this, $class->getName());
				if($clean !== null){
					$clean();
				}
			}
			$class = $class->getParentClass();
		}
	}

}
