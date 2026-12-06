<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 *
 *
*/

/*
 * PHP 8.6 下没有 yaml 扩展,用 Spyc + 自写 emitter 提供 yaml_* 函数。
 * 支持 0.14 实际用到的子集:yaml_parse / yaml_parse_file / yaml_emit / yaml_emit_file
 */

define("YAML_ANY_ENCODING", 0);
define("YAML_UTF8_ENCODING", 1);
define("YAML_UTF16LE_ENCODING", 2);
define("YAML_UTF16BE_ENCODING", 3);
define("YAML_ANY_BREAK", 0);
define("YAML_CR_BREAK", 1);
define("YAML_LN_BREAK", 2);
define("YAML_CRLN_BREAK", 3);

require_once __DIR__ . "/Spyc.php";

function yaml_parse($input, $pos = 0, $ndocs = null, $callbacks = null){
	try{
		return Spyc::YAMLLoadString($input);
	}catch(\Throwable $e){
		return false;
	}
}

function yaml_parse_file($filename, $pos = 0, $ndocs = null, $callbacks = null){
	try{
		return Spyc::YAMLLoadFile($filename);
	}catch(\Throwable $e){
		return false;
	}
}

function __shim_yaml_scalar($v){
	if($v === null) return "~";
	if($v === true) return "true";
	if($v === false) return "false";
	if(is_int($v) or is_float($v)) return (string) $v;
	$s = (string) $v;
	if($s === "" or preg_match('/[:#\[\]{}&*!|>%@`\'",\n]/', $s) or trim($s) !== $s or is_numeric($s)){
		return '"' . addcslashes($s, "\0..\37\"\\") . '"';
	}
	return $s;
}

function __shim_yaml_dump($data, $indent = 0){
	if(!is_array($data)){
		return __shim_yaml_scalar($data);
	}
	$pad = str_repeat("    ", $indent);
	$lines = [];
	$isList = $data === [] or array_keys($data) === range(0, count($data) - 1);
	foreach($data as $k => $v){
		if($isList){
			if(is_array($v)){
				$child = __shim_yaml_dump($v, $indent + 1);
				if($child === ""){
					$lines[] = $pad . "- {}";
				}else{
					$childLines = explode("\n", $child);
					$lines[] = $pad . "- " . ltrim(array_shift($childLines));
					foreach($childLines as $cl){
						$lines[] = $pad . "  " . $cl;
					}
				}
			}else{
				$lines[] = $pad . "- " . __shim_yaml_scalar($v);
			}
		}else{
			$key = is_int($k) ? (string) $k : __shim_yaml_scalar($k);
			if(is_array($v)){
				$child = __shim_yaml_dump($v, $indent + 1);
				if($child === ""){
					$lines[] = $pad . $key . ": {}";
				}else{
					$lines[] = $pad . $key . ":";
					foreach(explode("\n", $child) as $cl){
						$lines[] = $cl;
					}
				}
			}else{
				$lines[] = $pad . $key . ": " . __shim_yaml_scalar($v);
			}
		}
	}
	return implode("\n", $lines);
}

function yaml_emit($data, $encoding = YAML_UTF8_ENCODING, $linebreak = YAML_ANY_BREAK, $callbacks = null){
	return __shim_yaml_dump($data) . "\n";
}

function yaml_emit_file($filename, $data, $encoding = YAML_UTF8_ENCODING, $linebreak = YAML_ANY_BREAK, $callbacks = null){
	return file_put_contents($filename, yaml_emit($data, $encoding, $linebreak, $callbacks));
}
