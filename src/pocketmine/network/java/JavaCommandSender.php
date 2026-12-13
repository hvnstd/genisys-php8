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
use pocketmine\entity\Effect;
use pocketmine\level\Position;
use pocketmine\math\Vector3;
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
		$this->perm->recalculatePermissions();
	}

	public function closePermissions(){
		$this->perm->clearPermissions();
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

	//---- 玩家面:与 PE Player 同名同语义,供内置命令自目标/按名目标使用 ----

	public function getSession() : JavaSession{
		return $this->session;
	}

	/** 命令里 $sender->x/y/z 相对坐标用 */
	public function __get($name){
		if($name === "x"){
			return $this->session->getX();
		}
		if($name === "y"){
			return $this->session->getY();
		}
		if($name === "z"){
			return $this->session->getZ();
		}
		return null;
	}

	public function __isset($name){
		return $name === "x" or $name === "y" or $name === "z";
	}

	public function getDisplayName(){
		return $this->getName();
	}

	public function isOnline() : bool{
		return $this->session->isOnline();
	}

	public function canSee($player) : bool{
		return true; //Java 会话无隐身系统
	}

	public function getLevel(){
		return $this->session->getLevel();
	}

	public function getPosition() : Position{
		return $this->session->getPosition();
	}

	public function getX() : float{
		return $this->session->getX();
	}

	public function getY() : float{
		return $this->session->getY();
	}

	public function getZ() : float{
		return $this->session->getZ();
	}

	public function getYaw() : float{
		return $this->session->getYaw();
	}

	public function getPitch() : float{
		return $this->session->getPitch();
	}

	public function teleport($pos, $yaw = null, $pitch = null) : bool{
		return $this->session->teleport($pos, $yaw, $pitch);
	}

	public function getGamemode() : int{
		return $this->session->getGamemode();
	}

	public function setGamemode(int $gm) : bool{
		return $this->session->setGamemode($gm);
	}

	public function getHealth() : float{
		return $this->session->getHealth();
	}

	public function setHealth(float $health){
		$this->session->setHealth($health);
	}

	public function getInventory() : JavaPlayerInventory{
		return new JavaPlayerInventory($this->session);
	}

	/** /clear 语义直通:maxCount=0 只计数 */
	public function clearInventory($peId = null, $peMeta = null, int $maxCount = -1) : int{
		return $this->session->clearInventory($peId, $peMeta, $maxCount);
	}

	public function addExperience(int $n){
		$this->session->addExperience($n);
	}

	public function addExpLevel($levels){
		$this->session->addExpLevel($levels);
	}

	public function addEffect(Effect $effect){
		$this->session->addCommandEffect($effect);
	}

	public function removeEffect(int $id){
		$this->session->removeCommandEffect($id);
	}

	/** @return Effect[] */
	public function getEffects() : array{
		return $this->session->getCommandEffects();
	}

	public function hasEffect(int $id) : bool{
		return $this->session->hasCommandEffect($id);
	}

	public function setSpawn(Position $pos){
		$this->session->setSpawnPoint($pos);
	}

	public function getSpawn() : Position{
		$sp = $this->session->getSpawnPoint();
		$levelName = $this->session->getSpawnLevelName();
		$level = $levelName !== null
			? Server::getInstance()->getLevelByName($levelName) : null;
		return new Position($sp[0], $sp[1], $sp[2], $level ?? $this->session->getLevel());
	}

	public function getAddress() : string{
		return $this->session->getIp();
	}

	public function kick(string $reason = ""){
		$this->session->kick($reason);
	}
}