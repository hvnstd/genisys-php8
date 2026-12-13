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

namespace pocketmine\utils;
use pocketmine\scheduler\FileWriteTask;
use pocketmine\Server;


/**
 * Class Config
 *
 * Config Class for simple config manipulation of multiple formats.
 */
class Config{
	const DETECT = -1; //Detect by file extension
	const PROPERTIES = 0; // .properties
	const CNF = Config::PROPERTIES; // .cnf
	const JSON = 1; // .js, .json
	const YAML = 2; // .yml, .yaml
	//const EXPORT = 3; // .export, .xport
	const SERIALIZED = 4; // .sl
	const ENUM = 5; // .txt, .list, .enum
	const ENUMERATION = Config::ENUM;

	/** @var array */
	private $config = [];

	private $nestedCache = [];

	private $defaults = [];

	/** @var string */
	private $file;
	/** @var boolean */
	private $correct = false;
	/** @var integer */
	private $type = Config::DETECT;

	public static $formats = [
		"properties" => Config::PROPERTIES,
		"cnf" => Config::CNF,
		"conf" => Config::CNF,
		"config" => Config::CNF,
		"json" => Config::JSON,
		"js" => Config::JSON,
		"yml" => Config::YAML,
		"yaml" => Config::YAML,
		//"export" => Config::EXPORT,
		//"xport" => Config::EXPORT,
		"sl" => Config::SERIALIZED,
		"serialize" => Config::SERIALIZED,
		"txt" => Config::ENUM,
		"list" => Config::ENUM,
		"enum" => Config::ENUM,
	];

	/**
	 * @param string $file     Path of the file to be loaded
	 * @param int    $type     Config type to load, -1 by default (detect)
	 * @param array  $default  Array with the default values that will be written to the file if it did not exist
	 * @param null   &$correct Sets correct to true if everything has been loaded correctly
	 */
	public function __construct($file, $type = Config::DETECT, $default = [], &$correct = null){
		$this->load($file, $type, $default);
		$correct = $this->correct;
	}

	/**
	 * Removes all the changes in memory and loads the file again
	 */
	public function reload(){
		$oldConfig = $this->config;
		$this->nestedCache = [];
		$this->correct = false;
		if(!$this->load($this->file, $this->type, $this->defaults)){
			//Load failed (e.g. unknown extension): keep the in-memory
			//config instead of discarding it for a file that is fine.
			$this->config = $oldConfig;
			$this->correct = true;
		}
	}

	/**
	 * @param $str
	 *
	 * @return mixed
	 */
	public static function fixYAMLIndexes($str){
		return preg_replace("#^([ ]*)([a-zA-Z_]{1}[ ]*)\\:$#m", "$1\"$2\":", $str);
	}

