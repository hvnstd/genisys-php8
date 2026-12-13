<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ _ \ __| |\/| | | '_ \ / _ \_____| |\/  | | |_) |
 * |  __/ (_) | (__|   <  __/ |_| | | | | | | |  __/_____| |  | |  __/
 * |_|   \___| \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://pocketmine.net
 *
 * ConsoleReaderChildProcessDaemon(PocketMine-MP 5 架构移植,0.14 风格)。
 *
 * PHP on Windows 处理不了 stdin 上的 stream_select()/fgets():
 * - stdin 一按键就触发 stream_select,随后 fgets() 卡死等一个可能永远不来的整行;
 * - 管道(pipe)则不停地假触发 stream_select,形同虚设。
 * 这导致任何直接读 stdin 的进程在停服时都会卡死。
 * 因此照 PM5 官方做法:把读控制台的责任交给一个独立子进程(console-reader-child.php,
 * stdin 继承控制台、stdout 为 socket),停服时直接干掉它;stream_select 在 socket
 * 上工作正常,主进程每 tick 非阻塞轮询一次。
 *
 * 行消息格式 "<line>:<xxh3(line, seed=counter)>",防止子进程的意外输出(如错误
 * 信息)被误当作用户输入;空行是子进程的存活探测(keepalive)。
 */

namespace pocketmine\console;

use pocketmine\utils\MainLogger;

class ConsoleReaderChildProcessDaemon{

	const TOKEN_DELIMITER = ":";
	const TOKEN_HASH_ALGO = "xxh3";

	/** @var MainLogger */
	private $logger;
	/** @var resource */
	private $subprocess;
	/** @var resource */
	private $socket;
	/** @var int */
	private $commandTokenSeed;
	/** @var int */
	private $commandTokenCounter;

	public function __construct(MainLogger $logger){
		$this->logger = $logger;
		$this->commandTokenSeed = mt_rand();
		$this->commandTokenCounter = $this->commandTokenSeed;
		$this->prepareSubprocess();
	}

	private function prepareSubprocess(){
		//子进程每次从 seed 起算 token,重启后计数器必须同步重置,
		//否则新子进程全部输入被当非法输出丢弃
		$this->commandTokenCounter = $this->commandTokenSeed;
		//Windows 会把传给子进程的 UTF-8 路径搞坏,先 base64 过一手(PM5 同款 hack)
		$cmd = [
			PHP_BINARY,
			"-dopcache.enable_cli=0",
			"-c",
			dirname(PHP_BINARY),
			"-r",
			sprintf('require base64_decode("%s", true);', base64_encode(__DIR__ . DIRECTORY_SEPARATOR . "console-reader-child.php")),
			(string) $this->commandTokenSeed
		];
		$this->subprocess = proc_open($cmd, [
			//注意:0 不给——子进程直接继承控制台 stdin,这正是我们要的
			1 => ["socket"],
			2 => fopen("php://stderr", "w")
		], $pipes);

		if(!is_resource($this->subprocess)){
			throw new \RuntimeException("Failed to start console reader child process");
		}

		$this->socket = $pipes[1];
	}

	private function shutdownSubprocess(){
		//子进程阻塞在 fgets() 上,无法优雅通知退出,直接杀(PM5 同款)
		proc_terminate($this->subprocess);
		proc_close($this->subprocess);
	}

	/**
	 * 非阻塞地读一行控制台输入(已转 UTF-8、过 token 校验、清掉控制字符)。
	 *
	 * @return string|null
	 */
	public function readLine(){
		$r = [$this->socket];
		$w = null;
		$e = null;
		if(stream_select($r, $w, $e, 0, 0) === 1){
			$line = fgets($this->socket);
			if($line === false){
				$this->logger->debug("Lost connection to console reader child process, restarting");
				$this->shutdownSubprocess();
				$this->prepareSubprocess();
				return null;
			}
			$line = rtrim($line, "\n");

			if($line === ""){
				return null; //keepalive
			}

			$command = $this->parseMessage($line);
			if($command === null){
				//不是合法的命令——可能是子进程的错误输出,直接打到控制台
				$this->logger->warning("Unexpected output from console reader child process: " . $line);
				return null;
			}

			$command = preg_replace("#\\x1b\\x5b([^\\x1b]*\\x7e|[\\x40-\\x50])#", "", trim($command));
			$command = preg_replace('/[[:cntrl:]]/', '', $command);

			return $command !== "" ? $command : null;
		}

		return null;
	}

	/**
	 * 从子进程 IPC 消息里取出用户输入;token 不符(意外输出)返回 null。
	 *
	 * @param string $message
	 *
	 * @return string|null
	 */
	private function parseMessage($message){
		$delimiterPos = strrpos($message, self::TOKEN_DELIMITER);
		if($delimiterPos !== false){
			$left = substr($message, 0, $delimiterPos);
			$right = substr($message, $delimiterPos + strlen(self::TOKEN_DELIMITER));
			$expectedToken = hash(self::TOKEN_HASH_ALGO, $left, false, ["seed" => $this->commandTokenCounter]);

			if($expectedToken === $right){
				$this->commandTokenCounter++;
				return $left;
			}
		}

		return null;
	}

	public function quit(){
		$this->shutdownSubprocess();
	}
}
