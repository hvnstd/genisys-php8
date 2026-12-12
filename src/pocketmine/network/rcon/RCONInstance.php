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

namespace pocketmine\network\rcon;

use pocketmine\Thread;
use pocketmine\utils\Binary;
use pocketmine\utils\MainLogger;

class RCONInstance extends Thread{
	public $stop;
	public $cmd;
	public $response;
	//监听地址/端口只存标量:Socket 对象不能存 ThreadSafe 属性
	//(pmmpthread 抛 NonThreadSafeValueError),socket 在 run() 线程内创建、只作局部变量。
	//客户端 socket/status/timeout 同理,全部是 run() 内的局部数组,
	//不再用 clientN/statusN/timeoutN 动态属性(真线程下动态属性同样不可靠)。
	private $interface;
	private $port;
	private $password;
	private $maxClients;
	private $waiting;

	/** @var MainLogger */
	private $logger;

	public $serverStatus;

	public function isWaiting(){
		return $this->waiting === true;
	}


	public function __construct($logger, $interface, $port, $password, $maxClients = 50){
		$this->logger = $logger;
		$this->stop = false;
		$this->cmd = "";
		$this->response = "";
		$this->interface = (string) $interface;
		$this->port = (int) $port;
		$this->password = (string) $password;
		$this->maxClients = (int) $maxClients;
		$this->waiting = false;
		$this->serverStatus = "";

		$this->start();
	}

	private function writePacket($client, $requestID, $packetType, $payload){
		$pk = Binary::writeLInt((int) $requestID)
			. Binary::writeLInt((int) $packetType)
			. $payload
			. "\x00\x00"; //Terminate payload and packet
		return socket_write($client, Binary::writeLInt(strlen($pk)) . $pk);
	}

	private function readPacket($client, &$size, &$requestID, &$packetType, &$payload){
		socket_set_nonblock($client);
		$d = @socket_read($client, 4);
		if($this->stop === true){
			return false;
		}elseif($d === false){
			return null;
		}elseif($d === "" or strlen($d) < 4){
			return false;
		}
		socket_set_block($client);
		$size = Binary::readLInt($d);
		if($size < 0 or $size > 65535){
			return false;
		}
		$requestID = Binary::readLInt(socket_read($client, 4));
		$packetType = Binary::readLInt(socket_read($client, 4));
		$payload = rtrim(socket_read($client, $size + 2)); //Strip two null bytes
		return true;
	}

	public function close(){
		$this->stop = true;
	}

	public function run() : void{
		//监听 socket 在本线程内创建、只作局部变量:Socket 对象不能跨线程存属性。
		//多线程(threads > 1)时各线程绑同一端口,靠 SO_REUSEPORT 分发(平台不支持时
		//后续线程 bind 失败并退出,主线程 check() 会反复重启它——threads 默认 1,不受影响)。
		$socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
		if($socket === false){
			$this->logger->critical("RCON thread can't create socket: " . socket_strerror(socket_last_error()));
			return;
		}
		@socket_set_option($socket, SOL_SOCKET, SO_REUSEADDR, 1);
		if(defined("SO_REUSEPORT")){
			@socket_set_option($socket, SOL_SOCKET, SO_REUSEPORT, 1);
		}
		if(!socket_bind($socket, $this->interface, $this->port) or !socket_listen($socket)){
			$this->logger->critical("RCON thread can't bind " . $this->interface . ":" . $this->port . ": " . socket_strerror(socket_last_error($socket)));
			@socket_close($socket);
			return;
		}
		socket_set_block($socket);

		//客户端状态全部局部化,不再用 clientN/statusN/timeoutN 动态属性
		$clients = array_fill(0, $this->maxClients, null);
		$status = array_fill(0, $this->maxClients, 0);
		$timeout = array_fill(0, $this->maxClients, 0);

		while($this->stop !== true){
			$this->synchronized(function(){
				$this->wait(2000);
			});
			$r = [$socket];
			$w = null;
			$e = null;
			if(socket_select($r, $w, $e, 0) === 1){
				if(($client = socket_accept($socket)) !== false){
					socket_set_block($client);
					socket_set_option($client, SOL_SOCKET, SO_KEEPALIVE, 1);
					$done = false;
					for($n = 0; $n < $this->maxClients; ++$n){
						if($clients[$n] === null){
							$clients[$n] = $client;
							$status[$n] = 0;
							$timeout[$n] = microtime(true) + 5;
							$done = true;
							break;
						}
					}
					if($done === false){
						@socket_close($client);
					}
				}
			}

			for($n = 0; $n < $this->maxClients; ++$n){
				$client = $clients[$n];
				if($client !== null){
					if($status[$n] !== -1 and $this->stop !== true){
						if($status[$n] === 0 and $timeout[$n] < microtime(true)){ //Timeout
							$status[$n] = -1;
							continue;
						}
						$p = $this->readPacket($client, $size, $requestID, $packetType, $payload);
						if($p === false){
							$status[$n] = -1;
							continue;
						}elseif($p === null){
							continue;
						}

						switch($packetType){
							case 9: //Protocol check
								if($status[$n] !== 1){
									$status[$n] = -1;
									continue 2;
								}
								$this->writePacket($client, $requestID, 0, RCON::PROTOCOL_VERSION);
								$this->response = "";

								if($payload == RCON::PROTOCOL_VERSION) $this->logger->setSendMsg(true); //GeniRCON output
								break;
							case 4: //Logger
								if($status[$n] !== 1){
									$status[$n] = -1;
									continue 2;
								}
								$res = (array) [
									"serverStatus" => $this->serverStatus !== "" ? unserialize($this->serverStatus) : null,
									"logger" => str_replace("\n", "\r\n", trim($this->logger->getMessages()))
								];
								$this->writePacket($client, $requestID, 0, serialize($res));
								$this->response = "";
								break;
							case 3: //Login
								if($status[$n] !== 0){
									$status[$n] = -1;
									continue 2;
								}
								if($payload === $this->password){
									socket_getpeername($client, $addr, $port);
									$this->response = "[INFO] Successful Rcon connection from: /$addr:$port";
									$this->response = "";
									$this->writePacket($client, $requestID, 2, "");
									$status[$n] = 1;
								}else{
									$status[$n] = -1;
									$this->writePacket($client, -1, 2, "");
									continue 2;
								}
								break;
							case 2: //Command
								if($status[$n] !== 1){
									$status[$n] = -1;
									continue 2;
								}
								if(strlen($payload) > 0){
									$this->cmd = ltrim($payload);
									$this->synchronized(function(){
										$this->waiting = true;
										$this->wait();
									});
									$this->waiting = false;
									$this->writePacket($client, $requestID, 0, str_replace("\n", "\r\n", trim($this->response)));
									$this->response = "";
									$this->cmd = "";
								}
								break;
						}

					}else{
						@socket_set_option($client, SOL_SOCKET, SO_LINGER, ["l_onoff" => 1, "l_linger" => 1]);
						@socket_shutdown($client, 2);
						@socket_set_block($client);
						@socket_read($client, 1);
						@socket_close($client);
						$status[$n] = 0;
						$clients[$n] = null;
					}
				}
			}
		}

		for($n = 0; $n < $this->maxClients; ++$n){
			if($clients[$n] !== null){
				@socket_close($clients[$n]);
				$clients[$n] = null;
			}
		}
		@socket_close($socket);
		//旧代码在此 exit(0):线程内 exit 语义不可靠,改为正常 return 让线程终止
	}

	public function getThreadName(){
		return "RCON";
	}
}