	/**
	 * @param       $file
	 * @param int   $type
	 * @param array $default
	 *
	 * @return bool
	 */
	public function load($file, $type = Config::DETECT, $default = []){
		$this->correct = true;
		$this->type = (int) $type;
		$this->file = $file;
		if(!is_array($default)){
			$default = [];
		}
		if($default !== []){
			$this->defaults = $default;
		}
		if($this->type === Config::DETECT){
			//Detect before the missing-file branch too: previously a
			//DETECT config for a nonexistent file saved with type -1,
			//writing an empty file and discarding all defaults (and
			//blocking PluginBase::saveDefaultConfig() forever).
			$extension = explode(".", basename($this->file));
			$extension = strtolower(trim(array_pop($extension)));
			if(isset(Config::$formats[$extension])){
				$this->type = Config::$formats[$extension];
			}else{
				$this->correct = false;
			}
		}
		if(!file_exists($file)){
			$this->config = $default;
			$this->save();
		}else{
			if($this->correct === true){
				$content = file_get_contents($this->file);
				switch($this->type){
					case Config::PROPERTIES:
					case Config::CNF:
						$this->parseProperties($content);
						break;
					case Config::JSON:
						$this->config = json_decode($content, true);
						break;
					case Config::YAML:
						$content = self::fixYAMLIndexes($content);
						$this->config = yaml_parse($content);
						break;
					case Config::SERIALIZED:
						$this->config = unserialize($content, ["allowed_classes" => false]);
						break;
					case Config::ENUM:
						$this->parseList($content);
						break;
					default:
						$this->correct = false;

						return false;
				}
				//Empty/comment-only files are not corrupt (the yaml
				//extension parses them to null, Spyc to []).
				$meaningful = false;
				foreach(preg_split('/\r\n|\r|\n/', (string) $content) as $line){
					$line = trim($line);
					if($line !== "" and $line[0] !== "#" and $line !== "---" and $line !== "..."){
						$meaningful = true;
						break;
					}
				}
				//NOTE: && not "and" -- "and" binds looser than "=", so
				//$corrupt = $meaningful and ... would assign $meaningful
				//itself and flag every non-empty file as corrupt.
				$corrupt = $meaningful && !is_array($this->config);
				if(!$corrupt and is_array($this->config) and $this->config !== [] and in_array($this->type, [Config::YAML, Config::JSON, Config::SERIALIZED], true)){
					//A config is a map. A non-empty result with only integer
					//keys is a top-level scalar/list, not a config: e.g. the
					//Spyc yaml polyfill wraps "this is not a config" into
					//[0 => "this is not a config"], which used to slip past
					//the is_array check and get silently overwritten by
					//fillDefaults()+save() with no backup. (ENUM/PROPERTIES
					//are exempt: numeric entries are legitimate there, and
					//an empty result -- empty/comment-only file -- is not
					//treated as corrupt.)
					$corrupt = true;
					foreach(array_keys($this->config) as $key){
						if(is_string($key)){
							$corrupt = false;
							break;
						}
					}
				}
				if($corrupt){
					//Corrupt/unparseable config: never silently discard it.
					//Back the original up, warn loudly, fall back to defaults.
					if(trim((string) $content) !== ""){
						$backup = $this->file . ".broken-" . date("Ymd-His");
						@copy($this->file, $backup);
						error_log("[Genisys] WARNING: config file " . $this->file . " could not be parsed; original backed up to $backup and defaults are being used. Fix or delete the file to silence this.");
					}
					$this->config = $default;
				}elseif(!is_array($this->config)){
					$this->config = [];
				}
				if($this->fillDefaults($default, $this->config) > 0){
					$this->save();
				}
			}else{
				return false;
			}
		}

		return true;
	}

	/**
	 * @return boolean
	 */
	public function check(){
		return $this->correct === true;
	}

	/**
	 * @param bool $async
	 *
	 * @return boolean
	 */
	public function save($async = false){
		if($this->correct === true){
			try{
				$content = null;
				switch($this->type){
					case Config::PROPERTIES:
					case Config::CNF:
						$content = $this->writeProperties();
						break;
					case Config::JSON:
						$content = json_encode($this->config, JSON_PRETTY_PRINT | JSON_BIGINT_AS_STRING);
						break;
					case Config::YAML:
						$content = yaml_emit($this->config, YAML_UTF8_ENCODING);
						break;
					case Config::SERIALIZED:
						$content = serialize($this->config);
						break;
					case Config::ENUM:
						$content = implode("\r\n", array_keys($this->config));
						break;
				}

				//Always synchronous+atomic, ignoring $async: queued async
				//writes raced later sync writes to the same file and were
				//dropped on shutdown. Config files are small.
				if($content === false or !FileWriteTask::writeAtomically($this->file, (string) $content)){
					throw new \RuntimeException("Failed to write config file");
				}
			}catch(\Throwable $e){
				//Server may not exist yet (installer/early config) and
				//DEBUG may be undefined; the error path must not fatal.
				$server = null;
				try{
					$server = Server::getInstance();
				}catch(\Throwable $ignored){
				}
				if($server !== null){
					$logger = $server->getLogger();
					$logger->critical("Could not save Config " . $this->file . ": " . $e->getMessage());
					if(defined("\\pocketmine\\DEBUG") and \pocketmine\DEBUG > 1 and $logger instanceof MainLogger){
						$logger->logException($e);
					}
				}else{
					error_log("[Genisys] Could not save Config " . $this->file . ": " . $e->getMessage());
				}
				return false;
			}

			return true;
		}else{
			return false;
		}
	}

