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

namespace pocketmine\level\format\generic;

use pocketmine\level\format\LevelProvider;
use pocketmine\level\generator\Generator;
use pocketmine\level\Level;
use pocketmine\math\Vector3;
use pocketmine\nbt\NBT;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\nbt\tag\LongTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\scheduler\FileWriteTask;
use pocketmine\utils\LevelException;

abstract class BaseLevelProvider implements LevelProvider{
	/** @var Level */
	protected $level;
	/** @var string */
	protected $path;
	/** @var CompoundTag */
	protected $levelData;

	public function __construct(Level $level, $path){
		$this->level = $level;
		$this->path = $path;
		if(!file_exists($this->path)){
			mkdir($this->path, 0777, true);
		}
		$this->levelData = self::readLevelDataFile($this->getPath() . "level.dat");
		if($this->levelData === null){
			//Corrupt/truncated level.dat: quarantine the original bytes
			//and fall back to the .bak copy kept by saveLevelData(),
			//instead of failing the world load or (worse) regenerating
			//over it. Only give up when both copies are unreadable.
			$bak = $this->getPath() . "level.dat.bak";
			$recovered = file_exists($bak) ? self::readLevelDataFile($bak) : null;
			if($recovered === null){
				throw new LevelException("Invalid level.dat (and no readable level.dat.bak)");
			}
			$quarantine = $this->getPath() . "level.dat.corrupt-" . date("Ymd-His");
			@rename($this->getPath() . "level.dat", $quarantine);
			@copy($bak, $this->getPath() . "level.dat");
			$this->level->getServer()->getLogger()->error("level.dat was corrupt, quarantined to " . $quarantine . " and restored from level.dat.bak");
			$this->levelData = $recovered;
		}

		if(!isset($this->levelData->generatorName)){
			$this->levelData->generatorName = new StringTag("generatorName", Generator::getGenerator("DEFAULT"));
		}

		if(!isset($this->levelData->generatorOptions)){
			$this->levelData->generatorOptions = new StringTag("generatorOptions", "");
		}
	}

	public function getPath(){
		return $this->path;
	}

	public function getServer(){
		return $this->level->getServer();
	}

	public function getLevel(){
		return $this->level;
	}

	public function getName() : string{
		return $this->levelData["LevelName"];
	}

	public function getTime(){
		return $this->levelData["Time"];
	}

	public function setTime($value){
		$this->levelData->Time = new IntTag("Time", (int) $value);
	}

	public function getSeed(){
		return $this->levelData["RandomSeed"];
	}

	public function setSeed($value){
		$this->levelData->RandomSeed = new LongTag("RandomSeed", (int) $value);
	}

	public function getSpawn(){
		return new Vector3((float) $this->levelData["SpawnX"], (float) $this->levelData["SpawnY"], (float) $this->levelData["SpawnZ"]);
	}

	public function setSpawn(Vector3 $pos){
		$this->levelData->SpawnX = new IntTag("SpawnX", (int) $pos->x);
		$this->levelData->SpawnY = new IntTag("SpawnY", (int) $pos->y);
		$this->levelData->SpawnZ = new IntTag("SpawnZ", (int) $pos->z);
	}

	public function doGarbageCollection(){

	}

	/**
	 * @return CompoundTag
	 */
	public function getLevelData(){
		return $this->levelData;
	}

	private static function readLevelDataFile($path){
		try{
			$raw = @file_get_contents($path);
			if($raw === false or $raw === ""){
				return null;
			}
			$nbt = new NBT(NBT::BIG_ENDIAN);
			$nbt->readCompressed($raw);
			$levelData = $nbt->getData();
			return ($levelData !== null and $levelData->Data instanceof CompoundTag) ? $levelData->Data : null;
		}catch(\Throwable $e){
			return null;
		}
	}

	public function saveLevelData(){
		$nbt = new NBT(NBT::BIG_ENDIAN);
		$nbt->setData(new CompoundTag("", [
			"Data" => $this->levelData
		]));
		$buffer = $nbt->writeCompressed();
		if(!FileWriteTask::writeAtomically($this->getPath() . "level.dat", $buffer)){
			$this->getServer()->getLogger()->error("Failed to save level.dat for level " . $this->getName());
		}else{
			//Keep a second copy for corrupt-main recovery above.
			FileWriteTask::writeAtomically($this->getPath() . "level.dat.bak", $buffer);
		}
	}


}