<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ _ \ __| |\/| | | '_ \ / _ \_____| |\/  | |_) |
 * |  __/ (_) | (__|   <  __/ |_| | | | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://pocketmine.net
 *
 * Console reader child process(PocketMine-MP 5 架构移植,standalone 版)。
 * 由主进程 ConsoleReaderChildProcessDaemon 以 php -r require 方式启动:
 * stdin 未重定向(直接继承控制台),stdout 是与主进程通信的 socket。
 * 内部再起一条 pmmp\thread 线程阻塞读行(php://stdin),经 ThreadSafeArray
 * 交给本主循环,加 xxh3 token 后写回 socket。
 *
 * Windows 适配(PHP 8.1+ CLI 启动时会把控制台输入代码页设为 65001,而本机
 * Win10 19044 的老 conhost 在 65001 行模式下 cooked read 会损坏 CJK——实测
 * 粘贴中文得到 e0e0e0 之类坏字节):启动即 sapi_windows_cp_set(936) 设回
 * GBK,按 GBK/GB18030 收字节,转成 UTF-8 后再回传。socket 上永远是干净 UTF-8。
 */

if(!isset($argv) || count($argv) !== 2 || !is_numeric($argv[1])){
	fwrite(STDERR, "Usage: php console-reader-child.php <command token seed>" . PHP_EOL);
	exit(1);
}

$commandTokenSeed = (int) $argv[1];

if(DIRECTORY_SEPARATOR === "\\" and function_exists("sapi_windows_cp_set")){
	sapi_windows_cp_set(936);
}

$channel = new \pmmp\thread\ThreadSafeArray();
$thread = new class($channel) extends \pmmp\thread\Thread{
	/** @var \pmmp\thread\ThreadSafeArray */
	private $channel;

	public function __construct(\pmmp\thread\ThreadSafeArray $channel){
		$this->channel = $channel;
	}

	public function run() : void{
		$stdin = fopen("php://stdin", "r");
		while(true){
			$r = [$stdin];
			$w = null;
			$e = null;
			if(stream_select($r, $w, $e, 0, 200000) !== 1){
				continue;
			}
			$raw = fgets($stdin);
			if($raw === false){ //broken pipe or EOF
				usleep(200000); //prevent CPU waste
				continue;
			}
			$line = trim($raw);
			if($line !== ""){
				//TEMP-PROBE: 记录原始字节与当时输入代码页(调试用,验证后删除)
				@file_put_contents("console-debug.txt", "CHILD cp=" . (function_exists("sapi_windows_cp_get") ? sapi_windows_cp_get() : "n/a") . " raw=" . bin2hex($raw) . "\n", FILE_APPEND);
				//GBK/GB18030 字节在本子进程侧即转成 UTF-8,主进程收到的恒为 UTF-8
				$line = mb_convert_encoding($line, "UTF-8", "GB18030");
				$channel = $this->channel;
				$channel->synchronized(function() use ($channel, $line) : void{
					$channel[] = $line;
					$channel->notify();
				});
			}
		}
	}
};
$thread->start(\pmmp\thread\Thread::INHERIT_NONE);

$counter = $commandTokenSeed;
while(true){
	$line = $channel->synchronized(function() use ($channel){
		if(count($channel) === 0){
			$channel->wait(1000000);
		}
		return $channel->shift();
	});
	if($line !== null){
		$token = hash("xxh3", $line, false, ["seed" => $counter]);
		$counter++;
		$message = $line . ":" . $token;
	}else{
		$message = ""; //keepalive:探测父进程是否存活
	}
	if(@fwrite(STDOUT, $message . "\n") === false){
		//父进程已死(强杀时不会正常关 socket)。读取线程阻塞在 fgets 无法优雅退出,
		//直接自我终止(连带线程)。
		exec("taskkill /F /T /PID " . getmypid() . " 2>nul");
		exit(1);
	}
}
