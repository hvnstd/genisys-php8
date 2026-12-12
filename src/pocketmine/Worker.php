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
		if(!interface_exists("ClassLoader", false)){
			require(\pocketmine\PATH . "src/spl/ClassLoader.php");
			require(\pocketmine\PATH . "src/spl/BaseClassLoader.php");
			require(\pocketmine\PATH . "src/pocketmine/CompatibleClassLoader.php");
		}
		if($this->classLoader !== null){
			$this->classLoader->register(true);
		}
	}

	public function start(int $options = PTHREADS_INHERIT_ALL) : bool{
		ThreadManager::getInstance()->add($this);

		if(!$this->isRunning() and !$this->isJoined() and !$this->isTerminated()){
			if($this->getClassLoader() === null){
				$this->setClassLoader();
			}
			return parent::start($options);
		}

		return false;
	}

	/**
	 * Stops the thread using the best way possible. Try to stop it yourself before calling this.
	 */
	public function quit(){
		$this->isKilled = true;

		//pmmpthread 的 Worker 没有 pthreads 3.x 的 shutdown()/unstack(),
		//旧实现真线程关机时第一步就可能 Error: Call to undefined method。
		//与 pm5 参考实现(CommonThreadPartsTrait::quit)对齐:notify + join,
		//等已 stack 的任务跑完、worker 循环退出后再返回。
		//pmmpthread 的 notify 必须在 synchronized 内调用,否则唤醒可能丢失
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

		ThreadManager::getInstance()->remove($this);
	}

	public function getThreadName(){
		return (new \ReflectionClass($this))->getShortName();
	}
}
