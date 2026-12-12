<?php

/*
 * Java Edition interop layer.
 *
 * Architecture adapted from BigBrother by shoghicp (Shoghi Cervantes),
 * a PocketMine plugin that lets Java Edition clients join PocketMine
 * servers, licensed under the GNU Lesser General Public License v3
 * (LGPL-3.0). This implementation is a rewrite for Genisys (MCPE 0.14)
 * targeting Java Edition 1.19.2 (protocol 760); protocol fields were
 * cross-checked against BigBrother and minecraft-data. See README.md
 * in this directory for the full attribution notice.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_|  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|_|
 *
 * Java 玩家的命令发送者适配器:让 1.19.2 客户端可以用服务端原生命令。
 *
 */

namespace pocketmine\network\java;

use pocketmine\command\CommandSender;
use pocketmine\permission\PermissibleBase;
use pocketmine\permission\Permission;
use pocketmine\permission\PermissionAttachment;
use pocketmine\plugin\Plugin;
use pocketmine\Server;
use pocketmine\utils\TextFormat;

class JavaCommandSender implements CommandSender{

	/** @var JavaSession */
	private $session;
	/** @var PermissibleBase */
	private $perm;

	public function __construct(JavaSession $session){
		$this->session = $session;
		$this->perm = new PermissibleBase($this);
	}

	public function sendMessage($message){
		$this->session->sendSystemChat(TextFormat::clean((string)$message));
	}

	public function getServer(){
		return Server::getInstance();
	}

	public function getName(){
		return (string)$this->session->getUsername();
	}

	public function isOp(){
		return Server::getInstance()->isOp($this->getName());
	}

	public function setOp($value){
		//命令系统只读;op 由 ops.txt 管理
	}

	public function isPermissionSet($name){
		return $this->perm->isPermissionSet($name);
	}

	public function hasPermission($name){
		return $this->perm->hasPermission($name);
	}

	public function addAttachment(Plugin $plugin, $name = null, $value = null){
		return $this->perm->addAttachment($plugin, $name, $value);
	}

	public function removeAttachment(PermissionAttachment $attachment){
		$this->perm->removeAttachment($attachment);
	}

	public function recalculatePermissions(){
		$this->perm->recalculatePermissions();
	}

	public function getEffectivePermissions(){
		return $this->perm->getEffectivePermissions();
	}
}