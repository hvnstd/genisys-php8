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
	/** @var MainLogger */
	private $logger;

	/** @var \FFI|false|null shim 模式:msvcrt 键盘轮询句柄 */
	private $kbApi = null;
	/** @var string 当前未提交的输入行 */
	private $inputLine = "";
	/** @var bool shim 非 Windows:stdin 已切非阻塞 */
	private $stdinNonBlocking = false;
	/** @var bool shim 非 Windows:stdin 已 EOF,不再轮询 */
	private $stdinEof = false;
	/** @var bool shim 非 Windows + readline:回调已安装 */
	private $readlineInstalled = false;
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
		if($line === null){
			$this->shutdown = true;
			return;
		}
		if($line !== ""){
			$this->buffer[] = $line;
			readline_add_history($line);
		}
	}

	/** 线程局部半行缓冲(run() 内使用,勿跨线程) */
	private $threadLineBuffer = "";

	private function readLine($stdin = null){
		if(!$this->readline){
			//非阻塞 fread+切行:旧 fgets 在管道半行(无 \n)时阻塞等整行,
			//shutdown 标志永不复查,quit/join 死锁且 ServerKiller 救不回来
			$chunk = @fread($stdin, 8192);
			if($chunk === false or $chunk === ""){
				return;
			}
			$this->threadLineBuffer .= $chunk;
			while(($pos = strpos($this->threadLineBuffer, "\n")) !== false){
				$line = trim(substr($this->threadLineBuffer, 0, $pos));
				$this->threadLineBuffer = substr($this->threadLineBuffer, $pos + 1);
				if($line !== ""){
					$this->buffer[] = $line;
				}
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
			//shim 模式:Thread::start() 是空操作,run() 永不执行,主循环必须自己
			//非阻塞轮询 stdin。Windows 走 FFI 键盘轮询;其余平台直接读 STDIN
			//(此前非 Windows 也只调 pollKeyboard,msvcrt.dll 加载必失败,
			//管道/重定向喂入的命令永远无人消费)。
			if(Utils::getOS() == "win"){
				$this->pollKeyboard();
			}else{
				$this->pollStdin();
			}
		}
		if($this->buffer->count() !== 0){
			return $this->buffer->shift();
		}

		return null;
	}

	/**
	 * shim 非 Windows 的非阻塞控制台输入:主循环每 tick 调一次。
	 * - readline + tty:安装回调后用 stream_select(0 超时)守门逐字喂
	 *   readline_callback_read_char(),行编辑/历史与真线程路径一致;
	 * - 管道/文件重定向/无 readline 的 tty:stdin 切非阻塞后 fread 排空
	 *   可用字节,按 \n 切行入队,未完的半行留 $inputLine 等后续字节,
	 *   EOF 时把残行作为最后一行交出并停止轮询。
	 * 每 tick 读取量封顶,粘贴大段输入不会拖住 tick;checkConsole 每 tick
	 * 取一行(20/s),命令响应在秒级内。
	 */
	private function pollStdin(){
		if($this->stdinEof){
			return;
		}
		if($this->readline){
			if(!$this->readlineInstalled){
				$this->readlineInstalled = true;
				readline_callback_handler_install("Genisys> ", [$this, "readline_callback"]);
				$this->logger->setConsoleCallback("readline_redisplay");
			}
			for($i = 0; $i < 4096; ++$i){
				$r = [\STDIN];
				$w = null;
				$e = null;
				if(@stream_select($r, $w, $e, 0, 0) <= 0){
					break;
				}
				if(feof(\STDIN)){
					$this->stdinEof = true;
					break;
				}
				readline_callback_read_char();
			}
			return;
		}
		if(!$this->stdinNonBlocking){
			$this->stdinNonBlocking = true;
			@stream_set_blocking(\STDIN, false);
		}
		$read = 0;
		while($read < 65536){
			//先 select 守门再读:无数据时不碰 fread/feof,避免非阻塞空读
			//后 feof 误报,把"写端还没喂"误判成 EOF 而永久停读。
			$r = [\STDIN];
			$w = null;
			$e = null;
			$ready = @stream_select($r, $w, $e, 0, 0);
			if($ready === 0){
				break;
			}
			$chunk = @fread(\STDIN, 8192);
			if($chunk === false or $chunk === ""){
				//select 说可读却读不到字节 = 真 EOF(写端已关/文件读完)
				if($ready > 0){
					$this->stdinEof = true;
					$line = trim($this->inputLine);
					$this->inputLine = "";
					if($line !== ""){
						$this->buffer[] = $line;
					}
				}
				break;
			}
			$read += strlen($chunk);
			$this->inputLine .= $chunk;
			while(($pos = strpos($this->inputLine, "\n")) !== false){
				$line = trim(substr($this->inputLine, 0, $pos));
				$this->inputLine = substr($this->inputLine, $pos + 1);
				if($line !== ""){
					$this->buffer[] = $line;
				}
			}
		}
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
		//pmmpthread 子线程里 STDIN 常量未定义(CLI SAPI 常量不随 INHERIT_CONSTANTS
		//继承,实测 Undefined constant 直接杀死本线程、命令永不消费),
		//必须用线程局部 php://stdin 句柄。
		$stdin = fopen("php://stdin", "r");
		if($stdin === false){
			return;
		}
		if(!$this->readline){
			@stream_set_blocking($stdin, false);
		}
		while(!$this->shutdown){
			$r = [$stdin];
			$w = null;
			$e = null;
			if(@stream_select($r, $w, $e, 0, 200000) > 0){
				$this->readLine($stdin);
				if(feof($stdin)){
					$line = trim($this->threadLineBuffer);
					$this->threadLineBuffer = "";
					if($line !== ""){
						$this->buffer[] = $line;
					}
					break;
				}
			}
		}
		fclose($stdin);

		if($this->readline){
			$this->logger->setConsoleCallback(null);
			readline_callback_handler_remove();
		}
	}

	public function getThreadName(){
		return "Console";
	}
}
