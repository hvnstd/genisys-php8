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

namespace pocketmine;

/**
 * This class must be extended by all custom threading classes
 */
abstract class Worker extends \Worker{

	/** @var \ClassLoader */
	protected $classLoader;
	
	protected $isKilled = false;

	public function getClassLoader(){
		return $this->classLoader;
	}

	public function setClassLoader(?\ClassLoader $loader = null){
		if($loader === null){
			$loader = Server::getInstance()->getLoader();
		}
		$this->classLoader = $loader;
	}

	public function registerClassLoader(){
		if(!interface_exists("ClassLoader", false) and defined("\\pocketmine\\PATH")){
			require(\pocketmine\PATH . "src/spl/ClassLoader.php");
			require(\pocketmine\PATH . "src/spl/BaseClassLoader.php");
			require(\pocketmine\PATH . "src/pocketmine/CompatibleClassLoader.php");
		}
		if($this->classLoader !== null){
			$this->classLoader->register(true);
		}
	}

	public function start(int $options = PTHREADS_INHERIT_ALL) : bool{
		if(!$this->isRunning() and !$this->isJoined() and !$this->isTerminated()){
			if($this->getClassLoader() === null){
				$this->setClassLoader();
			}
			$result = parent::start($options);
			if($result){
				ThreadManager::getInstance()?->add($this); //启动成功才登记;子线程内单例为 null
			}
			return $result;
		}

		return false;
	}

	/**
	 * Stops the thread using the best way possible. Try to stop it yourself before calling this.
	 */
	public function quit(){
		$this->isKilled = true;

		//pmmpthread 6.3 实测:Worker 自带 shutdown():bool,空闲 worker 停在
		//pmmpthread_worker_next_task 的 cond_wait 上,notify() 唤不醒它
		//(旧 notify+join 关机必挂死,gdb 实证主线程卡 join)。
		//必须走原生 shutdown() 置关机标志,适配层 shutdown 内含 join。
		if(extension_loaded("pmmpthread")){
			$current = \pmmp\thread\Thread::getCurrentThread();
			if($current !== $this){
				$this->shutdown();
				ThreadManager::getInstance()?->remove($this);
				return;
			}
		}
		$this->synchronized(function(){
			$this->notify();
		});

		//在 worker 线程自身调用 quit 时不能 join 自己,会死锁
		//shim 模式无 pmmp\thread\Thread,且 class_exists 触发的 autoloader 会抛
		//ClassNotFoundException 而非返回 false,必须关 autoload 并兜异常
		$current = null;
		try{
			if(class_exists("\\pmmp\\thread\\Thread", false)){
				$current = \pmmp\thread\Thread::getCurrentThread();
			}
		}catch(\Throwable $e){
		}
		if($current !== $this and !$this->isJoined() and !$this->isTerminated()){
			$this->join();
		}

		ThreadManager::getInstance()?->remove($this);
	}

	public function getThreadName(){
		return (new \ReflectionClass($this))->getShortName();
	}
}
