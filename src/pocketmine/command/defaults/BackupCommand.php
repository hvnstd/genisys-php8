<?php

namespace pocketmine\command\defaults;

use pocketmine\command\CommandSender;
use pocketmine\utils\TextFormat;
use pocketmine\utils\WorldBackup;

class BackupCommand extends VanillaCommand{

	public function __construct($name){
		parent::__construct(
			$name,
			"Create, list and restore world backups",
			"/backup <create [label]|list|restore <name>|cancel-restore>"
		);
		$this->setPermission("pocketmine.command.backup");
	}

	public function execute(CommandSender $sender, $currentAlias, array $args){
		if(!$this->testPermission($sender)){
			return true;
		}
		$backup = new WorldBackup($sender->getServer());
		$sub = strtolower((string) array_shift($args));

		switch($sub){
			case "create":
				$label = implode("-", $args);
				$sender->sendMessage(TextFormat::YELLOW . "[Backup] Saving worlds and creating backup, server may pause briefly...");
				try{
					$r = $backup->create($label);
					$sender->sendMessage(TextFormat::GREEN . "[Backup] Created " . $r["name"] . " (" . $r["files"] . " files, " . self::humanBytes($r["bytes"]) . ", " . $r["linked"] . " hardlinked)");
				}catch(\Throwable $e){
					$sender->sendMessage(TextFormat::RED . "[Backup] Failed: " . $e->getMessage());
				}
				return true;

			case "list":
				$list = $backup->listBackups();
				if($list === []){
					$sender->sendMessage("[Backup] No backups yet. Use /backup create");
					return true;
				}
				$sender->sendMessage("[Backup] " . count($list) . " backup(s), newest first:");
				foreach($list as $b){
					$sender->sendMessage(" - " . $b["name"] . "  " . $b["created"] . "  " . $b["files"] . " files, " . self::humanBytes($b["bytes"]) . ($b["protected"] ? "  [protected]" : ""));
				}
				return true;

			case "restore":
				$name = (string) array_shift($args);
				if($name === ""){
					$sender->sendMessage(TextFormat::RED . "Usage: /backup restore <name>  (see /backup list)");
					return true;
				}
				try{
					$backup->scheduleRestore($name);
					$sender->sendMessage(TextFormat::YELLOW . "[Backup] Restore of '$name' verified and scheduled.");
					$sender->sendMessage(TextFormat::YELLOW . "[Backup] Restart the server to apply it. Current data will be kept as a pre-restore backup.");
				}catch(\Throwable $e){
					$sender->sendMessage(TextFormat::RED . "[Backup] " . $e->getMessage());
				}
				return true;

			case "cancel-restore":
				$sender->sendMessage($backup->cancelRestore() ? "[Backup] Pending restore cancelled." : "[Backup] No pending restore.");
				return true;

			default:
				$sender->sendMessage($this->getUsage());
				return true;
		}
	}

	private static function humanBytes(int $bytes) : string{
		if($bytes >= 1073741824){
			return round($bytes / 1073741824, 2) . " GiB";
		}
		if($bytes >= 1048576){
			return round($bytes / 1048576, 1) . " MiB";
		}
		if($bytes >= 1024){
			return round($bytes / 1024, 1) . " KiB";
		}
		return $bytes . " B";
	}
}
