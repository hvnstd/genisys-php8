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


class SynapseSocket{
	private $socket;
	/** @var \ThreadedLogger */
	private $logger;
	private $interface;
	private $port;

	public function __construct(\ThreadedLogger $logger, $port = 10305, $interface = "127.0.0.1"){
		$this->logger = $logger;
		$this->interface = $interface;
		$this->port = $port;
		$this->connect();
	}

	public function connect(){
		if($this->socket !== null){
			@socket_close($this->socket); //重连不泄漏旧 socket
			$this->socket = null;
		}
		$this->socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
		//非阻塞 connect + select 超时:阻塞 connect 在对端丢包时挂到 OS 超时(分钟级),
		//期间 shutdown 标志无人检查、quit 的 join 一并挂死
		$connected = false;
		if($this->socket !== false){
			socket_set_nonblock($this->socket);
			if(@socket_connect($this->socket, $this->interface, $this->port)){
				$connected = true;
			}elseif(socket_last_error($this->socket) === SOCKET_EINPROGRESS or socket_last_error($this->socket) === SOCKET_EALREADY){
				$write = [$this->socket];
				$read = null;
				$except = [$this->socket];
				if(@socket_select($read, $write, $except, 5) > 0 and socket_get_option($this->socket, SOL_SOCKET, SO_ERROR) === 0){
					$connected = true;
				}
			}
		}
		if(!$connected){
			$this->logger->critical("Synapse Client can't connect $this->interface:$this->port");
			$this->logger->error("Socket error: " . socket_strerror(socket_last_error()));
			return false;
		}
		$this->logger->info("Synapse has connected to $this->interface:$this->port");
		return true; //socket 已是非阻塞
	}

	public function getSocket(){
		return $this->socket;
	}

	public function close(){
		if($this->socket !== null){
			@socket_close($this->socket);
			$this->socket = null;
		}
	}
}