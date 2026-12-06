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
 * PHP 8.6 (NTS, 无 pthreads)下的单线程模拟层。
 * 原则:
 *  - 所有线程协调原语(wait/notify/synchronized)退化为空操作或直接执行
 *  - Thread::start() 不执行 run():CommandReader/RakLibServer/ServerKiller 等
 *    常驻循环线程全部空转(网络与控制台在 shim 模式下不可用)
 *  - Worker::stack() 对 AsyncTask 同步执行 run(),onCompletion 仍由主循环收集
 */

if(!extension_loaded("pthreads") and !extension_loaded("pmmpthread")){

	define("PTHREADS_INHERIT_ALL", 0x00000001);
	define("PTHREADS_INHERIT_NONE", 0x00000002);
	define("PTHREADS_INHERIT_CLASSES", 0x00000004);
	define("PTHREADS_INHERIT_CONSTANTS", 0x00000008);
	define("PTHREADS_INHERIT_FUNCTIONS", 0x00000010);
	define("PTHREADS_INHERIT_INCLUDES", 0x00000020);
	define("PTHREADS_INHERIT_INI", 0x00000040);
	define("PTHREADS_ALLOW_HEADERS", 0x00000100);

	abstract class Collectable{
		public abstract function isGarbage();
		public abstract function setGarbage();
	}

	#[\AllowDynamicProperties]
	class Threaded implements \ArrayAccess, \Countable, \IteratorAggregate{
		protected $_shimData = [];

		public function offsetExists($offset) : bool{
			return isset($this->_shimData[$offset]);
		}

		public function offsetGet($offset) : mixed{
			return $this->_shimData[$offset] ?? null;
		}

		public function offsetSet($offset, $value) : void{
			if($offset === null){
				$this->_shimData[] = $value;
			}else{
				$this->_shimData[$offset] = $value;
			}
		}

		public function offsetUnset($offset) : void{
			unset($this->_shimData[$offset]);
		}

		public function count() : int{
			return count($this->_shimData);
		}

		public function getIterator() : \ArrayIterator{
			//pthreads 语义:遍历对象属性(含私有,与子类一致)+ 通过 []= 加入的容器元素
			$vars = \Closure::bind(function(){
				$v = get_object_vars($this);
				unset($v["_shimData"]);
				return $v;
			}, $this, $this)();
			foreach($this->_shimData as $k => $val){
				$vars[$k] = $val;
			}
			return new \ArrayIterator($vars);
		}

		public function shift(){
			return array_shift($this->_shimData);
		}

		public function pop(){
			return array_pop($this->_shimData);
		}

		public function toArray() : array{
			return $this->_shimData; //保留键:removePath 按键 unset,重排会删错
		}

		public function chunk($size, $preserve = false){
			return array_chunk($this->_shimData, $size, $preserve);
		}

		public function merge($from){
			if(is_array($from)){
				$this->_shimData = array_merge($this->_shimData, $from);
			}elseif($from instanceof Threaded){
				$this->_shimData = array_merge($this->_shimData, $from->_shimData);
			}
			return true;
		}

		public function synchronized(callable $function, ...$args){
			return $function(...$args);
		}

		public function wait($timeout = null){
			return true;
		}

		public function notify(){
			return true;
		}

		public function notifyOne(){
			return true;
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

		public function getRefCount(){
			return 0;
		}

		public function collector($task = null){
			if($task !== null and $task instanceof Collectable){
				$task->setGarbage();
			}
			return true;
		}

		public function collect(?callable $fn = null){
			return 0;
		}
	}

	class Volatile extends Threaded{
	}

	class Thread extends Threaded{
		public static $___current = null;

		public function start(int $options = PTHREADS_INHERIT_ALL){
			return true;
		}

		public function join(int $options = PTHREADS_INHERIT_ALL){
			return true;
		}

		public function quit(){
			return true;
		}

		public function shutdown(){
			return true;
		}

		public function isStarted(){
			return true;
		}

		public function getThreadId(){
			return 0;
		}

		public static function getCurrentThread(){
			return null;
		}
	}

	class Worker extends Thread{
		public function stack($task){
			try{
				$task->run();
			}catch(\Throwable $e){
				if(isset($task->worker) and $task->worker !== null){
					$task->worker->handleException($e);
				}else{
					throw $e;
				}
			}
			return 0;
		}

		public function unstack($task = null){
			return null;
		}

		public function shutdown(){
			return true;
		}
	}

	class ThreadedLogger extends Thread{
	}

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
