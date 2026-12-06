<?php

/*
 * 从 minecraft-data 的 1.19.2 protocol.json 提取关键包定义,生成人类可读参考
 * protocol.json 中 types 下 packet_* 键的枚举顺序即包 ID(0 起递增)
 * 运行: bin\php\php.exe tools-port\gen-java-protocol-ref.php > resources\java1.19.2\protocol-ref.txt
 */

$data = json_decode(file_get_contents(__DIR__ . "/../src/pocketmine/resources/java1.19.2/protocol.json"), true);
if(!is_array($data)){
	fwrite(STDERR, "protocol.json invalid\n");
	exit(1);
}

$wanted = [
	"handshaking" => ["handshake"],
	"login" => ["login_start", "login_success", "set_compression", "disconnect", "encryption_begin", "login_plugin_request", "login_plugin_response"],
	"play_server" => [
		"teleport_confirm", "keep_alive", "position", "position_look", "look", "ground", "flying",
		"player_action", "chat_message", "settings", "held_item_slot", "arm_animation",
		"use_item", "block_place", "block_dig", "window_click", "close_window", "entity_action", "abilities", "chat_command"
	],
	"play_client" => [
		"keep_alive", "join_game", "chat", "game_state_change",
		"spawn_position", "player_abilities", "position_look", "unload_chunk",
		"update_view_position", "update_view_distance", "map_chunk", "block_change",
		"player_info", "position", "time_update", "set_slot", "system_chat",
		"window_items", "disconnect", "sound_effect", "level_event", "explosion"
	],
];

function dumpFields(array $fields, int $depth){
	$pad = str_repeat("  ", $depth);
	foreach($fields as $f){
		$name = isset($f["name"]) ? $f["name"] . ": " : "";
		$type = $f["type"];
		if(is_string($type)){
			echo $pad . $name . $type . "\n";
		}elseif(isset($type[0])){
			$kind = $type[0];
			if($kind === "container"){
				echo $pad . $name . "container\n";
				dumpFields($type[1], $depth + 1);
			}elseif($kind === "array"){
				echo $pad . $name . "array " . json_encode($type[1]) . "\n";
			}elseif($kind === "option"){
				echo $pad . $name . "option " . (is_string($type[1]) ? $type[1] : json_encode($type[1])) . "\n";
				if(is_array($type[1]) and isset($type[1][0]) and $type[1][0] === "container"){
					dumpFields($type[1][1], $depth + 1);
				}
			}elseif($kind === "switch"){
				echo $pad . $name . "switch on " . (isset($type[1]["compareTo"]) ? $type[1]["compareTo"] : "?") . "\n";
				foreach($type[1]["fields"] as $val => $t){
					echo $pad . "  [$val] -> " . (is_array($t) ? json_encode($t) : $t) . "\n";
				}
			}elseif($kind === "buffer"){
				echo $pad . $name . "buffer " . json_encode($type[1]) . "\n";
			}elseif($kind === "bitfield"){
				echo $pad . $name . "bitfield " . json_encode($type[1]) . "\n";
			}else{
				echo $pad . $name . $kind . " " . json_encode($type[1]) . "\n";
			}
		}else{
			echo $pad . $name . json_encode($type) . "\n";
		}
	}
}

function packetMappings(array $types) : array{
	//packet 类型: container[name -> mapper(varint, mappings{id=>name})]
	if(!isset($types["packet"]) or !isset($types["packet"][1][0]["type"][1]["mappings"])){
		return [];
	}
	return $types["packet"][1][0]["type"][1]["mappings"];
}

function dumpState(array $types, array $wantedNames, string $label){
	foreach(packetMappings($types) as $idHex => $name){
		$id = intval($idHex, 0);
		$def = $types["packet_" . $name] ?? null;
		if(in_array($name, $wantedNames) and $def !== null){
			echo "=== " . sprintf("0x%02x", $id) . " $name ($label) ===\n";
			if(isset($def[1]) and is_array($def[1])){
				dumpFields($def[1], 1);
			}
			echo "\n";
		}
	}
}

dumpState($data["handshaking"]["toServer"]["types"], $wanted["handshaking"], "handshaking/server");
dumpState($data["login"]["toServer"]["types"], $wanted["login"], "login/server");
dumpState($data["login"]["toClient"]["types"], $wanted["login"], "login/client");
dumpState($data["play"]["toServer"]["types"], $wanted["play_server"], "play/server");
dumpState($data["play"]["toClient"]["types"], $wanted["play_client"], "play/client");

//全量 ID 简表
foreach([
	"play/client" => $data["play"]["toClient"]["types"],
	"play/server" => $data["play"]["toServer"]["types"],
] as $label => $types){
	echo "===== $label all packet IDs =====\n";
	$mappings = packetMappings($types);
	ksort($mappings, SORT_NUMERIC);
	foreach($mappings as $idHex => $name){
		printf("0x%02x %s\n", intval($idHex, 0), $name);
	}
	echo "\n";
}
