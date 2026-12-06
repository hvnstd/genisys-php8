<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 *
 *
*/

/*
 * pmmpthread 6.x 兼容层:为 pthreads 3.x 风格的 0.14 代码提供全局类与常量。
 * 依据 ext-pmmpthread 6.3 源码(stubs/)编写,关键事实:
 *  - ThreadSafe 是基类(仅 IteratorAggregate),ThreadSafeArray final 提供 ArrayAccess/Countable
 *  - Runnable(abstract, isRunning/isTerminated/run(): void)→ Thread → Worker
 *  - 无 Volatile/Collectable/Threaded/quit/isWorking;ThreadSafe 属性不可存数组/普通对象
 *  - start(int $options) 必填;PTHREADS_* 常量已移至 pmmp\thread\Thread::
 */

if(extension_loaded("pmmpthread")){

	if(!defined("PTHREADS_INHERIT_ALL")){
		define("PTHREADS_INHERIT_ALL", \pmmp\thread\Thread::INHERIT_ALL);
		define("PTHREADS_INHERIT_NONE", \pmmp\thread\Thread::INHERIT_NONE);
		define("PTHREADS_INHERIT_INI", \pmmp\thread\Thread::INHERIT_INI);
		define("PTHREADS_INHERIT_CONSTANTS", \pmmp\thread\Thread::INHERIT_CONSTANTS);
		define("PTHREADS_INHERIT_FUNCTIONS", \pmmp\thread\Thread::INHERIT_FUNCTIONS);
		define("PTHREADS_INHERIT_INCLUDES", \pmmp\thread\Thread::INHERIT_INCLUDES);
		define("PTHREADS_INHERIT_CLASSES", \pmmp\thread\Thread::INHERIT_CLASSES);
		define("PTHREADS_ALLOW_HEADERS", \pmmp\thread\Thread::ALLOW_HEADERS);
	}

	/**
	 * autoload 桥:pmmpthread 线程里 spl_autoload_register 只接受字符串函数名回调;
	 * 本函数在主线程定义(线程经 INHERIT_FUNCTIONS 继承),loader 实例经
	 * Thread::getSharedGlobals() 跨线程传递。
	 */
	function __compat_autoload($class){
		$loader = \pmmp\thread\Thread::getSharedGlobals()["__compat_loader"] ?? null;
		if($loader !== null){
			$loader->loadClass($class);
		}
	}

	if(!class_exists("Threaded", false)){
		/**
		 * 兼容容器:数组语义(ArrayAccess/Countable/shift/pop/merge)+ 可被 extends。
		 * 数据存内部 ThreadSafeArray(ThreadSafe 属性可存 ThreadSafe 派生对象),
		 * 跨线程可见;元素只允许线程安全值(标量/ThreadSafe 对象)。
		 */
		class Threaded extends \pmmp\thread\ThreadSafe implements \ArrayAccess, \Countable{
			private \pmmp\thread\ThreadSafeArray $data;

			public function __construct(){
				$this->data = \pmmp\thread\ThreadSafeArray::fromArray([]);
			}

			public function offsetExists(mixed $offset) : bool{
				return isset($this->data[$offset]);
			}

			public function offsetGet(mixed $offset) : mixed{
				return $this->data[$offset];
			}

			public function offsetSet(mixed $offset, mixed $value) : void{
				if($offset === null){
					$this->data[] = $value;
				}else{
					$this->data[$offset] = $value;
				}
			}

			public function offsetUnset(mixed $offset) : void{
				unset($this->data[$offset]);
			}

			public function count() : int{
				return count($this->data);
			}

			public function getIterator() : \Iterator{
				return $this->data->getIterator();
			}

			/**
			 * 转成线程本地普通数组(线程里不要用 foreach 遍历 ThreadSafe 容器,
			 * pmmp 的迭代器在线程上下文会抛 "Invalid callback")
			 */
			public function toArray() : array{
				$out = [];
				$n = count($this->data);
				for($i = 0; $i < $n; ++$i){
					$out[$i] = $this->data[$i]; //保留键:removePath 按键 unset
				}
				return $out;
			}

			public function shift(){
				return $this->data->shift();
			}

			public function pop(){
				return $this->data->pop();
			}

			public function chunk($size, $preserve = false){
				return $this->data->chunk($size, $preserve);
			}

			public function merge($from){
				if(is_array($from)){
					return $this->data->merge($from);
				}elseif($from instanceof \pmmp\thread\ThreadSafeArray){
					return $this->data->merge($from);
				}
				return false;
			}

			public function getRefCount(){
				return 0;
			}

			public function collector($task = null){
				if($task !== null and method_exists($task, "setGarbage")){
					$task->setGarbage();
				}
				return true;
			}

			public function collect(?callable $fn = null){
				return 0;
			}

			public function isRunning(){
				return false;
			}

			public function isTerminated(){
				return false;
			}

			public function isJoined(){
				return true;
			}

			public function isWorking(){
				return false;
			}

			public function synchronized($function, ...$args) : mixed{
				return parent::synchronized(\Closure::fromCallable($function), ...$args);
			}
		}
	}

	if(!class_exists("Volatile", false)){
		class Volatile extends Threaded{
		}
	}

	/**
	 * AsyncTask 的基类:替代旧 "extends \Threaded implements \Collectable"。
	 * extends pmmp\thread\Runnable 使任务可被 Worker::stack() 接受;
	 * isRunning/isTerminated 由 Runnable 提供(真异步语义)。
	 */
	if(!class_exists("Collectable", false)){
		abstract class Collectable extends \pmmp\thread\Runnable{
			abstract public function isGarbage();
			abstract public function setGarbage();
		}
	}

	if(!class_exists("Thread", false)){
		abstract class Thread extends \pmmp\thread\Thread{
			/**
			 * pthreads 3.x 的 quit() 兼容:通知 + 等待退出。
			 * pmmpthread 无 quit,用 notify + join 等价实现。
			 */
			public function quit(){
				$this->notify();
				if(!$this->isJoined()){
					$this->join();
				}
				return true;
			}

			public function isWorking(){
				return false;
			}

			public function start(int $options = PTHREADS_INHERIT_ALL) : bool{
				return parent::start($options);
			}
		}
	}

	if(!class_exists("Worker", false)){
		class Worker extends \pmmp\thread\Worker{
			public function start(int $options = PTHREADS_INHERIT_ALL) : bool{
				return parent::start($options);
			}

			/**
			 * 0.14 的 AsyncPool::removeTask 在任务完成后调 collector($task);
			 * pmmpthread 中任务收集走 collect(callable),这里保持调用兼容。
			 */
			public function collector($collectable = null) : bool{
				if($collectable !== null and method_exists($collectable, "setGarbage")){
					$collectable->setGarbage();
					return true;
				}
				return parent::collector();
			}

			public function isWorking(){
				return false;
			}
		}
	}

	/**
	 * ThreadedLogger 家族:pmmpthread 不提供,基于兼容 Threaded 自实现。
	 */
	if(!class_exists("ThreadedLogger", false)){
		//必须可启动(logger 本身是线程),继承 Thread 而非 Threaded
		class ThreadedLogger extends Thread{
			public function run() : void{
				//默认空实现;MainLogger 覆盖自己的写盘循环
			}
		}
	}

	if(!class_exists("ThreadedLoggerAttachment", false)){
		class ThreadedLoggerAttachment extends Threaded{
			private $callable;

			public function __construct(?callable $callable = null){
				$this->callable = $callable;
			}

			public function call($level, $message){
				if($this->callable !== null){
					($this->callable)($level, $message);
				}
			}
		}
	}

	if(!class_exists("AttachableThreadedLogger", false)){
		class AttachableThreadedLogger extends ThreadedLogger{
			protected $attachment = null;

			public function attachHandler(callable $callable){
				$this->attachment = new ThreadedLoggerAttachment($callable);
			}

			public function detachHandler(){
				$this->attachment = null;
			}
		}
	}
}
