<?php

/*
 * 严格 protodef 解析器:按 protocol.json 定义逐字段解析服务端实际发出的包
 * 用于定位与 vanilla 客户端读取的分叉点
 * 运行: bin\php\php.exe tools-port\test-java-strict-join.php [port]
 */

require __DIR__ . "/../src/pocketmine/network/java/JavaBinaryStream.php";
require __DIR__ . "/../src/pocketmine/network/java/JavaFraming.php";
require __DIR__ . "/../src/pocketmine/network/java/JavaFrameDecoder.php";

use pocketmine\network\java\JavaBinaryStream;
use pocketmine\network\java\JavaFraming;
use pocketmine\network\java\JavaFrameDecoder;

$proto = json_decode(file_get_contents(__DIR__ . "/../src/pocketmine/resources/java1.19.2/protocol.json"), true);

//---- NBT 完整解析 ----
function readNbtPayload(JavaBinaryStream $s, int $t){
	switch($t){
		case 1: return ["byte" => $s->readByte()];
		case 2: return ["short" => $s->readShort()];
		case 3: return ["int" => $s->readInt()];
		case 4: return ["long" => $s->readLong()];
		case 5: return ["float" => $s->readFloat()];
		case 6: return ["double" => $s->readDouble()];
		case 7: return ["bytes" => $s->get($s->readInt())];
		case 8: return ["string" => $s->readString()];
		case 9:
			$et = $s->readUByte();
			$n = $s->readInt();
			$list = [];
			for($i = 0; $i < $n; ++$i){
				if($et === 10){
					$list[] = readNbtCompoundPayload($s);
				}else{
					$list[] = readNbtPayload($s, $et);
				}
			}
			return ["list:$et" => $list];
		case 10: return readNbtCompoundPayload($s);
		case 11: $n = $s->readInt(); $a = []; for($i = 0; $i < $n; ++$i){ $a[] = $s->readInt(); } return ["intArray" => $a];
		case 12: $n = $s->readInt(); $a = []; for($i = 0; $i < $n; ++$i){ $a[] = $s->readLong(); } return ["longArray" => $a];
		default: throw new RuntimeException("NBT bad tag $t");
	}
}

function readNbtCompoundPayload(JavaBinaryStream $s){
	$out = [];
	while(true){
		$t = $s->readUByte();
		if($t === 0){
			return $out;
		}
		$name = $s->get($s->readUShort());
		$out[$name] = readNbtPayload($s, $t);
	}
}

function readNbtRoot(JavaBinaryStream $s){
	$t = $s->readUByte();
	if($t !== 10){
		throw new RuntimeException("NBT root not compound (got $t)");
	}
	$s->get($s->readUShort()); //root name
	return readNbtCompoundPayload($s);
}

//---- protodef 类型读取 ----
class StrictReader{
	/** @var array */
	public $values = [];

	public function read(JavaBinaryStream $s, $type){
		if(is_string($type)){
			switch($type){
				case "varint": return $s->readVarInt();
				case "string":
					$len = $s->readVarInt();
					return $s->get($len);
				case "u8": return $s->readUByte();
				case "i8": return $s->readByte();
				case "i16": return $s->readShort();
				case "i32": return $s->readInt();
				case "i64": return $s->readLong();
				case "bool": return $s->readBool();
				case "f32": return $s->readFloat();
				case "f64": return $s->readDouble();
				case "UUID": return bin2hex($s->get(16));
				case "void": return null;
				case "nbt": return readNbtRoot($s);
				case "restBuffer": return $s->getRemaining();
				case "buffer": throw new RuntimeException("buffer needs count args");
				default: throw new RuntimeException("unknown native $type");
			}
		}
		$kind = $type[0];
		$args = isset($type[1]) ? $type[1] : [];
		switch($kind){
			case "container":
				$out = [];
				foreach($args as $f){
					$fname = isset($f["name"]) ? $f["name"] : "?";
					$this->values[$fname] = $out[$fname] = $this->read($s, $f["type"]);
				}
				return $out;
			case "option":
				$present = $s->readBool();
				if(!$present){
					return null;
				}
				return is_string($args) ? $this->read($s, $args) : $this->read($s, $args);
			case "array":
				$n = $this->read($s, $args["countType"]);
				$out = [];
				for($i = 0; $i < $n; ++$i){
					$out[] = $this->read($s, $args["type"]);
				}
				return $out;
			case "buffer":
				$n = $this->read($s, $args["countType"]);
				return $s->get($n);
			case "switch":
				$cmp = $this->resolvePath($args["compareTo"]);
				$key = (string)$cmp;
				if(!isset($args["fields"][$key])){
					throw new RuntimeException("switch no field for '$key' (on " . $args["compareTo"] . ")");
				}
				$t = $args["fields"][$key];
				return is_string($t) ? null /*void 等*/ : $this->read($s, $t);
			case "mapper":
				$v = $this->read($s, $args["type"]);
				$idx = array_search($v, $args["mappings"], true);
				return $idx === false ? "unmapped($v)" : $args["mappings"][$idx];
			default:
				throw new RuntimeException("unknown kind $kind");
		}
	}

