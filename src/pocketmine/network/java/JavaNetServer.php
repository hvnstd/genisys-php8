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
 * Java Edition TCP 监听线程(仿 SynapseClient 骨架):
 * socket 全部为 run() 内线程局部资源,跨线程只经两条 \Threaded 队列传字符串。
 * 线程→主: "O <id> <ip> <port>"(新连接) / "R <id> <base64>"(收到字节) / "D <id>"(断开)
 * 主→线程: "S <id> <base64>"(发送) / "C <id>"(踢) / "Q"(停机)
 *
 */

namespace pocketmine\network\java;

use pocketmine\Thread;

class JavaNetServer extends Thread{

	/** @var \ThreadedLogger */
	private $logger;
	/** @var string */
	private $interface;
	/** @var int */
	private $port;
	/** @var bool */
	private $shutdown = false;
	/** @var \Threaded */
	private $externalQueue;
	/** @var \Threaded */
	private $internalQueue;
	/** @var string */
	private $mainPath;
	/** @var bool shim(NTS)模式:主线程非阻塞轮询 */
	private $shimMode = false;
	/** @var resource|null */
	private $shimListen = null;
	/** @var resource[] */
	private $shimClients = [];
	/** @var string[] */
	private $shimSendBuf = [];
	/** @var int */
	private $shimNextId = 1;

	public function __construct(\ThreadedLogger $logger, \ClassLoader $loader, int $port, string $interface = "0.0.0.0"){
		$this->logger = $logger;
		$this->interface = $interface;
		$this->port = $port;
		if($port < 1 or $port > 65535){
			throw new \Exception("Invalid port range");
		}

		$this->setClassLoader($loader);

		$this->shutdown = false;
		$this->externalQueue = new \Threaded;
		$this->internalQueue = new \Threaded;

		if(\Phar::running(true) !== ""){
			$this->mainPath = \Phar::running(true);
		}else{
			$this->mainPath = \getcwd() . DIRECTORY_SEPARATOR;
		}

		if(!extension_loaded("pmmpthread") and !extension_loaded("pthreads")){
			//NTS shim:Thread::start() 是空操作,改为主线程非阻塞轮询(step)
			$this->shimMode = true;
			$this->initShim();
		}else{
			$this->start();
		}
	}

	private function initShim(){
		$listen = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
		if($listen === false){
			$this->logger->critical("JavaNetServer: socket_create failed: " . socket_strerror(socket_last_error()));
			return;
		}
		socket_set_option($listen, SOL_SOCKET, SO_REUSEADDR, 1);
		if(!@socket_bind($listen, $this->interface, $this->port)){
			$this->logger->critical("JavaNetServer: can't bind {$this->interface}:{$this->port}: " . socket_strerror(socket_last_error($listen)));
			socket_close($listen);
			return;
		}
		if(!@socket_listen($listen, 512)){
			$this->logger->critical("JavaNetServer: can't listen on {$this->interface}:{$this->port}: " . socket_strerror(socket_last_error($listen)));
			socket_close($listen);
			return;
		}
		socket_set_nonblock($listen);
		$this->shimListen = $listen;
		$this->logger->info("Java Edition listener started on {$this->interface}:{$this->port} (shim poll)");
	}