	/**
	 * @param $k
	 *
	 * @return boolean|mixed
	 */
	public function __get($k){
		return $this->get($k);
	}

	/**
	 * @param $k
	 * @param $v
	 */
	public function __set($k, $v){
		$this->set($k, $v);
	}

	/**
	 * @param $k
	 *
	 * @return boolean
	 */
	public function __isset($k){
		return $this->exists($k);
	}

	/**
	 * @param $k
	 */
	public function __unset($k){
		$this->remove($k);
	}

	/**
	 * @param $key
	 * @param $value
	 */
	public function setNested($key, $value){
		$vars = explode(".", $key);
		$base = array_shift($vars);

		if(!isset($this->config[$base]) or !is_array($this->config[$base])){
			$this->config[$base] = [];
		}

		$base =& $this->config[$base];

		while(count($vars) > 0){
			$baseKey = array_shift($vars);
			if(!isset($base[$baseKey]) or !is_array($base[$baseKey])){
				$base[$baseKey] = [];
			}
			$base =& $base[$baseKey];
		}

		$base = $value;
		//Invalidate ancestors/descendants: a cached parent array would
		//otherwise keep returning the pre-write snapshot.
		foreach(array_keys($this->nestedCache) as $cached){
			if($cached === $key or substr($cached, 0, strlen($key) + 1) === ($key . ".") or substr($key, 0, strlen($cached) + 1) === ($cached . ".")){
				unset($this->nestedCache[$cached]);
			}
		}
		$this->nestedCache[$key] = $value;
	}

	/**
	 * @param       $key
	 * @param mixed $default
	 *
	 * @return mixed
	 */
	public function getNested($key, $default = null){
		if(isset($this->nestedCache[$key])){
			return $this->nestedCache[$key];
		}

		$vars = explode(".", $key);
		$base = array_shift($vars);
		if(array_key_exists($base, $this->config)){
			$base = $this->config[$base];
		}else{
			return $default;
		}

		while(count($vars) > 0){
			$baseKey = array_shift($vars);
			if(is_array($base) and array_key_exists($baseKey, $base)){
				$base = $base[$baseKey];
			}else{
				return $default;
			}
		}

		return $this->nestedCache[$key] = $base;
	}

	/**
	 * @param       $k
	 * @param mixed $default
	 *
	 * @return boolean|mixed
	 */
	public function get($k, $default = false){
		return ($this->correct and array_key_exists($k, $this->config)) ? $this->config[$k] : $default;
	}

	/**
	 * @param string $path
	 *
	 * @deprecated
	 *
	 * @return mixed
	 */
	public function getPath($path){
		$currPath =& $this->config;
		foreach(explode(".", $path) as $component){
			if(isset($currPath[$component])){
				$currPath =& $currPath[$component];
			}else{
				$currPath = null;
			}
		}

		return $currPath;
	}

	/**
	 *
	 * @deprecated
	 *
	 * @param string $path
	 * @param mixed  $value
	 */
	public function setPath($path, $value){
		$currPath =& $this->config;
		$components = explode(".", $path);
		$final = array_pop($components);
		foreach($components as $component){
			if(!isset($currPath[$component]) or !is_array($currPath[$component])){
				$currPath[$component] = [];
			}
			$currPath =& $currPath[$component];
		}
		$currPath[$final] = $value;
		$this->nestedCache = [];
	}

