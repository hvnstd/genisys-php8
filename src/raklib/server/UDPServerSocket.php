<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 */

namespace raklib\server;

use raklib\RakLib;

class UDPServerSocket{
	/** @var resource */
	public $socket;
	/** @var \ThreadedLogger */
	private $logger;
	/** @var int */
	private $port;
	/** @var string */
	private $interface;
	/** @var int */
	private $sendBuffer;
	/** @var int */
	private $recvBuffer;

	public function __construct(\ThreadedLogger $logger, $port = 19132, $interface = "0.0.0.0"){
		$this->logger = $logger;
		$this->port = (int) $port;
		$this->interface = $interface;
		$this->sendBuffer = 1024 * 1024 * 8;
		$this->recvBuffer = 1024 * 1024 * 8;

		$this->socket = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
		if($this->socket === false){
			$logger->critical("**** FAILED TO CREATE SOCKET: " . socket_strerror(socket_last_error()) . "!");
			exit(1);
		}

		// SO_REUSEADDR + SO_REUSEPORT 必须在 bind 之前设置,否则 TIME_WAIT 状态下 bind 失败(macOS 上 UDP 需要 SO_REUSEPORT)
		socket_set_option($this->socket, SOL_SOCKET, SO_REUSEADDR, 1);
		if(defined('SO_REUSEPORT')){
			@socket_set_option($this->socket, SOL_SOCKET, SO_REUSEPORT, 1);
		}

		if(@socket_bind($this->socket, $interface, $port) === true){
			$this->setSendBuffer(1024 * 1024 * 8)->setRecvBuffer(1024 * 1024 * 8);
			socket_set_nonblock($this->socket);
		}else{
			$logger->critical("**** FAILED TO BIND TO " . $interface . ":" . $port . "!", true, true, 0);
			$logger->critical("Perhaps a server is already running on that port?", true, true, 0);
			socket_close($this->socket);
			exit(1);
		}
	}

	public function getSocket(){
		return $this->socket;
	}

	public function readPacket(&$buffer, &$source, &$port){
		return socket_recvfrom($this->socket, $buffer, 65535, 0, $source, $port);
	}

	/**
	 * @param string $buffer
	 * @param string $dest
	 * @param int    $port
	 *
	 * @return int
	 */
	public function writePacket($buffer, $dest, $port){
		return socket_sendto($this->socket, $buffer, strlen($buffer), 0, $dest, $port);
	}

	/**
	 * @param int $size
	 *
	 * @return $this
	 */
	public function setSendBuffer($size){
		socket_set_option($this->socket, SOL_SOCKET, SO_SNDBUF, $size);
		return $this;
	}

	public function setRecvBuffer($size){
		socket_set_option($this->socket, SOL_SOCKET, SO_RCVBUF, $size);
		return $this;
	}

	public function close(){
		if($this->socket !== null){
			socket_close($this->socket);
			$this->socket = null;
		}
	}
}
