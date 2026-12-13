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

namespace pocketmine\level\format\mcregion;

use pocketmine\level\format\FullChunk;
use pocketmine\level\format\LevelProvider;


use pocketmine\utils\Binary;
use pocketmine\utils\ChunkException;
use pocketmine\utils\MainLogger;

class RegionLoader{
	const VERSION = 1;
	const COMPRESSION_GZIP = 1;
	const COMPRESSION_ZLIB = 2;
	const MAX_SECTOR_LENGTH = 256 << 12; //256 sectors, (1 MiB)
	public static $COMPRESSION_LEVEL = 7;

	protected $x;
	protected $z;
	protected $filePath;
	protected $fileExtension = "mcr";
	protected $filePointer;
	protected $lastSector;
	/** @var LevelProvider */
	protected $levelProvider;
	protected $locationTable = [];
	/** @var bool[] indexes whose on-disk data failed validation; overwriting
	 * one first quarantines a copy of the whole region file */
	protected $corruptIndexes = [];
	protected $quarantined = false;

	public $lastUsed;

	public function __construct(LevelProvider $level, $regionX, $regionZ){
		$this->x = $regionX;
		$this->z = $regionZ;
		$this->levelProvider = $level;
		$this->filePath = $this->levelProvider->getPath() . "region/r.$regionX.$regionZ." . $this->fileExtension;
		$exists = file_exists($this->filePath);
		if(!$exists){
			touch($this->filePath);
		}
		$this->filePointer = @fopen($this->filePath, "r+b");
		if($this->filePointer === false){
			throw new ChunkException("Unable to open region file " . $this->filePath);
		}
		stream_set_read_buffer($this->filePointer, 1024 * 16); //16KB
		stream_set_write_buffer($this->filePointer, 1024 * 16); //16KB
		$stat = fstat($this->filePointer);
		$size = $stat === false ? 0 : $stat["size"];
		if(!$exists or $size === 0){
			//Missing, or created by touch() and then the process died
			//before createBlank() ran: no data to lose.
			$this->createBlank();
		}elseif($size < 8192){
			//Truncated location table: whatever bytes remain are the only
			//copy of something. Quarantine them, then start blank rather
			//than parsing garbage offsets and writing over the file.
			MainLogger::getLogger()->error("Region file " . $this->filePath . " is truncated (" . $size . " bytes), quarantining and reinitializing");
			$this->quarantineRegionFile();
			$this->createBlank();
		}else{
			$this->loadLocationTable();
		}

		$this->lastUsed = time();
	}

	public function __destruct(){
		if(is_resource($this->filePointer)){
			$this->writeLocationTable();
			fclose($this->filePointer);
			$this->filePointer = null;
		}
	}

	/**
	 * Copies the region file aside (once per loader) before corrupt data
	 * in it gets overwritten, so the original bytes stay recoverable by
	 * hand. Returns the quarantine path or null.
	 */
	protected function quarantineRegionFile(){
		if($this->quarantined){
			return null;
		}
		$this->quarantined = true;
		if(is_resource($this->filePointer)){
			fflush($this->filePointer);
		}
		$dest = $this->filePath . ".corrupt-" . date("Ymd-His");
		if(@copy($this->filePath, $dest)){
			MainLogger::getLogger()->error("Quarantined region file copy at " . $dest);
			return $dest;
		}
		MainLogger::getLogger()->error("Failed to quarantine region file " . $this->filePath);
		return null;
	}

	protected function markCorrupt($index){
		$this->corruptIndexes[$index] = true;
	}

	protected function isChunkGenerated($index){
		return !($this->locationTable[$index][0] === 0 or $this->locationTable[$index][1] === 0);
	}