	/**
	 * @param string $k key to be set
	 * @param mixed  $v value to set key
	 */
	public function set($k, $v = true){
		$this->config[$k] = $v;
		foreach($this->nestedCache as $nestedKey => $nvalue){
			if($nestedKey === $k or substr($nestedKey, 0, strlen($k) + 1) === ($k . ".") or substr($k, 0, strlen($nestedKey) + 1) === ($nestedKey . ".")){
				unset($this->nestedCache[$nestedKey]);
  			}
		}
	}

	/**
	 * @param array $v
	 */
	public function setAll($v){
		$this->config = $v;
		$this->nestedCache = [];
	}

	/**
	 * @param      $k
	 * @param bool $lowercase If set, searches Config in single-case / lowercase.
	 *
	 * @return boolean
	 */
	public function exists($k, $lowercase = false){
		if($lowercase === true){
			$k = strtolower($k); //Convert requested  key to lower
			$array = array_change_key_case($this->config, CASE_LOWER); //Change all keys in array to lower
			return array_key_exists($k, $array);
		}else{
			return array_key_exists($k, $this->config);
		}
	}

	/**
	 * @param $k
	 */
	public function remove($k){
		unset($this->config[$k]);
		foreach($this->nestedCache as $nestedKey => $nvalue){
			if($nestedKey === $k or substr($nestedKey, 0, strlen($k) + 1) === ($k . ".") or substr($k, 0, strlen($nestedKey) + 1) === ($nestedKey . ".")){
				unset($this->nestedCache[$nestedKey]);
			}
		}
	}

	/**
	 * @param bool $keys
	 *
	 * @return array
	 */
	public function getAll($keys = false){
		return ($keys === true ? array_keys($this->config) : $this->config);
	}

	/**
	 * @param array $defaults
	 */
	public function setDefaults(array $defaults){
		$this->fillDefaults($defaults, $this->config);
	}

	/**
	 * @param $default
	 * @param $data
	 *
	 * @return integer
	 */
	private function fillDefaults($default, &$data){
		$changed = 0;
		foreach($default as $k => $v){
			if(is_array($v)){
				if(!isset($data[$k]) or !is_array($data[$k])){
					$data[$k] = [];
				}
				$changed += $this->fillDefaults($v, $data[$k]);
			}elseif(!isset($data[$k])){
				$data[$k] = $v;
				++$changed;
			}
		}

		return $changed;
	}

	/**
	 * @param $content
	 */
	private function parseList($content){
		foreach(explode("\n", trim(str_replace("\r\n", "\n", $content))) as $v){
			$v = trim($v);
			if($v == ""){
				continue;
			}
			$this->config[$v] = true;
		}
	}

	/**
	 * @return string
	 */
	private function writeProperties(){
		$content = "#Properties Config file\r\n#" . date("D M j H:i:s T Y") . "\r\n";
		foreach($this->config as $k => $v){
			if(is_bool($v) === true){
				$v = $v === true ? "on" : "off";
			}elseif(is_array($v)){
				$v = implode(";", $v);
			}
			//A newline in a value would inject arbitrary new keys on
			//the next load; flatten it.
			$v = str_replace(["\r", "\n"], " ", (string) $v);
			$content .= $k . "=" . $v . "\r\n";
		}

		return $content;
	}

	/**
	 * @param $content
	 */
	private function parseProperties($content){
		if(preg_match_all('/^\s*([a-zA-Z0-9\-_\.]+)\s*=([^\r\n]*)/mu', $content, $matches) > 0){ //anchored: comment lines (#key=val) are not config
			foreach($matches[1] as $i => $k){
				$v = trim($matches[2][$i]);
				switch(strtolower($v)){
					case "on":
					case "true":
					case "yes":
						$v = true;
						break;
					case "off":
					case "false":
					case "no":
						$v = false;
						break;
				}
				if(isset($this->config[$k])){
					MainLogger::getLogger()->debug("[Config] Repeated property " . $k . " on file " . $this->file);
				}
				$this->config[$k] = $v;
			}
		}
	}

}
