<?php

/*
 *
 *  _____   _____   __   _   _   _____  __    __  _____
 * /  ___| | ____| |  \ | | | | /  ___/ \ \  / / /  ___/
 * | |     | |__   |   \| | | | | |___   \ \/ /  | |___
 * | |  _  |  __|  | |\   | | | \___  \   \  /   \___  \
 * | |_| | | |___  | | \  | | |  ___| |   / /     ___| |
 * \_____/ |_____| |_|  \_| |_| /_____/  /_/     /_____/
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author iTX Technologies
 * @link https://itxtech.org
 *
 */

namespace synapse\network\synlib;

use pocketmine\utils\Binary;

class ServerConnection{

	const MAGIC_BYTES = "\x35\xac\x66\xbf";

	private $receiveBuffer = "";
	private $sendBuffer = "";
	/** @var resource */
	private $socket;
	private $ip;
	private $port;
	/** @var SynapseClient */
	private $server;
	private $lastCheck;
	private $connected;

	public function __construct(SynapseClient $server, SynapseSocket $socket){
		$this->server = $server;
		$this->socket = $socket;
		@socket_getpeername($this->socket->getSocket(), $address, $port);
		$this->ip = $address;
		$this->port = $port;

		$this->lastCheck = microtime(true);
		$this->connected = true;

		$this->run();
	}

	public function run() : void{
		$this->tickProcessor();
	}

	private function tickProcessor(){
		while(!$this->server->isShutdown()){
			$start = microtime(true);
			$this->tick();
			$time = microtime(true);
			if($time - $start < 0.01){
				@time_sleep_until($time + 0.01 - ($time - $start));
			}
		}
		$this->socket->close();
	}

	private function tick(){
		$this->update();
		$count = 0;
		while($count < 1000 and ($data = $this->readPacket()) !== null){
			$this->server->pushThreadToMainPacket($data);
			++$count;
		}
		$count = 0;
		while($count < 1000 and ($data = $this->server->readMainToThreadPacket()) !== null){
			if($data !== ""){
				$this->writePacket($data);
			}
			++$count;
		}
	}

	public function getHash(){
		return $this->ip . ':' . $this->port;
	}

	public function getIp() : string{
		return $this->ip;
	}

	public function getPort() : int{
		return $this->port;
	}

	public function update(){
		if($this->connected){
			$chunk = @socket_read($this->socket->getSocket(), 65536, PHP_BINARY_READ);
			if($chunk === false){
				$err = socket_last_error($this->socket->getSocket());
				socket_clear_error($this->socket->getSocket());
				if($err !== SOCKET_EWOULDBLOCK and $err !== SOCKET_EAGAIN){
					$this->server->getLogger()->error("Synapse connection has disconnected unexpectedly");
					$this->connected = false;
					$this->receiveBuffer = "";
				}
			}elseif($chunk === ""){
				$this->server->getLogger()->error("Synapse connection closed by peer");
				$this->connected = false;
				$this->receiveBuffer = "";
			}else{
				$this->receiveBuffer .= $chunk;
				if(strlen($this->receiveBuffer) > 8388608){
					//对端不发 MAGIC 时缓冲无界增长:超限断开重连
					$this->server->getLogger()->error("Synapse receive buffer overflow, disconnecting");
					$this->connected = false;
					$this->receiveBuffer = "";
				}
			}
			if($this->connected and $this->sendBuffer !== ""){
				$n = @socket_write($this->socket->getSocket(), $this->sendBuffer);
				if($n !== false and $n > 0){
					//部分写保留剩余,旧实现无条件清空丢数据
					$this->sendBuffer = (string) substr($this->sendBuffer, $n);
				}
			}
		}else{
			if((($time = microtime(true)) - $this->lastCheck) >= 3){//re-connect
				$this->server->getLogger()->notice("Trying to re-connect to Synapse Server");
				if($this->socket->connect()){
					$this->connected = true;
					@socket_getpeername($this->socket->getSocket(), $address, $port);
					$this->ip = $address;
					$this->port = $port;
					$this->server->setNeedAuth(true);
				}
				$this->lastCheck = $time;
			}
		}
	}

	public function getSocket(){
		return $this->socket;
	}

	public function readPacket(){
		$pos = strpos($this->receiveBuffer, self::MAGIC_BYTES);
		if($pos === false){
			return null; //整包还没到齐
		}
		$buffer = substr($this->receiveBuffer, 0, $pos);
		$this->receiveBuffer = (string) substr($this->receiveBuffer, $pos + strlen(self::MAGIC_BYTES));
		if(strlen($buffer) < 4){
			return null; //畸形空包:丢弃并保持同步,不抛异常杀线程
		}
		$len = Binary::readLInt(substr($buffer, 0, 4));
		$buffer = substr($buffer, 4);
		if($len !== strlen($buffer)){
			$this->server->getLogger()->error("Synapse wrong packet length declared=$len actual=" . strlen($buffer) . ", dropping");
			return null;
		}
		return $buffer;
	}

	public function writePacket($data){
		if(strlen($this->sendBuffer) > 8388608){
			//断线/慢读时发送缓冲封顶,超限丢弃新包防内存耗尽
			return;
		}
		$this->sendBuffer .= Binary::writeLInt(strlen($data)) . $data . self::MAGIC_BYTES;
	}

}