	public function readChunk($x, $z){
		$index = self::getChunkOffset($x, $z);
		if($index < 0 or $index >= 4096){
			return null;
		}

		$this->lastUsed = time();

		if(!$this->isChunkGenerated($index)){
			return null;
		}

		fseek($this->filePointer, $this->locationTable[$index][0] << 12);
		$header = fread($this->filePointer, 4);
		if($header === false or strlen($header) < 4){
			MainLogger::getLogger()->error("Corrupted chunk header detected in " . $this->filePath . " at chunk " . $x . "," . $z . " (index " . $index . "): short read, treating chunk as not generated");
			$this->markCorrupt($index);
			return null;
		}
		$length = Binary::readInt($header);
		$compression = ord(fgetc($this->filePointer));

		if($length <= 0 or $length > self::MAX_SECTOR_LENGTH){ //Not yet generated / corrupted
			//Do not mutate the location table here: relocating the entry in
			//memory only (as the old code did) desyncs it from disk and can
			//point a later save at sectors belonging to another chunk.
			MainLogger::getLogger()->error("Corrupted chunk header detected in " . $this->filePath . " at chunk " . $x . "," . $z . " (index " . $index . ", length " . $length . "), treating chunk as not generated");
			$this->markCorrupt($index);
			return null;
		}

		if($length > ($this->locationTable[$index][1] << 12)){ //Invalid chunk, bigger than defined number of sectors
			//Do NOT expand the sector claim to match (old behaviour): the
			//extra sectors may belong to the neighbouring chunk, and a
			//later save would overwrite it. Treat as corrupt instead.
			MainLogger::getLogger()->error("Corrupted bigger chunk detected in " . $this->filePath . " at chunk " . $x . "," . $z . " (index " . $index . ", length " . $length . ", sectors " . $this->locationTable[$index][1] . "), treating chunk as not generated");
			$this->markCorrupt($index);
			return null;
		}elseif($compression !== self::COMPRESSION_ZLIB and $compression !== self::COMPRESSION_GZIP){
			MainLogger::getLogger()->error("Invalid compression type in " . $this->filePath . " at chunk " . $x . "," . $z . " (index " . $index . ", type " . $compression . ")");
			$this->markCorrupt($index);
			return null;
		}

		$chunk = $this->unserializeChunk(fread($this->filePointer, $length - 1));
		if($chunk instanceof FullChunk){
			return $chunk;
		}else{
			MainLogger::getLogger()->error("Corrupted chunk detected in " . $this->filePath . " at chunk " . $x . "," . $z . " (index " . $index . ")");
			$this->markCorrupt($index);
			return null;
		}
	}

	protected function unserializeChunk($data){
		return Chunk::fromBinary($data, $this->levelProvider);
	}

	public function chunkExists($x, $z){
		$index = self::getChunkOffset($x, $z);
		return $index >= 0 and $index < 1024 and $this->isChunkGenerated($index);
	}

	protected function saveChunk($x, $z, $chunkData){
		$length = strlen($chunkData) + 1;
		if($length + 4 > self::MAX_SECTOR_LENGTH){
			throw new ChunkException("Chunk is too big! ".($length + 4)." > ".self::MAX_SECTOR_LENGTH);
		}
		$sectors = (int) ceil(($length + 4) / 4096);
		$index = self::getChunkOffset($x, $z);
		if(isset($this->corruptIndexes[$index])){
			//This slot held data that failed validation; preserve the
			//original region bytes before the new chunk replaces them.
			$this->quarantineRegionFile();
			unset($this->corruptIndexes[$index]);
		}
		$indexChanged = false;
		if($this->locationTable[$index][1] < $sectors){
			$this->locationTable[$index][0] = $this->lastSector + 1;
			$this->lastSector += $sectors; //The GC will clean this shift "later"
			$indexChanged = true;
		}elseif($this->locationTable[$index][1] != $sectors){
			$indexChanged = true;
		}

		$this->locationTable[$index][1] = $sectors;
		$this->locationTable[$index][2] = time();

		fseek($this->filePointer, $this->locationTable[$index][0] << 12);
		$payload = str_pad(Binary::writeInt($length) . chr(self::COMPRESSION_ZLIB) . $chunkData, $sectors << 12, "\x00", STR_PAD_RIGHT);
		if(fwrite($this->filePointer, $payload) !== strlen($payload)){
			throw new ChunkException("Short write saving chunk " . $x . "," . $z . " to " . $this->filePath . " (disk full?)");
		}
		//Flush chunk data before updating the location index, so a crash
		//cannot leave the index pointing at sectors that never reached disk.
		fflush($this->filePointer);

		if($indexChanged){
			$this->writeLocationIndex($index);
		}
	}

	public function removeChunk($x, $z){
		$index = self::getChunkOffset($x, $z);
		$this->locationTable[$index][0] = 0;
		$this->locationTable[$index][1] = 0;
		$this->writeLocationIndex($index);
	}

	public function writeChunk(FullChunk $chunk) : bool{
		$this->lastUsed = time();
		$chunkData = $chunk->toBinary();
		if($chunkData === false){
			return false;
		}
		$this->saveChunk($chunk->getX() - ($this->getX() * 32), $chunk->getZ() - ($this->getZ() * 32), $chunkData);
		return true;
	}

