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

	//连接资源上限(shim 与线程模式共用同一组保守值):
	//总数与每 IP 上限防连接洪泛/slowloris 把 socket 与会话表撑爆,每 IP 32 兼顾 NAT 后多玩家
	const MAX_CLIENTS = 256;
	const MAX_CLIENTS_PER_IP = 32;
	//入站空闲超时(秒):握手/登录应在数秒内完成;PLAY 后服务端每 10 秒发 KeepAlive、
	//客户端必回,60 秒无任何入站字节只可能是死连接或慢速占用,直接断开
	const IDLE_TIMEOUT = 60;
	//单连接发送缓冲上限:慢读客户端不消费时缓冲无界增长会吃光内存,超限断开该连接;
	//单帧上限约 2MiB、出生区块突发为数 MiB 量级,8MiB 已留足余量
	const MAX_SEND_BUFFER = 8388608; //8MiB
	//跨线程队列水位:主线程长阻塞时网络线程入站 R 包无界积压、网络线程卡死时
	//主线程出站 S 包无界积压,都会吃光内存。数据包(S/R)超限丢弃(TCP 客户端
	//会因协议错位断开重连,优于整服 OOM);控制包(Q/C/O/D)绕过水位防关机
	//死锁与会话表泄漏
	const MAX_QUEUE_PACKETS = 16384;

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
	//shim 状态必须 static:pmmpthread 禁止 ThreadSafe 属性数组默认值
	//(构造即 fatal: Cannot use non-thread-safe default of type array),
	//且 shim 只在主线程 step() 轮询,static 天然线程本地
	/** @var resource|null */
	private static $shimListen = null;
	/** @var resource[] */
	private static $shimClients = [];
	/** @var int[] spl_object_id(socket) => id,O(1) 反查代 array_search 线性扫 */
	private static $shimIdBySocket = [];
	/** @var string[] */
	private static $shimSendBuf = [];
	/** @var string[] id => 对端 IP(每 IP 连接计数) */
	private static $shimClientAddr = [];
	/** @var float[] id => 最后入站字节时间 microtime(空闲超时) */
	private static $shimLastActivity = [];
	/** @var int */
	private static $shimNextId = 1;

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

	/**
	 * 新连接是否在总数/每 IP 上限内;$addrs 为 id => IP 的现存连接表(shim 属性或线程局部变量)
	 *
	 * @param string[] $addrs
	 */
	private function acceptAllowed(array $addrs, string $addr) : bool{
		if(count($addrs) >= self::MAX_CLIENTS){
			return false;
		}
		$sameIp = 0;
		foreach($addrs as $existing){
			if($existing === $addr and ++$sameIp >= self::MAX_CLIENTS_PER_IP){
				return false;
			}
		}
		return true;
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
		self::$shimListen = $listen;
		$this->logger->info("Java Edition listener started on {$this->interface}:{$this->port} (shim poll)");
	}

	/** 注销 shim 客户端全部状态(含 socket 反查表,防 object id 复用串号) */
	private function dropShimClient(int $id){
		if(isset(self::$shimClients[$id])){
			unset(self::$shimIdBySocket[spl_object_id(self::$shimClients[$id])]);
		}
		unset(self::$shimClients[$id], self::$shimSendBuf[$id], self::$shimClientAddr[$id], self::$shimLastActivity[$id]);
	}

	/**
	 * shim 模式每次主循环调用:accept/read/write 一轮,非阻塞
	 */
	public function step(){
		if(!$this->shimMode or $this->shutdown or self::$shimListen === null){
			return;
		}
		//空闲超时清扫:握手/登录阶段迟迟不发字节、或 PLAY 后失联的连接在此断开
		$now = microtime(true);
		foreach(self::$shimLastActivity as $id => $last){
			if($now - $last > self::IDLE_TIMEOUT and isset(self::$shimClients[$id])){
				@socket_close(self::$shimClients[$id]);
				$this->dropShimClient($id);
				$this->pushThreadToMainPacket("D $id");
			}
		}
		$listen = self::$shimListen;
		$read = [$listen];
		$write = [];
		foreach(self::$shimClients as $id => $sock){
			$read[] = $sock;
			if(isset(self::$shimSendBuf[$id]) and self::$shimSendBuf[$id] !== ""){
				$write[] = $sock;
			}
		}
		$except = null;
		if(@socket_select($read, $write, $except, 0, 0) === false){
			return;
		}

		foreach($read as $sock){
			if($sock === $listen){
				$accepted = 0;
				while($accepted < 64 and ($conn = @socket_accept($listen)) !== false){
					++$accepted;
					$addr = "unknown";
					$cport = 0;
					if(@socket_getpeername($conn, $addr2, $cport2)){
						$addr = $addr2;
						$cport = $cport2;
					}
					if(!$this->acceptAllowed(self::$shimClientAddr, $addr)){
						//超总数/每 IP 上限:直接关掉,不建会话、不通知主线程
						@socket_close($conn);
						continue;
					}
					socket_set_nonblock($conn);
					$id = self::$shimNextId++;
					self::$shimClients[$id] = $conn;
					self::$shimIdBySocket[spl_object_id($conn)] = $id;
					self::$shimSendBuf[$id] = "";
					self::$shimClientAddr[$id] = $addr;
					self::$shimLastActivity[$id] = microtime(true);
					$this->pushThreadToMainPacket("O $id $addr $cport");
				}
			}else{
				$id = self::$shimIdBySocket[spl_object_id($sock)] ?? 0;
				if($id === 0){
					continue;
				}
				$data = @socket_read($sock, 65536, PHP_BINARY_READ);
				if($data === false){
					$err = socket_last_error($sock);
					socket_clear_error($sock);
					if($err !== SOCKET_EWOULDBLOCK and $err !== SOCKET_EAGAIN){
						@socket_close($sock);
						$this->dropShimClient($id);
						$this->pushThreadToMainPacket("D $id");
					}
				}elseif($data === ""){
					@socket_close($sock);
					$this->dropShimClient($id);
					$this->pushThreadToMainPacket("D $id");
				}else{
					self::$shimLastActivity[$id] = microtime(true);
					$this->pushThreadToMainPacket("R $id " . base64_encode($data));
				}
			}
		}

		foreach($write as $sock){
			$id = self::$shimIdBySocket[spl_object_id($sock)] ?? 0;
			if($id !== 0 and isset(self::$shimSendBuf[$id]) and self::$shimSendBuf[$id] !== ""){
				$n = @socket_write($sock, self::$shimSendBuf[$id]);
				if($n !== false and $n > 0){
					self::$shimSendBuf[$id] = (string)substr(self::$shimSendBuf[$id], $n);
				}
			}
		}

		while(($cmd = $this->readMainToThreadPacket()) !== null){
			$cmd = (string)$cmd;
			if($cmd === "Q"){
				$this->shutdown = true;
				foreach(self::$shimClients as $sock){
					@socket_close($sock);
				}
				self::$shimClients = self::$shimSendBuf = self::$shimClientAddr = self::$shimLastActivity = self::$shimIdBySocket = [];
				if(self::$shimListen !== null){
					@socket_close(self::$shimListen);
					self::$shimListen = null;
				}
				break;
			}
			$parts = explode(" ", $cmd, 3);
			$op = $parts[0];
			$cid = (int)(isset($parts[1]) ? $parts[1] : 0);
			if($op === "S" and isset(self::$shimClients[$cid])){
				self::$shimSendBuf[$cid] .= base64_decode(isset($parts[2]) ? $parts[2] : "");
				$n = @socket_write(self::$shimClients[$cid], self::$shimSendBuf[$cid]);
				if($n !== false and $n > 0){
					self::$shimSendBuf[$cid] = (string)substr(self::$shimSendBuf[$cid], $n);
				}
				if(strlen(self::$shimSendBuf[$cid]) > self::MAX_SEND_BUFFER){
					//慢读客户端:写不出去的剩余缓冲超限直接断开,防无界增长吃光内存
					@socket_close(self::$shimClients[$cid]);
					$this->dropShimClient($cid);
					$this->pushThreadToMainPacket("D $cid");
				}
			}elseif($op === "C" and isset(self::$shimClients[$cid])){
				@socket_close(self::$shimClients[$cid]);
				$this->dropShimClient($cid);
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
			$idBySocket = []; // spl_object_id(socket) => id (O(1) 反查,避免 array_search O(n);原声明未用,现接通)
			$clientAddr = []; // id => 对端 IP(每 IP 连接计数)
			$lastActivity = []; // id => microtime 最后入站字节时间(空闲超时)
			$closed = false;

		while(!$this->isShutdown()){
			//空闲超时清扫:握手/登录阶段迟迟不发字节、或 PLAY 后失联的连接在此断开
			$now = microtime(true);
			foreach($lastActivity as $id => $last){
				if($now - $last > self::IDLE_TIMEOUT and isset($clients[$id])){
					@socket_close($clients[$id]);
					unset($idBySocket[spl_object_id($clients[$id])], $clients[$id], $sendBuf[$id], $clientAddr[$id], $lastActivity[$id]);
					$this->pushThreadToMainPacket("D $id");
				}
			}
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
					$accepted = 0;
				while($accepted < 64 and ($conn = @socket_accept($listen)) !== false){
					++$accepted;
						$addr = "unknown";
						$cport = 0;
						if(@socket_getpeername($conn, $addr2, $cport2)){
							$addr = $addr2;
							$cport = $cport2;
						}
						if(!$this->acceptAllowed($clientAddr, $addr)){
							//超总数/每 IP 上限:直接关掉,不建会话、不通知主线程
							@socket_close($conn);
							continue;
						}
						socket_set_nonblock($conn);
						//注:PHP socket 扩展未定义 IPPROTO_TCP/TCP_NODELAY 常量,此处跳过 nodelay
						$id = $nextId++;
						$clients[$id] = $conn;
						$idBySocket[spl_object_id($conn)] = $id;
						$sendBuf[$id] = "";
						$clientAddr[$id] = $addr;
						$lastActivity[$id] = microtime(true);
						$this->pushThreadToMainPacket("O $id $addr $cport");
					}
				}else{
					$id = $idBySocket[spl_object_id($sock)] ?? 0;
					if($id === 0){
						continue;
					}
					$data = @socket_read($sock, 65536, PHP_BINARY_READ);
					if($data === false){
						$err = socket_last_error($sock);
						socket_clear_error($sock);
						if($err !== SOCKET_EWOULDBLOCK and $err !== SOCKET_EAGAIN){
							@socket_close($sock);
							unset($idBySocket[spl_object_id($clients[$id])], $clients[$id], $sendBuf[$id], $clientAddr[$id], $lastActivity[$id]);
							$this->pushThreadToMainPacket("D $id");
						}
					}elseif($data === ""){
						//对端正常关闭
						@socket_close($sock);
						unset($idBySocket[spl_object_id($clients[$id])], $clients[$id], $sendBuf[$id], $clientAddr[$id], $lastActivity[$id]);
						$this->pushThreadToMainPacket("D $id");
					}else{
						$lastActivity[$id] = microtime(true);
						$this->pushThreadToMainPacket("R $id " . base64_encode($data));
					}
				}
			}

			foreach($write as $sock){
				$id = $idBySocket[spl_object_id($sock)] ?? 0;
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
					if(strlen($sendBuf[$cid]) > self::MAX_SEND_BUFFER){
						//慢读客户端:写不出去的剩余缓冲超限直接断开,防无界增长吃光内存
						@socket_close($clients[$cid]);
						unset($idBySocket[spl_object_id($clients[$cid])], $clients[$cid], $sendBuf[$cid], $clientAddr[$cid], $lastActivity[$cid]);
						$this->pushThreadToMainPacket("D $cid");
					}
				}elseif($op === "C" and isset($clients[$cid])){
					@socket_close($clients[$cid]);
					unset($idBySocket[spl_object_id($clients[$cid])], $clients[$cid], $sendBuf[$cid], $clientAddr[$cid], $lastActivity[$cid]);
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

	/** @var int 水位丢弃计数(双线程近似递增,仅诊断) */
	private $droppedQueuePackets = 0;

	public function getDroppedQueuePackets(){
		return $this->droppedQueuePackets;
	}

	public function pushMainToThreadPacket($str){
		if($str !== "" and $str[0] === "S" and $this->internalQueue->count() >= self::MAX_QUEUE_PACKETS){
			++$this->droppedQueuePackets;
			return;
		}
		$this->internalQueue[] = $str;
	}

	public function readMainToThreadPacket(){
		return $this->internalQueue->shift();
	}

	public function pushThreadToMainPacket($str){
		if($str !== "" and $str[0] === "R" and $this->externalQueue->count() >= self::MAX_QUEUE_PACKETS){
			++$this->droppedQueuePackets;
			return;
		}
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
