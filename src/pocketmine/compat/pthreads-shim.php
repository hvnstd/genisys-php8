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

		//与真线程 Runnable 对齐:shim 同步执行,任务不在"运行中"状态被外部观察到,
		//AsyncTask 用自有 $running 标志补齐;isTerminated 恒 false,完成判定走 isFinished/isCrashed
		public function isRunning() : bool{
			return false;
		}

		public function isTerminated() : bool{
			return false;
		}
	}

	#[\AllowDynamicProperties]
	class Threaded implements \ArrayAccess, \Countable, \IteratorAggregate{
		protected $_shimData = [];

		public function __construct(){
		}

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

	/**
	 * ThreadedLogger 家族:pmmpthread 不提供,基于兼容 Thread/Threaded 自实现,
	 * API 对齐 src/spl/ 原版(Logger/LoggerAttachment/AttachableLogger 接口 +
	 * attachment 链),使插件旧 API(addAttachment 等)不 fatal、MainLogger 是 instanceof \Logger。
	 * 接口文件在 autoloader 注册前就需要,故在此显式 require(预加载后 autoload 不会重复触发)。
	 */
	foreach(["Logger", "LoggerAttachment", "AttachableLogger"] as $__compat_iface){
		if(!interface_exists($__compat_iface, false)){
			$__compat_file = __DIR__ . "/../../spl/" . $__compat_iface . ".php";
			if(file_exists($__compat_file)){
				require_once $__compat_file;
			}
		}
	}
	unset($__compat_iface, $__compat_file);

	if(!class_exists("ThreadedLogger", false)){
		//必须可启动(logger 本身是线程),继承 Thread 而非 Threaded;
		//abstract + implements \Logger 与 spl 原版一致,具体日志方法由 MainLogger 实现
		abstract class ThreadedLogger extends Thread implements \Logger{
			public function run() : void{
				//默认空实现;MainLogger 覆盖自己的写盘循环
			}
		}
	}

	if(!class_exists("ThreadedLoggerAttachment", false)){
		/**
		 * spl 原版为 abstract、靠子类覆盖 log();这里保持可实例化以兼容
		 * attachHandler(callable) 旧用法,log() 默认转发给构造时传入的 handler。
		 * shim 单线程下 handler 可为任意 callable;真线程模式限制见适配层版本。
		 */
		class ThreadedLoggerAttachment extends Threaded implements \LoggerAttachment{
			/** @var \LoggerAttachment|null 链上下一个 attachment */
			protected $attachment = null;
			/** @var callable|null shim 单线程可直接存 Closure/对象 callable */
			private $handler = null;
			/** @var bool 是否为 AttachableThreadedLogger 内部包装节点(不出现在 getAttachments 里) */
			private $internal = false;

			public function __construct(?callable $callable = null, $internal = false){
				parent::__construct(); //与真线程版统一:初始化 Threaded 内部容器
				$this->internal = $internal === true;
				if($callable !== null){
					$this->handler = self::normalizeHandler($callable);
				}
			}

			private static function normalizeHandler(callable $callable){
				//shim 单线程模拟:Closure/对象 callable 可直接存属性;
				//真线程模式见 pmmpthread-adapter.php,只接受字符串/静态 callable
				return $callable;
			}

			public function isInternal() : bool{
				return $this->internal === true;
			}

			public function log($level, $message){
				if($this->handler !== null and is_callable($this->handler)){
					$handler = $this->handler;
					$handler($level, $message);
				}
			}

			public function call($level, $message){
				$this->log($level, $message);
				if($this->attachment instanceof \ThreadedLoggerAttachment){
					$this->attachment->call($level, $message);
				}elseif($this->attachment instanceof \LoggerAttachment){
					$this->attachment->log($level, $message);
				}
			}

			public function addAttachment(\LoggerAttachment $attachment){
				if($this->attachment instanceof \ThreadedLoggerAttachment){
					$this->attachment->addAttachment($attachment);
				}elseif($this->attachment instanceof \LoggerAttachment){
					//链尾是普通 LoggerAttachment 时,用内部节点续链
					$node = new \ThreadedLoggerAttachment(null, true);
					$node->attachment = $this->attachment;
					$node->addAttachment($attachment);
					$this->attachment = $node;
				}else{
					$this->attachment = $attachment;
				}
			}

			public function removeAttachment(\LoggerAttachment $attachment){
				if($this->attachment === $attachment){
					$children = $attachment instanceof \ThreadedLoggerAttachment ? $attachment->getAttachments() : [];
					if($attachment instanceof \ThreadedLoggerAttachment){
						$attachment->removeAttachments(); //摘除后清掉其链,防日后重新 add 时重复
					}
					$this->attachment = null;
					foreach($children as $child){
						$this->addAttachment($child);
					}
				}elseif($this->attachment instanceof \ThreadedLoggerAttachment){
					$this->attachment->removeAttachment($attachment);
				}
			}

			public function removeAttachments(){
				if($this->attachment instanceof \ThreadedLoggerAttachment){
					$this->attachment->removeAttachments();
				}
				$this->attachment = null;
			}

			/** @return \LoggerAttachment[] */
			public function getAttachments(){
				$attachments = [];
				if($this->attachment instanceof \ThreadedLoggerAttachment){
					if(!$this->attachment->isInternal()){
						$attachments[] = $this->attachment;
					}
					$attachments = array_merge($attachments, $this->attachment->getAttachments());
				}elseif($this->attachment instanceof \LoggerAttachment){
					$attachments[] = $this->attachment;
				}
				return $attachments;
			}
		}
	}

	if(!class_exists("AttachableThreadedLogger", false)){
		abstract class AttachableThreadedLogger extends ThreadedLogger implements \AttachableLogger{
			/** @var \ThreadedLoggerAttachment|null 链头(MainLogger::send 靠 instanceof 判断后 call()) */
			protected $attachment = null;
			/** @var \ThreadedLoggerAttachment|null attachHandler 创建的节点,供 detachHandler 精确移除 */
			private $handlerAttachment = null;

			public function addAttachment(\LoggerAttachment $attachment){
				if($this->attachment instanceof \ThreadedLoggerAttachment){
					$this->attachment->addAttachment($attachment);
				}elseif($attachment instanceof \ThreadedLoggerAttachment){
					$this->attachment = $attachment;
				}else{
					//普通 LoggerAttachment 作链头时 MainLogger 不会 call 它,包一层内部节点
					$node = new \ThreadedLoggerAttachment(null, true);
					$node->addAttachment($attachment);
					$this->attachment = $node;
				}
			}

			public function removeAttachment(\LoggerAttachment $attachment){
				if($this->handlerAttachment === $attachment){
					$this->handlerAttachment = null;
				}
				if($this->attachment === $attachment){
					$children = $attachment instanceof \ThreadedLoggerAttachment ? $attachment->getAttachments() : [];
					if($attachment instanceof \ThreadedLoggerAttachment){
						$attachment->removeAttachments(); //摘除后清掉其链,防日后重新 add 时重复
					}
					$this->attachment = null;
					foreach($children as $child){
						$this->addAttachment($child);
					}
				}elseif($this->attachment instanceof \ThreadedLoggerAttachment){
					$this->attachment->removeAttachment($attachment);
				}
			}

			public function removeAttachments(){
				if($this->attachment instanceof \ThreadedLoggerAttachment){
					$this->attachment->removeAttachments();
				}
				$this->attachment = null;
				$this->handlerAttachment = null;
			}

			/** @return \LoggerAttachment[] */
			public function getAttachments(){
				if($this->attachment instanceof \ThreadedLoggerAttachment){
					$attachments = $this->attachment->isInternal() ? [] : [$this->attachment];
					return array_merge($attachments, $this->attachment->getAttachments());
				}
				return [];
			}

			/**
			 * 兼容旧 compat API:以 callable 形式挂 handler。
			 * shim 下任意 callable 均可;真线程模式限制见适配层版本。
			 */
			public function attachHandler(callable $callable){
				$attachment = new \ThreadedLoggerAttachment($callable);
				$this->handlerAttachment = $attachment;
				$this->addAttachment($attachment);
			}

			public function detachHandler(){
				if($this->handlerAttachment !== null){
					$this->removeAttachment($this->handlerAttachment);
				}
			}
		}
	}
}