	protected static function getChunkOffset($x, $z){
		return $x + ($z << 5);
	}

	public function close(){
		if(is_resource($this->filePointer)){
			$this->writeLocationTable();
			fclose($this->filePointer);
			$this->filePointer = null;
		}
		$this->levelProvider = null;
	}

	public function doSlowCleanUp(){
		$this->quarantineRegionFile(); //cleanup rewrites/removes entries in place
		for($i = 0; $i < 1024; ++$i){
			if($this->locationTable[$i][0] === 0 or $this->locationTable[$i][1] === 0){
				continue;
			}
			fseek($this->filePointer, $this->locationTable[$i][0] << 12);
			$chunk = fread($this->filePointer, $this->locationTable[$i][1] << 12);
			if($chunk === false or strlen($chunk) < 5){
				MainLogger::getLogger()->error("Corrupted chunk detected in " . $this->filePath . " at index " . $i . " during clean-up, removing it from index");
				$this->locationTable[$i] = [0, 0, 0];
				continue;
			}
			$length = Binary::readInt(substr($chunk, 0, 4));
			if($length <= 1 or $length > self::MAX_SECTOR_LENGTH){
				$this->locationTable[$i] = [0, 0, 0]; //Non-generated/corrupted chunk, remove it from index
				continue;
			}
			if(ord($chunk[4]) !== self::COMPRESSION_ZLIB){
				continue; //Only zlib chunks can be recompressed here, leave others untouched
			}

			try{
				$chunk = zlib_decode(substr($chunk, 5, $length - 1));
			}catch(\Throwable $e){
				MainLogger::getLogger()->error("Corrupted chunk detected in " . $this->filePath . " at index " . $i . " during clean-up, removing it from index");
				$this->locationTable[$i] = [0, 0, 0]; //Corrupted chunk, remove it
				continue;
			}
			if($chunk === false){
				MainLogger::getLogger()->error("Corrupted chunk detected in " . $this->filePath . " at index " . $i . " during clean-up, removing it from index");
				$this->locationTable[$i] = [0, 0, 0];
				continue;
			}

			$chunk = chr(self::COMPRESSION_ZLIB) . zlib_encode($chunk, ZLIB_ENCODING_DEFLATE, 9);
			$chunk = Binary::writeInt(strlen($chunk)) . $chunk;
			$sectors = (int) ceil(strlen($chunk) / 4096);
			if($sectors > $this->locationTable[$i][1]){
				$this->locationTable[$i][0] = $this->lastSector + 1;
				$this->lastSector += $sectors;
			}
			$this->locationTable[$i][1] = $sectors;
			fseek($this->filePointer, $this->locationTable[$i][0] << 12);
			fwrite($this->filePointer, str_pad($chunk, $sectors << 12, "\x00", STR_PAD_RIGHT));
			fflush($this->filePointer);
		}
		$this->writeLocationTable();
		$n = $this->cleanGarbage();
		if($n >= 0){
			$this->writeLocationTable();
		}else{
			$n = 0;
		}

		return $n;
	}

	private function cleanGarbage(){
		$sectors = [];
		$starts = [];
		$stat = fstat($this->filePointer);
		$fileSectors = $stat === false ? PHP_INT_MAX : (int) ceil($stat["size"] / 4096);
		foreach($this->locationTable as $index => $data){ //Calculate file usage
			if($data[0] === 0 or $data[1] === 0){
				$this->locationTable[$index] = [0, 0, 0];
				continue;
			}
			$starts[$index] = $data[0];
			for($i = 0; $i < $data[1]; ++$i){
				$sector = $data[0] + $i;
				if($sector < 2 or $sector >= $fileSectors or isset($sectors[$sector])){
					//Overlapping/out-of-file sector claims mean the location
					//table is already corrupt; compacting on top of it could
					//move live chunk data. Bail out and leave the file as-is.
					MainLogger::getLogger()->error("Refusing region garbage collection on " . $this->filePath . ": sector " . $sector . " (index " . $index . ") is invalid or claimed twice");
					return 0;
				}
				$sectors[$sector] = $index;
			}
		}

		if(count($sectors) === 0){
			return 0;
		}

		ksort($sectors);
		$shift = 0;
		$lastSector = 1; //First chunk - 1
		$sector = 2;
		foreach($sectors as $sector => $index){
			if(($sector - $lastSector) > 1){
				$shift += $sector - $lastSector - 1;
			}
			if($shift > 0){
				fseek($this->filePointer, $sector << 12);
				$old = fread($this->filePointer, 4096);
				if($old === false or strlen($old) < 4096){
					MainLogger::getLogger()->error("Region garbage collection on " . $this->filePath . " aborted mid-compaction: short read at sector " . $sector);
					fflush($this->filePointer);
					//Location table in memory no longer matches the file;
					//signal the caller NOT to write it back.
					return -1;
				}
				fseek($this->filePointer, ($sector - $shift) << 12);
				fwrite($this->filePointer, $old, 4096);
			}
			if($sector === $starts[$index]){
				//Only the chunk's first sector moves its start offset; doing
				//this for every sector (as the old code did) subtracted the
				//shift once per sector and corrupted multi-sector chunks.
				$this->locationTable[$index][0] -= $shift;
			}
			$lastSector = $sector;
		}
		fflush($this->filePointer);
		if($shift > 0){
			//Truncate to the end of the compacted data, not the old end.
			ftruncate($this->filePointer, (($sector - $shift) + 1) << 12);
			$this->lastSector -= $shift;
			fflush($this->filePointer);
		}
		return $shift;
	}

