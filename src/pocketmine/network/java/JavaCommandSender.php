<?php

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