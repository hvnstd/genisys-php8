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

/**
 * Implementation of the Source RCON Protocol to allow remote console commands
 * Source: https://developer.valvesoftware.com/wiki/Source_RCON_Protocol
 *
 * Implementation of the GeniRCON Protocol to allow full remote console access
 * Source: https://github.com/iTXTech/GeniRCON
 */
namespace pocketmine\network\rcon;

use pocketmine\command\RemoteConsoleCommandSender;
use pocketmine\event\server\RemoteServerCommandEvent;
use pocketmine\utils\Utils;
use pocketmine\Server;

class RCON{
	const PROTOCOL_VERSION = 3;

	/** @var Server */
	private $server;
	private $password;
	/** @var RCONInstance[] */
	private $workers = [];
	private $clientsPerThread;
	private $threads = 0;
	private $interface = "0.0.0.0";
	private $port = 19132;
	/** @var int[] 各 worker 上次重启时间戳,防 bind 失败时 check() 每 tick 反复重启刷日志 */
	private $workerRestartAt = [];

	public function __construct(Server $server, $password, $port = 19132, $interface = "0.0.0.0", $threads = 1, $clientsPerThread = 50){
		$this->server = $server;
		$this->workers = [];
		$this->password = (string) $password;
		$this->interface = (string) $interface;
		$this->port = (int) $port;
		$this->server->getLogger()->info("Starting remote control listener");
		if($this->password === ""){
			$this->server->getLogger()->critical("RCON can't be started: Empty password");

			return;
		}
		$this->threads = (int) max(1, $threads);
		$this->clientsPerThread = (int) max(1, $clientsPerThread);
		//Socket 对象不能存进 ThreadSafe 属性(pmmpthread 抛 NonThreadSafeValueError),
		//监听 socket 改为由各 RCONInstance 在自己线程内按 interface/port 创建;
		//这里先在主线程试绑一次,尽早暴露端口占用等问题,试绑后立即关闭。
		$probe = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
		if($probe === false or !socket_bind($probe, $this->interface, $this->port) or !socket_listen($probe)){
			$this->server->getLogger()->critical("RCON can't be started: " . socket_strerror(socket_last_error()));
			if($probe !== false){
				@socket_close($probe);
			}
			$this->threads = 0;
			return;
		}
		socket_getsockname($probe, $addr, $boundPort);
		@socket_close($probe);
		if($this->port === 0){
			//端口 0 时用试绑拿到的实际端口,保证各 worker 绑同一个端口
			$this->port = (int) $boundPort;
		}

		for($n = 0; $n < $this->threads; ++$n){
			$this->workers[$n] = new RCONInstance($this->server->getLogger(), $this->interface, $this->port, $this->password, $this->clientsPerThread);
		}
		$this->server->getLogger()->info("RCON running on $addr:$boundPort");
	}

	public function stop(){
		for($n = 0; $n < $this->threads; ++$n){
			if(!isset($this->workers[$n])){
				continue;
			}
			$this->workers[$n]->close();
			Server::microSleep(50000);
			$this->workers[$n]->close();
			$this->workers[$n]->quit();
		}
		$this->workers = [];
		$this->threads = 0;
	}

	public function check(){
		$d = Utils::getRealMemoryUsage();

		$u = Utils::getMemoryUsage(true);
		$usage = round(($u[0] / 1024) / 1024, 2) . "/" . round(($d[0] / 1024) / 1024, 2) . "/" . round(($u[1] / 1024) / 1024, 2) . "/" . round(($u[2] / 1024) / 1024, 2) . " MB @ " . Utils::getThreadCount() . " threads";
		$serverStatus = serialize([
			"online" => count($this->server->getOnlinePlayers()),
			"max" => $this->server->getMaxPlayers(),
			"upload" => round($this->server->getNetwork()->getUpload() / 1024, 2),
			"download" => round($this->server->getNetwork()->getDownload() / 1024, 2),
			"tps" => $this->server->getTicksPerSecondAverage(),
			"load" => $this->server->getTickUsageAverage(),
			"usage" => $usage
		]);
		for($n = 0; $n < $this->threads; ++$n){
			if(!$this->workers[$n]->isTerminated()){
				$this->workers[$n]->serverStatus = $serverStatus;
			}
			if($this->workers[$n]->isTerminated() === true){
				if(time() - ($this->workerRestartAt[$n] ?? 0) >= 5){
					$this->workerRestartAt[$n] = time();
					//旧代码少传 logger,后续参数整体错位(socket 当 logger、password 当 socket...)
					$this->workers[$n] = new RCONInstance($this->server->getLogger(), $this->interface, $this->port, $this->password, $this->clientsPerThread);
				}
			}elseif($this->workers[$n]->isWaiting()){
				if($this->workers[$n]->response !== ""){
					$this->server->getLogger()->info($this->workers[$n]->response);
					$this->workers[$n]->responseReady = true;
					$this->workers[$n]->synchronized(function(RCONInstance $thread){
						$thread->notify();
					}, $this->workers[$n]);
				}else{

					$response = new RemoteConsoleCommandSender();
					$command = $this->workers[$n]->cmd;

					$this->server->getPluginManager()->callEvent($ev = new RemoteServerCommandEvent($response, $command));

					if(!$ev->isCancelled()){
						$this->server->dispatchCommand($ev->getSender(), $ev->getCommand());
					}

					$this->workers[$n]->response = $response->getMessage();
					$this->workers[$n]->responseReady = true;
					$this->workers[$n]->synchronized(function(RCONInstance $thread){
						$thread->notify();
					}, $this->workers[$n]);
				}
			}
		}
	}

}