	protected function loadLocationTable(){
		fseek($this->filePointer, 0);
		$this->lastSector = 1;

		$raw = fread($this->filePointer, 4 * 1024 * 2); //1024 records * 4 bytes * 2 times
		if($raw === false){
			$raw = "";
		}
		$data = unpack("N*", str_pad($raw, 8192, "\x00"));
		$stat = fstat($this->filePointer);
		$fileSectors = $stat === false ? PHP_INT_MAX : (int) ceil($stat["size"] / 4096);
		for($i = 0; $i < 1024; ++$i){
			$index = $data[$i + 1];
			$this->locationTable[$i] = [$index >> 8, $index & 0xff, $data[1024 + $i + 1]];
			if($this->locationTable[$i][1] > 0 and ($this->locationTable[$i][0] < 2 or ($this->locationTable[$i][0] + $this->locationTable[$i][1]) > $fileSectors)){
				//Entry points into the header or past EOF: corrupt. Keep
				//the bytes quarantinable, treat slot as ungenerated.
				MainLogger::getLogger()->error("Corrupt location entry in " . $this->filePath . " at index " . $i . " (sector " . $this->locationTable[$i][0] . ", count " . $this->locationTable[$i][1] . ", file sectors " . $fileSectors . ")");
				$this->markCorrupt($i);
				$this->locationTable[$i] = [0, 0, $this->locationTable[$i][2]];
				continue;
			}
			if(($this->locationTable[$i][0] + $this->locationTable[$i][1] - 1) > $this->lastSector){
				$this->lastSector = $this->locationTable[$i][0] + $this->locationTable[$i][1] - 1;
			}
		}
	}

	private function writeLocationTable(){
		if(!empty($this->corruptIndexes)){
			//Rewriting the table drops corrupt entries; keep the original
			//bytes recoverable first.
			$this->quarantineRegionFile();
		}
		$write = [];

		for($i = 0; $i < 1024; ++$i){
			$write[] = (($this->locationTable[$i][0] << 8) | $this->locationTable[$i][1]);
		}
		for($i = 0; $i < 1024; ++$i){
			$write[] = $this->locationTable[$i][2];
		}
		fseek($this->filePointer, 0);
		fwrite($this->filePointer, pack("N*", ...$write), 4096 * 2);
		fflush($this->filePointer);
	}

	protected function writeLocationIndex($index){
		fseek($this->filePointer, $index << 2);
		fwrite($this->filePointer, Binary::writeInt(($this->locationTable[$index][0] << 8) | $this->locationTable[$index][1]), 4);
		fseek($this->filePointer, 4096 + ($index << 2));
		fwrite($this->filePointer, Binary::writeInt($this->locationTable[$index][2] ?? time()), 4);
		fflush($this->filePointer);
	}

	protected function createBlank(){
		fseek($this->filePointer, 0);
		ftruncate($this->filePointer, 0);
		$this->lastSector = 1;
		$table = "";
		for($i = 0; $i < 1024; ++$i){
			$this->locationTable[$i] = [0, 0];
			$table .= Binary::writeInt(0);
		}

		$time = time();
		for($i = 0; $i < 1024; ++$i){
			$this->locationTable[$i][2] = $time;
			$table .= Binary::writeInt($time);
		}

		fwrite($this->filePointer, $table, 4096 * 2);
		fflush($this->filePointer);
	}

	public function getX(){
		return $this->x;
	}

	public function getZ(){
		return $this->z;
	}

}
