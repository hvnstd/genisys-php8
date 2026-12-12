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

namespace pocketmine\command\defaults;

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\network\java\JavaCommandSender;
use pocketmine\network\java\JavaInterface;
use pocketmine\Player;

abstract class VanillaCommand extends Command{
	const MAX_COORD = 30000000;
	const MIN_COORD = -30000000;

	public function __construct($name, $description = "", $usageMessage = null, array $aliases = []){
		parent::__construct($name, $description, $usageMessage, $aliases);
	}

	protected function getInteger(CommandSender $sender, $value, $min = self::MIN_COORD, $max = self::MAX_COORD){
		$i = (int) $value;

		if($i < $min){
			$i = $min;
		}elseif($i > $max){
			$i = $max;
		}

		return $i;
	}

	protected function getRelativeDouble($original, CommandSender $sender, $input, $min = self::MIN_COORD, $max = self::MAX_COORD){
		if($input[0] === "~"){
			$value = $this->getDouble($sender, substr($input, 1));

			return $original + $value;
		}

		return $this->getDouble($sender, $input, $min, $max);
	}

	/** 发送者是否为玩家(PE Player 或 Java 会话适配器),自目标命令用 */
	protected function isPlayerSender(CommandSender $sender) : bool{
		return $sender instanceof Player or $sender instanceof JavaCommandSender;
	}

	/**
	 * 按名解析命令目标:先 PE 玩家,再 Java 在线会话(返回其命令适配器,
	 * 玩家面与 Player 同名同语义)。自目标(名字=自己)自然命中。
	 * @return Player|JavaCommandSender|null
	 */
	protected function resolvePlayerTarget(CommandSender $sender, string $name, bool $exact = false){
		$server = $sender->getServer();
		$player = $exact ? $server->getPlayerExact($name) : $server->getPlayer($name);
		if($player !== null){
			return $player;
		}
		if($sender instanceof JavaCommandSender and strcasecmp($sender->getName(), $name) === 0){
			return $sender;
		}
		foreach($server->getNetwork()->getInterfaces() as $interface){
			if($interface instanceof JavaInterface){
				$session = $interface->getSessionByName($name, $exact);
				if($session !== null){
					return $session->getCommandSender();
				}
			}
		}
		return null;
	}

	protected function getDouble(CommandSender $sender, $value, $min = self::MIN_COORD, $max = self::MAX_COORD){
		$i = (float) $value;

		if($i < $min){
			$i = $min;
		}elseif($i > $max){
			$i = $max;
		}

		return $i;
	}
}