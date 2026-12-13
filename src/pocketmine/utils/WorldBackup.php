<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_| \___|     |_|  |_|_|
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

namespace pocketmine\utils;

use pocketmine\Server;
use pocketmine\tile\Container;

/**
 * 世界备份:全量拷贝 worlds/ + players/,与上一份备份 size+mtime 相同的文件
 * 用硬链接去重(同文件系统时近乎增量成本,跨文件系统自动回退拷贝)。
 *
 * 一致性:拷贝前先落盘(在线玩家 save + 各世界容器标脏 + level->save(true)),
 * 拷贝在主线程同步完成——拷贝期间 tick 停顿,换来的是不需要停服且拷贝的
 * region 文件不会被并发写。世界很大时停顿明显,建议低峰定时或手动触发。
 *
 * 恢复不在运行中直接覆盖:backup restore 只校验并写 .restore-pending 标记,
 * 下次启动在加载世界之前应用(applyPendingRestore),避免运行中替换 region
 * 文件与内存区块打架。应用前先把当前 worlds/players 另存为
 * pre-restore-<时间> 备份,恢复错了还能回来。
 */
class WorldBackup{

	const MANIFEST = "backup-manifest.json";
	const PENDING = ".restore-pending";

	/** @var Server */
	private $server;

	public function __construct(Server $server){
		$this->server = $server;
	}

	public function getBackupDir() : string{
		$dir = (string) $this->server->getProperty("backup.directory", "backups");
		if($dir === ""){
			$dir = "backups";
		}
		if($dir[0] !== "/" and !preg_match('/^[A-Za-z]:[\\\\\/]/', $dir)){
			$dir = $this->server->getDataPath() . $dir;
		}
		return rtrim($dir, "/\\") . DIRECTORY_SEPARATOR;
	}

	public function getKeepCount() : int{
		return max(1, (int) $this->server->getProperty("backup.keep", 7));
	}

