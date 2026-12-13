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

namespace pocketmine\utils;

use pocketmine\Thread;

class ServerKiller extends Thread{

	public $time;
	private $cancelled = false;

	public function __construct($time = 15){
		$this->time = $time;
	}

	public function run() : void{
		$deadline = microtime(true) + max(1, (int) $this->time);
		//wait 循环到截止:单次 wait 被 spurious wakeup/外部 notify 唤醒就退出不再武装
		while(!$this->cancelled and microtime(true) < $deadline){
			$remaining = (int) (($deadline - microtime(true)) * 1000000);
			if($remaining <= 0){
				break;
			}
			$this->synchronized(function() use ($remaining){
				$this->wait($remaining);
			});
		}
		if(!$this->cancelled and microtime(true) >= $deadline){
			echo "\nTook too long to stop, server was killed forcefully!\n";
			@\pocketmine\kill(getmypid());
		}
	}

	public function quit(){
		//看门狗在 quit 循环开始前启动、自身也在 ThreadManager 里:
		//quit 必须能取消它,否则 join 等满截止时间后它把正常停机强杀
		$this->cancelled = true;
		$this->synchronized(function(){
			$this->notify();
		});
		parent::quit();
	}

	public function getThreadName(){
		return "Server Killer";
	}
}
