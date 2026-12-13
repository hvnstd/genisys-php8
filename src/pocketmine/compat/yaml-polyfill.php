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

if(!defined("YAML_ANY_ENCODING")) define("YAML_ANY_ENCODING", 0);
define("YAML_UTF8_ENCODING", 1);
define("YAML_UTF16LE_ENCODING", 2);
define("YAML_UTF16BE_ENCODING", 3);
if(!defined("YAML_ANY_BREAK")) define("YAML_ANY_BREAK", 0);
if(!defined("YAML_CR_BREAK")) define("YAML_CR_BREAK", 1);
if(!defined("YAML_LN_BREAK")) define("YAML_LN_BREAK", 2);
if(!defined("YAML_CRLN_BREAK")) define("YAML_CRLN_BREAK", 3);

require_once __DIR__ . "/Spyc.php";

/*
 * Spyc always returns an array: a top-level scalar document such as
 * "this is not a config" comes back as [0 => "this is not a config"],
 * while the real yaml extension returns the scalar itself. Callers
 * (Config) rely on the scalar to detect a corrupt/non-map document,
 * so unwrap the single-line plain/quoted scalar case here to match
 * the extension. Multi-line plain scalars still go through Spyc and
 * come back as a numeric-keyed list, which Config also rejects.
 * Returns [true, value] if $input is a top-level scalar, else [false, null].
 */
function __shim_yaml_top_scalar($input){
	$lines = [];
	foreach(preg_split('/\r\n|\r|\n/', (string) $input) as $line){
		$line = trim($line);
		if($line === "" or $line[0] === "#" or $line === "---" or $line === "..."){
			continue;
		}
		$lines[] = $line;
	}
	if(count($lines) !== 1){
		return [false, null];
	}
	$value = $lines[0];
	$first = $value[0];
	$last = substr($value, -1);
	if(($first === '"' and $last === '"' and strlen($value) >= 2) or ($first === "'" and $last === "'" and strlen($value) >= 2)){
		$inner = substr($value, 1, -1);
		return [true, $first === "'" ? str_replace("''", "'", $inner) : stripcslashes($inner)];
	}
	//Sequence, flow collection or mapping entry: not a plain scalar.
	if($value === "-" or substr($value, 0, 2) === "- " or $first === "[" or $first === "{"
		or strpos("&*!|>%@`", $first) !== false or substr($value, 0, 2) === "? "
		or strpos($value, ": ") !== false or $last === ":"){
		return [false, null];
	}
	//Strip a trailing comment from a plain scalar ("value # note").
	if(preg_match('/^(.*?)\s+#.*$/', $value, $m)){
		$value = trim($m[1]);
		if($value === ""){
			return [false, null];
		}
	}
	$lower = strtolower($value);
	if($value === "~" or $lower === "null"){
		return [true, null];
	}
	if(in_array($lower, ["true", "yes", "on"], true)){
		return [true, true];
	}
	if(in_array($lower, ["false", "no", "off"], true)){
		return [true, false];
	}
	if(preg_match('/^[+-]?(0|[1-9][0-9]*)$/', $value)){
		return [true, (int) $value];
	}
	if(is_numeric($value)){
		return [true, (float) $value];
	}
	return [true, $value];
}

if(!function_exists("yaml_parse")){
function yaml_parse($input, $pos = 0, $ndocs = null, $callbacks = null){
	try{
		list($isScalar, $scalar) = __shim_yaml_top_scalar($input);
		if($isScalar){
			return $scalar;
		}
		return Spyc::YAMLLoadString($input);
	}catch(\Throwable $e){
		return false;
	}
}
}


if(!function_exists("yaml_parse_file")){
function yaml_parse_file($filename, $pos = 0, $ndocs = null, $callbacks = null){
	try{
		$input = @file_get_contents($filename);
		if($input === false){
			return false;
		}
		list($isScalar, $scalar) = __shim_yaml_top_scalar($input);
		if($isScalar){
			return $scalar;
		}
		return Spyc::YAMLLoadFile($filename);
	}catch(\Throwable $e){
		return false;
	}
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

if(!function_exists("yaml_emit")){
function yaml_emit($data, $encoding = YAML_UTF8_ENCODING, $linebreak = YAML_ANY_BREAK, $callbacks = null){
	return __shim_yaml_dump($data) . "\n";
}
}


if(!function_exists("yaml_emit_file")){
function yaml_emit_file($filename, $data, $encoding = YAML_UTF8_ENCODING, $linebreak = YAML_ANY_BREAK, $callbacks = null){
	return file_put_contents($filename, yaml_emit($data, $encoding, $linebreak, $callbacks));
}
}