	/**
	 * shim 模式每次主循环调用:accept/read/write 一轮,非阻塞
	 */
	public function step(){
		if(!$this->shimMode or $this->shutdown or $this->shimListen === null){
			return;
		}
		$listen = $this->shimListen;
		$read = [$listen];
		$write = [];
		foreach($this->shimClients as $id => $sock){
			$read[] = $sock;
			if(isset($this->shimSendBuf[$id]) and $this->shimSendBuf[$id] !== ""){
				$write[] = $sock;
			}
		}
		$except = null;
		if(@socket_select($read, $write, $except, 0, 0) === false){
			return;
		}

		foreach($read as $sock){
			if($sock === $listen){
				while(($conn = @socket_accept($listen)) !== false){
					socket_set_nonblock($conn);
					$id = $this->shimNextId++;
					$this->shimClients[$id] = $conn;
					$this->shimSendBuf[$id] = "";
					$addr = "unknown";
					$cport = 0;
					if(@socket_getpeername($conn, $addr2, $cport2)){
						$addr = $addr2;
						$cport = $cport2;
					}
					$this->pushThreadToMainPacket("O $id $addr $cport");
				}
			}else{
				$id = (int)array_search($sock, $this->shimClients, true);
				if($id === 0){
					continue;
				}
				$data = @socket_read($sock, 65536, PHP_BINARY_READ);
				if($data === false){
					$err = socket_last_error($sock);
					socket_clear_error($sock);
					if($err !== SOCKET_EWOULDBLOCK and $err !== SOCKET_EAGAIN){
						@socket_close($sock);
						unset($this->shimClients[$id], $this->shimSendBuf[$id]);
						$this->pushThreadToMainPacket("D $id");
					}
				}elseif($data === ""){
					@socket_close($sock);
					unset($this->shimClients[$id], $this->shimSendBuf[$id]);
					$this->pushThreadToMainPacket("D $id");
				}else{
					$this->pushThreadToMainPacket("R $id " . base64_encode($data));
				}
			}
		}

		foreach($write as $sock){
			$id = (int)array_search($sock, $this->shimClients, true);
			if($id !== 0 and isset($this->shimSendBuf[$id]) and $this->shimSendBuf[$id] !== ""){
				$n = @socket_write($sock, $this->shimSendBuf[$id]);
				if($n !== false and $n > 0){
					$this->shimSendBuf[$id] = (string)substr($this->shimSendBuf[$id], $n);
				}
			}
		}

		while(($cmd = $this->readMainToThreadPacket()) !== null){
			$cmd = (string)$cmd;
			if($cmd === "Q"){
				$this->shutdown = true;
				break;
			}
			$parts = explode(" ", $cmd, 3);
			$op = $parts[0];
			$cid = (int)(isset($parts[1]) ? $parts[1] : 0);
			if($op === "S" and isset($this->shimClients[$cid])){
				$this->shimSendBuf[$cid] .= base64_decode(isset($parts[2]) ? $parts[2] : "");
				$n = @socket_write($this->shimClients[$cid], $this->shimSendBuf[$cid]);
				if($n !== false and $n > 0){
					$this->shimSendBuf[$cid] = (string)substr($this->shimSendBuf[$cid], $n);
				}
			}elseif($op === "C" and isset($this->shimClients[$cid])){
				@socket_close($this->shimClients[$cid]);
				unset($this->shimClients[$cid], $this->shimSendBuf[$cid]);
			}
		}
	}

	public function run() : void{
		$this->registerClassLoader();
		gc_enable();
		error_reporting(-1);
		ini_set("display_errors", 1);
		ini_set("display_startup_errors", 1);

		set_error_handler([$this, "errorHandler"], E_ALL);
		register_shutdown_function([$this, "shutdownHandler"]);

		try{
			$this->serverLoop();
		}catch(\Throwable $e){
			$this->logger->logException($e);
		}
	}

	private function serverLoop(){
		$listen = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
		if($listen === false){
			$this->logger->critical("JavaNetServer: socket_create failed: " . socket_strerror(socket_last_error()));
			return;
		}
		socket_set_option($listen, SOL_SOCKET, SO_REUSEADDR, 1);
		if(!@socket_bind($listen, $this->interface, $this->port)){
			$this->logger->critical("JavaNetServer: can't bind {$this->interface}:{$this->port}: " . socket_strerror(socket_last_error($listen)));
			socket_close($listen);
			return;
		}
			if(!@socket_listen($listen, 512)){
			$this->logger->critical("JavaNetServer: can't listen on {$this->interface}:{$this->port}: " . socket_strerror(socket_last_error($listen)));
			socket_close($listen);
			return;
		}
		socket_set_nonblock($listen);
		$this->logger->info("Java Edition listener started on {$this->interface}:{$this->port}");

			$nextId = 1;
			$clients = [];  // id => socket resource(线程局部)
			$sendBuf = [];  // id => string 待写出剩余
			$idBySocket = []; // socket resource => id (O(1) 反查,避免 array_search O(n))
			$lastActivity = []; // id => microtime 最后活跃时间
			$closed = false;

		while(!$this->isShutdown()){
			$read = [$listen];
			$write = [];
			foreach($clients as $id => $sock){
				$read[] = $sock;
				if(isset($sendBuf[$id]) and $sendBuf[$id] !== ""){
					$write[] = $sock;
				}
			}
			$except = null;
			if(@socket_select($read, $write, $except, 0, 10000) === false){
				continue;
			}

			foreach($read as $sock){
				if($sock === $listen){
					while(($conn = @socket_accept($listen)) !== false){
						socket_set_nonblock($conn);
						//注:PHP socket 扩展未定义 IPPROTO_TCP/TCP_NODELAY 常量,此处跳过 nodelay
						$id = $nextId++;
						$clients[$id] = $conn;
						$sendBuf[$id] = "";
						$addr = "unknown";
						$cport = 0;
						if(@socket_getpeername($conn, $addr2, $cport2)){
							$addr = $addr2;
							$cport = $cport2;
						}
						$this->pushThreadToMainPacket("O $id $addr $cport");
					}
				}else{
					$id = (int)array_search($sock, $clients, true);
					if($id === 0){
						continue;
					}
					$data = @socket_read($sock, 65536, PHP_BINARY_READ);
					if($data === false){
						$err = socket_last_error($sock);
						socket_clear_error($sock);
						if($err !== SOCKET_EWOULDBLOCK and $err !== SOCKET_EAGAIN){
							@socket_close($sock);
							unset($clients[$id], $sendBuf[$id]);
							$this->pushThreadToMainPacket("D $id");
						}
					}elseif($data === ""){
						//对端正常关闭
						@socket_close($sock);
						unset($clients[$id], $sendBuf[$id]);
						$this->pushThreadToMainPacket("D $id");
					}else{
						$this->pushThreadToMainPacket("R $id " . base64_encode($data));
					}
				}
			}

			foreach($write as $sock){
				$id = (int)array_search($sock, $clients, true);
				if($id !== 0 and isset($sendBuf[$id]) and $sendBuf[$id] !== ""){
					$n = @socket_write($sock, $sendBuf[$id]);
					if($n !== false and $n > 0){
						$sendBuf[$id] = (string)substr($sendBuf[$id], $n);
					}
				}
			}

			while(($cmd = $this->readMainToThreadPacket()) !== null){
				$cmd = (string)$cmd;
				if($cmd === "Q"){
					$this->shutdown = true;
					break;
				}
				$parts = explode(" ", $cmd, 3);
				$op = $parts[0];
				$cid = (int)(isset($parts[1]) ? $parts[1] : 0);
				if($op === "S" and isset($clients[$cid])){
					$sendBuf[$cid] .= base64_decode(isset($parts[2]) ? $parts[2] : "");
					//小包立即尝试冲刷一次,降低延迟
					$n = @socket_write($clients[$cid], $sendBuf[$cid]);
					if($n !== false and $n > 0){
						$sendBuf[$cid] = (string)substr($sendBuf[$cid], $n);
					}
				}elseif($op === "C" and isset($clients[$cid])){
					@socket_close($clients[$cid]);
					unset($clients[$cid], $sendBuf[$cid]);
				}
			}
		}

		foreach($clients as $sock){
			@socket_close($sock);
		}
		@socket_close($listen);
		$this->logger->info("Java Edition listener stopped");
	}

