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

namespace pocketmine\command;

use pocketmine\Thread;
use pocketmine\console\ConsoleReaderChildProcessDaemon;
use pocketmine\utils\MainLogger;
use pocketmine\utils\Utils;

class CommandReader extends Thread{
	private $readline;
	/** @var \Threaded */
	protected $buffer;
	private $shutdown = false;
	private $stdin;
	/** @var MainLogger */
	private $logger;

	/** @var \FFI|false|null shim 模式:msvcrt 键盘轮询句柄 */
	private $kbApi = null;
	/** @var string 当前未提交的输入行 */
	private $inputLine = "";
	/**
	 * Windows 主进程侧:控制台读取守护(读取在子进程)。
	 * 注意:本类是 ThreadSafe 派生(Thread),成员属性禁止持有普通对象
	 * (pmmpthread 6 抛 NonThreadSafeValueError),故用 static 属性持有;
	 * Windows 分支本线程不启动,static 只在主线程读写,无并发问题。
	 * @var ConsoleReaderChildProcessDaemon|null
	 */
	private static $daemon = null;

	public function __construct($logger){
		$this->logger = $logger;
		$this->buffer = new \Threaded;
		$opts = getopt("", ["disable-readline"]);
		if(extension_loaded("readline") && !isset($opts["disable-readline"]) && function_exists("posix_isatty") && posix_isatty(STDIN)){
			$this->readline = true;
		}else{
			$this->readline = false;
		}
		if(Utils::getOS() == "win"){
			//Windows:照 PM5 官方架构,读控制台交给独立子进程(PHP 在 Windows 上没法对
			//stdin 做 stream_select/fgets,老 conhost 的 65001 行模式还损坏 CJK;子进程把
			//输入代码页设回 936 收 GBK,自行转 UTF-8 经 socket 回传,本进程无线程、非阻塞轮询)。
			self::$daemon = new ConsoleReaderChildProcessDaemon($logger);
		}else{
			$this->start();
		}
	}

	public function shutdown(){
		$this->shutdown = true;
		if(self::$daemon !== null){
			self::$daemon->quit();
		}
	}

	/**
	 * no-op:Windows 模式没有读取线程;其余平台的 run() 也不靠 notify 唤醒(stream_select 轮询)。
	 * 覆盖它是为了 Server 关闭流程里对未启动线程的 console->notify() 不至于出错。
	 */
	public function notify() : bool{
		return false;
	}

	private function readline_callback($line){
		if($line !== ""){
			$this->buffer[] = $line;
			readline_add_history($line);
		}
	}

	private function readLine(){
		if(!$this->readline){
			$line = trim(fgets(\STDIN));
			if($line !== ""){
				$this->buffer[] = $line;
			}
		}else{
			readline_callback_read_char();
		}
	}

	/**
	 * Reads a line from console, if available. Returns null if not available
	 *
	 * @return string|null
	 */
	public function getLine(){
		if(self::$daemon !== null){
			return self::$daemon->readLine(); //Windows:主线程直接非阻塞轮询子进程 socket
		}
		if(!extension_loaded("pthreads") and !extension_loaded("pmmpthread")){
			$this->pollKeyboard(); //shim 模式:后台线程不跑,由主循环非阻塞轮询键盘
		}
		if($this->buffer->count() !== 0){
			return $this->buffer->shift();
		}

		return null;
	}

	/**
	 * Windows 下的非阻塞控制台输入:FFI 调 msvcrt 的 _kbhit/_getch 轮询键盘。
	 * 注意:仅支持 ASCII/英文输入,中文(UTF-8 高位字节)会导致 _putch 崩溃,请勿输入中文。
	 */
	private function pollKeyboard(){
		if($this->kbApi === null){
			try{
				$this->kbApi = \FFI::cdef("int _kbhit(void); int _getch(void); int _putch(int c);", "msvcrt.dll");
			}catch(\Throwable $e){
				$this->kbApi = false;
			}
		}
		if($this->kbApi === false){
			return;
		}
		while($this->kbApi->_kbhit()){
			$c = $this->kbApi->_getch();
			if($c === 13 or $c === 10){
				$this->kbApi->_putch(13);
				$this->kbApi->_putch(10);
				$line = trim($this->inputLine);
				$this->inputLine = "";
				if($line !== ""){
					$this->buffer[] = $line;
				}
			}elseif($c === 8){
				if($this->inputLine !== ""){
					$this->inputLine = substr($this->inputLine, 0, -1);
					$this->kbApi->_putch(8);
					$this->kbApi->_putch(32);
					$this->kbApi->_putch(8);
				}
			}elseif($c >= 32 and $c < 127){
				$this->inputLine .= chr($c);
				$this->kbApi->_putch($c);
			}
		}
	}

	public function quit(){
		$this->shutdown();
		// Windows sucks
		if(Utils::getOS() != "win"){
			parent::quit();
		}
	}

	public function run() : void{
		if($this->readline){
			readline_callback_handler_install("Genisys> ", [$this, "readline_callback"]);
			$this->logger->setConsoleCallback("readline_redisplay");
		}

		//Windows 不走这里:控制台读取由 ConsoleReaderChildProcessDaemon 的子进程负责,
		//构造时已经不再启动本线程(见 __construct)。
		while(!$this->shutdown){
			$r = [\STDIN];
			$w = null;
			$e = null;
			if(@stream_select($r, $w, $e, 0, 200000) > 0){
				if(feof(\STDIN)){
					break;
				}
				$this->readLine();
			}
		}

		if($this->readline){
			$this->logger->setConsoleCallback(null);
			readline_callback_handler_remove();
		}
	}

	public function getThreadName(){
		return "Console";
	}
}
