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
 * 依据 ext-pmmpthread 6.3 实测(woe PHP 8.5 ZTS 反射+冒烟)编写,关键事实:
 *  - ThreadSafe 是基类(IteratorAggregate),ThreadSafeArray final 提供 ArrayAccess/Countable
 *  - Runnable(abstract, isRunning/isTerminated/run(): void)→ Thread → Worker
 *  - Worker 自带 shutdown():bool/unstack():?Runnable/collector(Runnable):bool/
 *    collect(?callable):int/stack(Runnable):int;空闲 worker 停在 next_task cond_wait,
 *    notify 唤不醒,必须 shutdown() 才能退出(旧 stubs 误判不存在,关机挂死实证)
 *  - Thread 无 quit/shutdown;start(int $options) 必填,join() 无参;
 *    子线程里 STDIN/STDOUT 常量未定义(CLI 常量不继承),用 php://stdin 局部句柄
 *  - ThreadSafe 属性不可存数组/普通对象/resource,数组默认值构造即 fatal
 *    (shim 状态须 static 持有);Volatile 在此只是 Threaded 别名,
 *    不具备 pthreads 时代"可存普通对象"语义,插件勿按旧语义用
 *  - PTHREADS_* 常量已移至 pmmp\thread\Thread::(INHERIT_NONE=0)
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
			 * 转成线程本地普通数组。必须走迭代器保留稀疏键:旧实现按
			 * 0..count-1 逐个 offsetGet,removePath unset 中间键后读到
			 * 空洞 null 且丢最后一个元素(6.3 实测)。线程内 foreach
			 * ThreadSafeArray 正常(旧记录的 Invalid callback 已不存在)。
			 */
			public function toArray() : array{
				$out = [];
				foreach($this->data as $k => $v){
					$out[$k] = $v;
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
				}elseif($from instanceof Threaded){
					return $this->data->merge($from->toArray());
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
				//注意:quit 只 notify+join,不置任何退出标志——子类循环必须
				//自己查标志/wait 在本对象上,否则 join 挂死(RakLib/MainLogger
				//走各自 shutdown 路径,勿对它们调 quit)
				$this->synchronized(function(){
					$this->notify();
				});
				$current = \pmmp\thread\Thread::getCurrentThread();
				if($current !== $this and $this->isStarted() and !$this->isJoined() and !$this->isTerminated()){
					$this->join();
				}
				return true;
			}

			public function isWorking(){
				return false;
			}

			/**
			 * pthreads 3.x Thread::shutdown() 兼容:通知线程退出并等待。
			 * 不声明返回类型:子类(如 SynapseClient/MainLogger)已有无类型 shutdown() 覆盖。
			 */
			public function shutdown(){
				$this->synchronized(function(){
					$this->notify();
				});
				$current = \pmmp\thread\Thread::getCurrentThread();
				if($current !== $this and !$this->isJoined() and !$this->isTerminated()){
					$this->join();
				}
				return true;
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
			 * pmmpthread 6.3 实测(反射):Worker 自带 shutdown() : bool /
			 * unstack() : ?Runnable / collector(Runnable) : bool / collect(?callable) : int,
			 * 旧适配层按 stubs 误判为不存在,无返回类型的 shutdown 覆盖直接 fatal。
			 * shutdown 语义:置关机标志,worker 跑完已 stack 任务后退出;这里再 join 等它真退
			 * (pocketmine\Worker::quit 走 notify+join,不经此路;自线程调用不 join 防死锁)。
			 */
			public function shutdown() : bool{
				$result = parent::shutdown();
				$current = \pmmp\thread\Thread::getCurrentThread();
				if($current !== $this and $this->isStarted() and !$this->isJoined()){
					$this->join();
				}
				return $result;
			}

			public function unstack() : ?\pmmp\thread\Runnable{
				return parent::unstack();
			}

			/**
			 * 0.14 的 AsyncPool::removeTask 在任务完成后调 collector($task):
			 * 先置 AsyncTask 的 garbage 标志(池的 isGarbage 守卫靠它),再走原生收集。
			 */
			public function collector(\pmmp\thread\Runnable $collectable) : bool{
				if(method_exists($collectable, "setGarbage")){
					$collectable->setGarbage();
				}
				return parent::collector($collectable);
			}

			public function isWorking(){
				return false;
			}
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
		 * handler 只接受字符串函数名/"类::方法"静态 callable:Closure/对象 callable
		 * 不能存 ThreadSafe 属性(抛 NonThreadSafeValueError),传入时明确抛异常而非潜伏炸。
		 */
		class ThreadedLoggerAttachment extends Threaded implements \LoggerAttachment{
			/** @var \LoggerAttachment|null 链上下一个 attachment */
			protected $attachment = null;
			/** @var string|null 函数名或 "类::方法" */
			private $handler = null;
			/** @var bool 是否为 AttachableThreadedLogger 内部包装节点(不出现在 getAttachments 里) */
			private $internal = false;

			public function __construct(?callable $callable = null, $internal = false){
				parent::__construct(); //初始化 Threaded 的内部 ThreadSafeArray
				$this->internal = $internal === true;
				if($callable !== null){
					$this->handler = self::normalizeHandler($callable);
				}
			}

			private static function normalizeHandler(callable $callable) : string{
				if(is_string($callable)){
					return $callable;
				}
				if(is_array($callable) and count($callable) === 2 and is_string($callable[0]) and is_string($callable[1])){
					return $callable[0] . "::" . $callable[1];
				}
				throw new \InvalidArgumentException("ThreadedLoggerAttachment handler must be a function name or static callable string in pmmpthread mode; closures/object callables cannot be stored in ThreadSafe properties. Extend ThreadedLoggerAttachment and override log() instead.");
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
				if(!($attachment instanceof \ThreadedLoggerAttachment)){
					//普通对象存 ThreadSafe 属性抛 NonThreadSafeValueError,明确拒绝
					throw new \InvalidArgumentException("LoggerAttachment must extend ThreadedLoggerAttachment in pmmpthread mode");
				}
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
				if(!($attachment instanceof \ThreadedLoggerAttachment)){
					//普通对象存 ThreadSafe 属性抛 NonThreadSafeValueError,明确拒绝
					throw new \InvalidArgumentException("LoggerAttachment must extend ThreadedLoggerAttachment in pmmpthread mode");
				}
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
			 * 真线程模式只接受字符串/静态 callable,见 ThreadedLoggerAttachment 说明。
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