	public function shutdownHandler(){
		if($this->shutdown !== true){
			$this->getLogger()->emergency("JavaNetServer crashed!");
		}
	}

	public function errorHandler($errno, $errstr, $errfile, $errline, $context = null, $trace = null){ //PHP 8 不再传 $context,必须可选
		if(error_reporting() === 0){
			return false;
		}
		$errorConversion = [
			E_ERROR => "E_ERROR",
			E_WARNING => "E_WARNING",
			E_PARSE => "E_PARSE",
			E_NOTICE => "E_NOTICE",
			E_CORE_ERROR => "E_CORE_ERROR",
			E_CORE_WARNING => "E_CORE_WARNING",
			E_COMPILE_ERROR => "E_COMPILE_ERROR",
			E_COMPILE_WARNING => "E_COMPILE_WARNING",
			E_USER_ERROR => "E_USER_ERROR",
			E_USER_WARNING => "E_USER_WARNING",
			E_USER_NOTICE => "E_USER_NOTICE",
			E_RECOVERABLE_ERROR => "E_RECOVERABLE_ERROR",
			E_DEPRECATED => "E_DEPRECATED",
			E_USER_DEPRECATED => "E_USER_DEPRECATED",
		];
		$errno = isset($errorConversion[$errno]) ? $errorConversion[$errno] : $errno;
		if(($pos = strpos($errstr, "\n")) !== false){
			$errstr = substr($errstr, 0, $pos);
		}
		$errfile = $this->cleanPath($errfile);

		$this->getLogger()->debug("An $errno error happened: \"$errstr\" in \"$errfile\" at line $errline");

		return true;
	}

	public function cleanPath($path){
		return rtrim(str_replace(["\\", ".php", "phar://", rtrim(str_replace(["\\", "phar://"], ["/", ""], $this->mainPath), "/")], ["/", "", "", ""], $path), "/");
	}

	public function getExternalQueue(){
		return $this->externalQueue;
	}

	public function getInternalQueue(){
		return $this->internalQueue;
	}

	public function pushMainToThreadPacket($str){
		$this->internalQueue[] = $str;
	}

	public function readMainToThreadPacket(){
		return $this->internalQueue->shift();
	}

	public function pushThreadToMainPacket($str){
		$this->externalQueue[] = $str;
	}

	public function readThreadToMainPacket(){
		return $this->externalQueue->shift();
	}

	public function isShutdown(){
		return $this->shutdown === true;
	}

	public function shutdown(){
		$this->shutdown = true;
	}

	public function quit(){
		$this->shutdown();
		parent::quit();
	}

	public function getPort(){
		return $this->port;
	}

	public function getInterface(){
		return $this->interface;
	}

	/**
	 * @return \ThreadedLogger
	 */
	public function getLogger(){
		return $this->logger;
	}

	public function getThreadName(){
		return "JavaNetServer";
	}
}
