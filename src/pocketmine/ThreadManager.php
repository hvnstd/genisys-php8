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
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 *
 *
*/

namespace pocketmine;

/**
 * Manages worker threads registered with the server.
 *
 * pmmpthread 迁移说明:不再继承 \Volatile——本类只在主线程读写,
 * Thread 对象引用在同进程内天然可见,普通 PHP 数组即可;
 * 原写法(动态属性存对象)依赖 pthreads 的对象共享魔法,pmmpthread 已移除。
 */
class ThreadManager{

	/** @var ThreadManager */
	private static $instance = null;

	/** @var Thread[]|Worker[] */
	private $threads = [];

	public static function init(){
		self::$instance = new ThreadManager();
	}

	/**
	 * @return ThreadManager
	 */
	public static function getInstance(){
		return self::$instance;
	}

	private function __construct(){
	}

	/**
	 * @param Worker|Thread $thread
	 */
	public function add($thread){
		if($thread instanceof Thread or $thread instanceof Worker){
			$this->threads[spl_object_id($thread)] = $thread;
		}
	}

	/**
	 * @param Worker|Thread $thread
	 */
	public function remove($thread){
		if($thread instanceof Thread or $thread instanceof Worker){
			unset($this->threads[spl_object_id($thread)]);
		}
	}

	/**
	 * @return Worker[]|Thread[]
	 */
	public function getAll(){
		//自然终止的线程(RCON bind 失败/ServerKiller 跑完)不自动 remove,
		//枚举时过滤并清掉,防死引用积累、关机对死线程重复 quit
		foreach($this->threads as $id => $thread){
			if($thread->isTerminated()){
				unset($this->threads[$id]);
			}
		}
		return $this->threads;
	}
}
