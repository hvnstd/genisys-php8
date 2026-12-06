<?php

/*
 * 模拟 Java 1.19.2 客户端:login 后接收并解析 spawn 序列
 * 运行: bin\php\php.exe tools-port\test-java-play-client.php [port]
 */

require __DIR__ . "/../src/pocketmine/network/java/JavaBinaryStream.php";
require __DIR__ . "/../src/pocketmine/network/java/JavaFraming.php";
require __DIR__ . "/../src/pocketmine/network/java/JavaFrameDecoder.php";

use pocketmine\network\java\JavaBinaryStream;
use pocketmine\network\java\JavaFraming;
use pocketmine\network\java\JavaFrameDecoder;

$port = (int)(isset($argv[1]) ? $argv[1] : 25565);

//---- 简版 NBT 跳读(只跳不解析值) ----
function skipPayload(JavaBinaryStream $s, int $t){
	switch($t){
		case 1: $s->get(1); break;
		case 2: $s->get(2); break;
		case 3: case 5: $s->get(4); break;
		case 4: case 6: $s->get(8); break;
		case 7: $s->get($s->readInt()); break;
		case 8: $s->get($s->readUShort()); break;
		case 9:
			$et = $s->readUByte();
			$n = $s->readInt();
			if($et === 0){
				if($n !== 0) throw new RuntimeException("bad empty list");
				break;
			}
			for($i = 0; $i < $n; ++$i){
				if($et === 10){
					skipCompound($s);
				}else{
					skipPayload($s, $et);
				}
			}
			break;
		case 10: skipCompound($s); break;
		case 11: $n = $s->readInt(); $s->get(4 * $n); break;
		case 12: $n = $s->readInt(); $s->get(8 * $n); break;
		default: throw new RuntimeException("bad tag $t");
	}
}

function skipCompound(JavaBinaryStream $s){
	while(true){
		$t = $s->readUByte();
		if($t === 0){
			return;
		}
		$s->get($s->readUShort()); //name
		skipPayload($s, $t);
	}
}

function skipRootNbt(JavaBinaryStream $s){
	$t = $s->readUByte();
	if($t !== 10) throw new RuntimeException("root not compound");
	$s->get($s->readUShort()); //root name(空)
	skipCompound($s);
}

//---- 连接与 login ----
$fp = @stream_socket_client("tcp://127.0.0.1:$port", $errno, $errstr, 5);
if($fp === false){
	fwrite(STDOUT, "FAIL connect: $errstr\n");
	exit(1);
}
stream_set_timeout($fp, 5);
$dec = new JavaFrameDecoder();

function pumpAll($fp, JavaFrameDecoder $dec, callable $onPacket){
	$chunk = fread($fp, 65536);
	if($chunk !== false and $chunk !== ""){
		foreach($dec->push($chunk) as $p){
			$onPacket((int)$p[0], (string)$p[1]);
		}
	}
}

$state = "login";
$stats = ["chunks" => 0, "join" => false, "position" => null, "difficulty" => false, "playerInfo" => false, "abilities" => false, "viewPos" => false, "spawnPos" => false];
$loginDone = false;

$onPacket = function(int $id, string $payload) use(&$stats, &$state, &$loginDone, &$dec){
	if($state === "login"){
		if($id === 0x03){
			$s = new JavaBinaryStream($payload);
			$dec->setThreshold($s->readVarInt());
			fwrite(STDOUT, "set compression ok\n");
		}elseif($id === 0x02){
			$loginDone = true;
			$state = "play";
			fwrite(STDOUT, "login success ok\n");
		}
		return;
	}
	switch($id){
		case 0x25: //join_game (1.19.2 protocol 760: login=37=0x25, map=38=0x26)
			try{
				$s = new JavaBinaryStream($payload);
				$eid = $s->readInt();
				$hardcore = $s->readBool();
				$gamemode = $s->readUByte();
				$prev = $s->readByte();
				$n = $s->readVarInt();
				$worlds = [];
				for($i = 0; $i < $n; ++$i){
					$worlds[] = $s->readString();
				}
				$codecStart = $s->getOffset();
				skipRootNbt($s);
				$codecLen = $s->getOffset() - $codecStart;
				$dimType = $s->readString();
				$dimName = $s->readString();
				$seed = $s->readLong();
				$maxP = $s->readVarInt();
				$view = $s->readVarInt();
				$sim = $s->readVarInt();
				$s->readBool(); //reduced debug
				$s->readBool(); //respawn screen
				$s->readBool(); //debug
				$s->readBool(); //flat
				$s->readBool(); //death loc
				fwrite(STDOUT, "JOIN GAME ok: eid=$eid gm=$gamemode worlds=[" . implode(",", $worlds) . "] codec=${codecLen}B dim=$dimType seed=$seed view=$view\n");
				$stats["join"] = true;
			}catch(Throwable $e){
				fwrite(STDOUT, "JOIN GAME parse error: " . $e->getMessage() . "\n");
			}
			break;
		case 0x0b: $stats["difficulty"] = true; break;
		case 0x31: $stats["abilities"] = true; break;
		case 0x37: $stats["playerInfo"] = true; break;
		case 0x4d: $stats["spawnPos"] = true; break;
		case 0x4b: $stats["viewPos"] = true; break;
		case 0x21: //map_chunk
			$s = new JavaBinaryStream($payload);
			$stats["chunks"]++;
			$stats["chunkX"] = $s->readInt();
			$stats["chunkZ"] = $s->readInt();
			break;
		case 0x39: //position
			$s = new JavaBinaryStream($payload);
			$x = $s->readDouble();
			$y = $s->readDouble();
			$z = $s->readDouble();
			$s->readFloat();
			$s->readFloat();
			$s->readByte();
			$tp = $s->readVarInt();
			fwrite(STDOUT, "POSITION ok: x=$x y=$y z=$z teleportId=$tp\n");
			$stats["position"] = [$x, $y, $z];
			break;
	}
};

//handshake + login start
$hs = new JavaBinaryStream();
$hs->writeVarInt(760);
$hs->writeString("127.0.0.1");
$hs->writeUShort($port);
$hs->writeVarInt(2);
fwrite($fp, JavaFraming::encodePacket(0x00, $hs->getBuffer()));
$ls = new JavaBinaryStream();
$ls->writeString("PlayTester");
$ls->writeBool(false);
$ls->writeBool(false);
fwrite($fp, JavaFraming::encodePacket(0x00, $ls->getBuffer()));

$deadline = microtime(true) + 6;
while(microtime(true) < $deadline){
	pumpAll($fp, $dec, $onPacket);
	if($stats["position"] !== null and $stats["chunks"] >= 9){
		break;
	}
	usleep(50000);
}

fwrite(STDOUT, "summary: join=" . var_export($stats["join"], true) . " chunks={$stats['chunks']} position=" . ($stats["position"] === null ? "MISSING" : "ok") . " difficulty=" . var_export($stats["difficulty"], true) . " playerInfo=" . var_export($stats["playerInfo"], true) . " abilities=" . var_export($stats["abilities"], true) . "\n");

$ok = $stats["join"] && $stats["chunks"] >= 1 && $stats["position"] !== null;
fwrite(STDOUT, $ok ? "PLAY TEST PASSED\n" : "PLAY TEST FAILED\n");
fclose($fp);
exit($ok ? 0 : 1);