	private function resolvePath(string $path){
		//支持 "../name" 相对路径
		if(strpos($path, "../") === 0){
			return $this->values[substr($path, 3)] ?? null;
		}
		return $this->values[$path] ?? null;
	}
}

//---- 连接抓包 ----
$port = (int)(isset($argv[1]) ? $argv[1] : 25565);
$fp = @stream_socket_client("tcp://127.0.0.1:$port", $errno, $errstr, 5);
if($fp === false){
	fwrite(STDOUT, "FAIL connect: $errstr\n");
	exit(1);
}
stream_set_timeout($fp, 5);
$dec = new JavaFrameDecoder();

$hs = new JavaBinaryStream();
$hs->writeVarInt(760);
$hs->writeString("127.0.0.1");
$hs->writeUShort($port);
$hs->writeVarInt(2);
fwrite($fp, JavaFraming::encodePacket(0x00, $hs->getBuffer()));
$ls = new JavaBinaryStream();
$ls->writeString("StrictTest");
$ls->writeBool(false);
$ls->writeBool(false);
fwrite($fp, JavaFraming::encodePacket(0x00, $ls->getBuffer()));

$joinPayload = null;
$deadline = microtime(true) + 6;
while(microtime(true) < $deadline and $joinPayload === null){
	$chunk = fread($fp, 65536);
	if($chunk === false or $chunk === ""){
		break;
	}
	foreach($dec->push($chunk) as $p){
		$id = (int)$p[0];
		$payload = (string)$p[1];
		if($id === 0x03){
			$s = new JavaBinaryStream($payload);
			$dec->setThreshold($s->readVarInt());
		}
		if($id === 0x25){ // play.toClient login (join_game), 1.19.2 protocol 760; 0x26 is map
			$joinPayload = $payload;
		}
	}
}
fclose($fp);

if($joinPayload === null){
	fwrite(STDOUT, "FAIL: no join_game captured\n");
	exit(1);
}
fwrite(STDOUT, "captured join_game: " . strlen($joinPayload) . " bytes\n");

//按 protocol.json 严格解析
$def = $proto["play"]["toClient"]["types"]["packet_login"]; // join_game(0x25)
$reader = new StrictReader();
$s = new JavaBinaryStream($joinPayload);
try{
	$reader->read($s, $def);
	$remaining = strlen($joinPayload) - $s->getOffset();
	fwrite(STDOUT, "STRICT PARSE OK, remaining bytes: $remaining\n");
	if($remaining > 0){
		fwrite(STDOUT, "LEFTOVER HEX: " . bin2hex(substr($joinPayload, $s->getOffset(), 128)) . "\n");
	}
	exit($remaining === 0 ? 0 : 1);
}catch(Throwable $e){
	fwrite(STDOUT, "STRICT PARSE FAILED at offset " . $s->getOffset() . ": " . $e->getMessage() . "\n");
	fwrite(STDOUT, "HEX around: " . bin2hex(substr($joinPayload, max(0, $s->getOffset() - 16), 64)) . "\n");
	exit(1);
}
