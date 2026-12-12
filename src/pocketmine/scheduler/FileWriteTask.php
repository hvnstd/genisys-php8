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

namespace pocketmine\scheduler;

class FileWriteTask extends AsyncTask{

	private $path;
	private $contents;
	private $flags;

	public function __construct($path, $contents, $flags = 0){
		$this->path = $path;
		$this->contents = $contents;
		$this->flags = (int) $flags;
	}

	public function onRun(){
		try{
			if(!self::writeAtomically($this->path, $this->contents, (int) $this->flags)){
				error_log("FileWriteTask: failed to write " . $this->path);
			}
		}catch (\Throwable $e){
			error_log("FileWriteTask: failed to write " . $this->path . ": " . $e->getMessage());
		}
	}

	/**
	 * Writes $contents to $path atomically: the data goes to a unique
	 * temporary file in the same directory first and is then renamed over
	 * the target, so a crash or a concurrent writer can never leave a
	 * truncated/interleaved file behind (readers see the old or the new
	 * contents, never a mixture). Concurrent atomic writes to the same
	 * path are serialized by the rename; the last rename wins.
	 *
	 * FILE_APPEND cannot be done atomically this way and falls back to a
	 * plain append.
	 *
	 * @param string $path
	 * @param string $contents
	 * @param int $flags file_put_contents() flags
	 * @return bool
	 */
	public static function writeAtomically($path, $contents, $flags = 0){
		$flags = (int) $flags;
		if(($flags & FILE_APPEND) !== 0){
			return file_put_contents($path, $contents, $flags) !== false;
		}

		$dir = dirname($path);
		$tmp = $dir . DIRECTORY_SEPARATOR . "." . basename($path) . "." . getmypid() . "." . str_replace(".", "", uniqid("", true)) . ".tmp";
		$handle = @fopen($tmp, "wb");
		if($handle === false){
			return false;
		}
		$written = 0;
		$length = strlen($contents);
		while($written < $length){
			$result = fwrite($handle, substr($contents, $written));
			if($result === false or $result === 0){
				fclose($handle);
				@unlink($tmp);
				return false;
			}
			$written += $result;
		}
		fflush($handle);
		if(function_exists("fsync")){
			@fsync($handle); //rename 前落盘,防崩溃后新文件内容为空
		}
		fclose($handle);

		if(@rename($tmp, $path)){
			return true;
		}
		//Windows rename() refuses to overwrite an existing file.
		if(file_exists($path) and @unlink($path) and @rename($tmp, $path)){
			return true;
		}
		@unlink($tmp);
		return false;
	}
}