	/**
	 * 创建备份。$label 非空的备份受轮换保护(不被自动删除)。
	 * @return array{name:string,path:string,files:int,bytes:int,linked:int}
	 * @throws \RuntimeException
	 */
	public function create(string $label = "", bool $scheduled = false) : array{
		$this->flushToDisk();

		$base = $this->getBackupDir();
		foreach(["worlds", "players"] as $sub){
			$tree = $this->server->getDataPath() . $sub . DIRECTORY_SEPARATOR;
			if(strpos($base, $tree) === 0){
				throw new \RuntimeException("backup.directory must not be inside $sub/");
			}
		}
		if(!is_dir($base) and !mkdir($base, 0777, true) and !is_dir($base)){
			throw new \RuntimeException("Cannot create backup directory $base");
		}

		$name = date("Ymd-His") . ($label !== "" ? "-" . self::sanitizeLabel($label) : ($scheduled ? "-auto" : ""));
		$path = $base . $name;
		for($i = 2; file_exists($path); ++$i){
			$path = $base . $name . "-" . $i;
		}
		$name = basename($path);
		$tmp = $path . ".tmp-" . getmypid();
		if(!mkdir($tmp, 0777, true)){
			throw new \RuntimeException("Cannot create $tmp");
		}

		try{
			$prev = $this->latestBackupPath($base);
			$stats = ["files" => 0, "bytes" => 0, "linked" => 0];
			$manifestFiles = [];
			foreach(["worlds", "players"] as $sub){
				$src = $this->server->getDataPath() . $sub;
				if(is_dir($src)){
					$this->copyTree($src, $tmp . DIRECTORY_SEPARATOR . $sub, $sub, $prev, $stats, $manifestFiles);
				}
			}
			$manifest = [
				"name" => $name,
				"created" => date("c"),
				"label" => $label,
				"scheduled" => $scheduled,
				"protected" => $label !== "",
				"files" => $manifestFiles,
				"totalFiles" => $stats["files"],
				"totalBytes" => $stats["bytes"],
			];
			if(file_put_contents($tmp . DIRECTORY_SEPARATOR . self::MANIFEST, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false){
				throw new \RuntimeException("Cannot write backup manifest");
			}
			if(!rename($tmp, $path)){
				throw new \RuntimeException("Cannot finalize backup $path");
			}
		}catch(\Throwable $e){
			self::deleteTree($tmp);
			throw $e;
		}

		$this->rotate($base);
		return ["name" => $name, "path" => $path, "files" => $stats["files"], "bytes" => $stats["bytes"], "linked" => $stats["linked"]];
	}

	/** 拷贝前落盘:玩家数据 + 容器标脏 + 全部世界强制保存 */
	private function flushToDisk(){
		$this->server->flushAllForSave(true);
	}

	/** @return array<int,array{name:string,created:string,label:string,protected:bool,files:int,bytes:int,path:string}> 新到旧 */
	public function listBackups() : array{
		$base = $this->getBackupDir();
		$out = [];
		if(!is_dir($base)){
			return $out;
		}
		foreach(scandir($base) ?: [] as $entry){
			$path = $base . $entry;
			if($entry[0] === "." or !is_dir($path)){
				continue;
			}
			$m = self::readManifest($path);
			if($m === null){
				continue;
			}
			$out[] = [
				"name" => $entry,
				"created" => (string) ($m["created"] ?? ""),
				"label" => (string) ($m["label"] ?? ""),
				"protected" => !empty($m["protected"]),
				"files" => (int) ($m["totalFiles"] ?? 0),
				"bytes" => (int) ($m["totalBytes"] ?? 0),
				"path" => $path,
			];
		}
		usort($out, function($a, $b){
			//By creation time, not name: pre-restore-* sorts after
			//date names lexicographically and was picked as "latest".
			$c = strcmp($b["created"], $a["created"]);
			return $c !== 0 ? $c : strcmp($b["name"], $a["name"]);
		});
		return $out;
	}

	/**
	 * 校验备份完整性:manifest 可读、每个文件存在且 size 一致、
	 * 每个世界目录有 level.dat。返回错误列表,空数组=通过。
	 * @return string[]
	 */
	public function verify(string $name) : array{
		$path = $this->getBackupDir() . basename($name);
		$m = self::readManifest($path);
		if($m === null){
			return ["manifest missing or unreadable in $name"];
		}
		$errors = [];
		foreach((array) ($m["files"] ?? []) as $rel => $info){
			$file = $path . DIRECTORY_SEPARATOR . str_replace("/", DIRECTORY_SEPARATOR, $rel);
			if(!is_file($file)){
				$errors[] = "missing file: $rel";
			}elseif(filesize($file) !== (int) ($info["size"] ?? -1)){
				$errors[] = "size mismatch: $rel";
			}elseif(!empty($info["hash"]) and @hash_file("xxh128", $file) !== $info["hash"] and @hash_file("sha256", $file) !== $info["hash"]){
				$errors[] = "hash mismatch: $rel";
			}
			if(count($errors) >= 20){
				$errors[] = "... (truncated)";
				break;
			}
		}
		$worldsDir = $path . DIRECTORY_SEPARATOR . "worlds";
		$hasWorld = false;
		if(is_dir($worldsDir)){
			foreach(scandir($worldsDir) ?: [] as $world){
				if($world[0] === "." or !is_dir($worldsDir . DIRECTORY_SEPARATOR . $world)){
					continue;
				}
				if(!is_file($worldsDir . DIRECTORY_SEPARATOR . $world . DIRECTORY_SEPARATOR . "level.dat")){
					$errors[] = "world $world has no level.dat";
				}else{
					$hasWorld = true;
				}
			}
		}
		if(!$hasWorld){
			$errors[] = "backup contains no world with level.dat";
		}
		return $errors;
	}

	/**
	 * 登记下次启动恢复。校验通过才写标记。
	 * @throws \RuntimeException
	 */
	public function scheduleRestore(string $name){
		$name = basename($name);
		$errors = $this->verify($name);
		if($errors !== []){
			throw new \RuntimeException("Backup $name failed verification: " . implode("; ", array_slice($errors, 0, 5)));
		}
		$base = $this->getBackupDir();
		if(file_put_contents($base . self::PENDING, $name . "\n") === false){
			throw new \RuntimeException("Cannot write restore marker in $base");
		}
	}

	public function cancelRestore() : bool{
		$marker = $this->getBackupDir() . self::PENDING;
		return is_file($marker) and unlink($marker);
	}

	/**
	 * 启动时应用待恢复备份(加载世界之前调用)。
	 * 当前 worlds/players 先整体改名保留为 pre-restore 备份目录。
	 * 返回应用的备份名,无待恢复返回 null。
	 */
	public static function applyPendingRestore(string $dataPath, string $backupDir, $logger = null) : ?string{
		$marker = $backupDir . self::PENDING;
		if(!is_file($marker)){
			return null;
		}
		$name = basename(trim((string) file_get_contents($marker)));
		$src = $backupDir . $name;
		if($name === "" or self::readManifest($src) === null){
			if($logger !== null){
				$logger->critical("[Backup] Pending restore '$name' is invalid, skipping (marker kept for inspection)");
			}
			return null;
		}
		//Re-verify at apply time (backup may have been damaged after
		//scheduling) and require both subtrees: restoring only one
		//produces a mixed world/players state.
		$manifest = self::readManifest($src);
		foreach((array) ($manifest["files"] ?? []) as $rel => $info){
			$file = $src . DIRECTORY_SEPARATOR . str_replace("/", DIRECTORY_SEPARATOR, $rel);
			if(!is_file($file) or filesize($file) !== (int) ($info["size"] ?? -1)){
				throw new \RuntimeException("Pending restore '$name' failed verification at apply time: $rel");
			}
			if(!empty($info["hash"]) and @hash_file("xxh128", $file) !== $info["hash"] and @hash_file("sha256", $file) !== $info["hash"]){
				throw new \RuntimeException("Pending restore '$name' hash mismatch at apply time: $rel");
			}
		}
		foreach(["worlds", "players"] as $sub){
			if(!is_dir($src . DIRECTORY_SEPARATOR . $sub)){
				throw new \RuntimeException("Pending restore '$name' is missing $sub/; refusing partial restore");
			}
		}
		$stamp = date("Ymd-His") . "-" . getmypid() . "-" . mt_rand(1000, 9999);
		foreach(["worlds", "players"] as $sub){
			$cur = $dataPath . $sub;
			$from = $src . DIRECTORY_SEPARATOR . $sub;
			if(!is_dir($from)){
				continue;
			}
			if(is_dir($cur)){
				$keep = $backupDir . "pre-restore-" . $stamp . DIRECTORY_SEPARATOR . $sub;
				if(!is_dir(dirname($keep))){
					mkdir(dirname($keep), 0777, true);
				}
				if(!rename($cur, $keep)){
					throw new \RuntimeException("Cannot move current $sub aside for restore");
				}
			}
			$stats = ["files" => 0, "bytes" => 0, "linked" => 0];
			$manifestFiles = [];
			self::copyTreeStatic($from, $cur, $sub, null, $stats, $manifestFiles);
		}
		//pre-restore 目录补 manifest,便于 list/再次恢复
		$preDir = $backupDir . "pre-restore-" . $stamp;
		if(is_dir($preDir)){
			$files = [];
			$stats = ["files" => 0, "bytes" => 0, "linked" => 0];
			foreach(["worlds", "players"] as $sub){
				if(is_dir($preDir . DIRECTORY_SEPARATOR . $sub)){
					self::scanTree($preDir . DIRECTORY_SEPARATOR . $sub, $sub, $stats, $files);
				}
			}
			file_put_contents($preDir . DIRECTORY_SEPARATOR . self::MANIFEST, json_encode([
				"name" => basename($preDir),
				"created" => date("c"),
				"label" => "pre-restore",
				"scheduled" => false,
				"protected" => true,
				"files" => $files,
				"totalFiles" => $stats["files"],
				"totalBytes" => $stats["bytes"],
			], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
		}
		unlink($marker);
		if($logger !== null){
			$logger->warning("[Backup] Restored backup '$name' (previous data kept in pre-restore-$stamp)");
		}
		return $name;
	}

	/** 轮换:未受保护的备份只保留最近 keep 份 */
	private function rotate(string $base){
		$keep = $this->getKeepCount();
		$unprotected = [];
		foreach($this->listBackups() as $b){
			if(!$b["protected"]){
				$unprotected[] = $b;
			}
		}
		$pending = null;
		$marker = $base . self::PENDING;
		if(is_file($marker)){
			$pending = basename(trim((string) file_get_contents($marker)));
		}
		$newest = $unprotected[0]["name"] ?? null;
		foreach(array_slice($unprotected, $keep) as $old){
			if($old["name"] === $pending or $old["name"] === $newest){
				continue; //never rotate out a scheduled restore / just-created backup (clock skew)
			}
			self::deleteTree($old["path"]);
			$this->server->getLogger()->info("[Backup] Rotated out old backup " . $old["name"]);
		}
	}

	private function latestBackupPath(string $base) : ?string{
		$list = $this->listBackups();
		return $list === [] ? null : $list[0]["path"];
	}

	private function copyTree(string $src, string $dst, string $rel, ?string $prevBase, array &$stats, array &$manifestFiles){
		self::copyTreeStatic($src, $dst, $rel, $prevBase, $stats, $manifestFiles);
	}

	private static function copyTreeStatic(string $src, string $dst, string $rel, ?string $prevBase, array &$stats, array &$manifestFiles){
		if(!is_dir($dst) and !mkdir($dst, 0777, true) and !is_dir($dst)){
			throw new \RuntimeException("Cannot create $dst");
		}
		foreach(scandir($src) ?: [] as $entry){
			if($entry === "." or $entry === ".."){
				continue;
			}
			$s = $src . DIRECTORY_SEPARATOR . $entry;
			$d = $dst . DIRECTORY_SEPARATOR . $entry;
			$r = $rel . "/" . $entry;
			if(is_link($s)){
				continue; //never follow symlinks (loops / escaping the tree)
			}
			if(is_dir($s)){
				self::copyTreeStatic($s, $d, $r, $prevBase, $stats, $manifestFiles);
			}elseif(is_file($s)){
				$size = filesize($s);
				$mtime = filemtime($s);
				//Content hash: size+mtime (second resolution) dedup
				//silently linked stale content when a region file was
				//rewritten same-size within the same second.
				$hash = @hash_file("xxh128", $s);
				if($hash === false){
					$hash = @hash_file("sha256", $s);
				}
				$linked = false;
				if($prevBase !== null and $hash !== false){
					$prevFile = $prevBase . DIRECTORY_SEPARATOR . str_replace("/", DIRECTORY_SEPARATOR, $r);
					if(is_file($prevFile) and filesize($prevFile) === $size and @hash_file("xxh128", $prevFile) === $hash){
						$linked = @link($prevFile, $d);
					}
				}
				if(!$linked and !copy($s, $d)){
					throw new \RuntimeException("Cannot copy $s to $d");
				}
				if($mtime !== false){
					touch($d, $mtime);
				}
				$stats["files"]++;
				$stats["bytes"] += (int) $size;
				if($linked){
					$stats["linked"]++;
				}
				$manifestFiles[$r] = ["size" => (int) $size, "mtime" => (int) $mtime, "hash" => $hash === false ? null : $hash];
			}
		}
	}

	private static function scanTree(string $src, string $rel, array &$stats, array &$manifestFiles){
		foreach(scandir($src) ?: [] as $entry){
			if($entry === "." or $entry === ".."){
				continue;
			}
			$s = $src . DIRECTORY_SEPARATOR . $entry;
			$r = $rel . "/" . $entry;
			if(is_dir($s)){
				self::scanTree($s, $r, $stats, $manifestFiles);
			}elseif(is_file($s)){
				$stats["files"]++;
				$stats["bytes"] += (int) filesize($s);
				$h = @hash_file("xxh128", $s);
				$manifestFiles[$r] = ["size" => (int) filesize($s), "mtime" => (int) filemtime($s), "hash" => $h === false ? null : $h];
			}
		}
	}

	public static function readManifest(string $backupPath) : ?array{
		$file = $backupPath . DIRECTORY_SEPARATOR . self::MANIFEST;
		if(!is_file($file)){
			return null;
		}
		$data = json_decode((string) file_get_contents($file), true);
		return is_array($data) ? $data : null;
	}

	public static function deleteTree(string $path){
		if(is_link($path) or is_file($path)){
			unlink($path);
			return;
		}
		if(!is_dir($path)){
			return;
		}
		foreach(scandir($path) ?: [] as $entry){
			if($entry !== "." and $entry !== ".."){
				self::deleteTree($path . DIRECTORY_SEPARATOR . $entry);
			}
		}
		rmdir($path);
	}

	private static function sanitizeLabel(string $label) : string{
		$label = preg_replace('/[^A-Za-z0-9._-]+/', '-', $label);
		return trim((string) $label, "-.") ?: "manual";
	}
}
