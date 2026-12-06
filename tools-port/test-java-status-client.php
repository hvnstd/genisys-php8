<?php

/*
 * 模拟 Java 1.19.2 客户端的 status ping,字节级验证服务端 status 全流程
 * 运行(需服务端已启动且 25565 开放): bin\php\php.exe tools-port\test-java-status-client.php [port]
 */

require __DIR__ . "/../src/pocketmine/network/java/JavaBinaryStream.php";
require __DIR__ . "/../src/pocketmine/network/java/JavaFraming.php";

use pocketmine\network\java\JavaBinaryStream;
use pocketmine\network\java\JavaFraming;

$port = (int)(isset($argv[1]) ? $argv[1] : 25565);

$fp = @stream_socket_client("tcp://127.0.0.1:$port", $errno, $errstr, 5);
if($fp === false){
	fwrite(STDOUT, "FAIL connect: $errstr ($errno)\n");
	exit(1);
}
stream_set_timeout($fp, 5);
fwrite(STDOUT, "connected to 127.0.0.1:$port\n");

function readFrame($fp) : ?array{
	static $buf = "";
	while(true){
		$consumed = 0;
		$complete = false;
		$len = JavaFraming::peekVarInt($buf, $consumed, $complete);
		if($complete and strlen($buf) >= $consumed + $len){
			$frame = substr($buf, $consumed, $len);
			$buf = (string)substr($buf, $consumed + $len);
			return [$frame, ""];
		}
		$chunk = fread($fp, 65536);
		if($chunk === false or ($chunk === "" and feof($fp))){
			return null;
		}
		$buf .= $chunk;
	}
}

//Handshake: protocol=760, addr, port, next state=1 (status)
$hs = new JavaBinaryStream();
$hs->writeVarInt(760);
$hs->writeString("127.0.0.1");
$hs->writeUShort($port);
$hs->writeVarInt(1);
fwrite($fp, JavaFraming::encodePacket(0x00, $hs->getBuffer()));

//Status Request(空包体)
fwrite($fp, JavaFraming::encodePacket(0x00, ""));

$frame = readFrame($fp);
if($frame === null){
	fwrite(STDOUT, "FAIL no status response\n");
	exit(1);
}
$s = new JavaBinaryStream($frame[0]);
$id = $s->readVarInt();
if($id !== 0x00){
	fwrite(STDOUT, "FAIL expected status response 0x00, got 0x" . dechex($id) . "\n");
	exit(1);
}
$json = $s->readString();
fwrite(STDOUT, "STATUS RESPONSE: $json\n");
$data = json_decode($json, true);
if(!is_array($data) or !isset($data["version"]["protocol"]) or (int)$data["version"]["protocol"] !== 760){
	fwrite(STDOUT, "FAIL status json invalid or wrong protocol\n");
	exit(1);
}

//Ping -> Pong
$ping = new JavaBinaryStream();
$ping->writeLong(1234567890123);
fwrite($fp, JavaFraming::encodePacket(0x01, $ping->getBuffer()));

$frame = readFrame($fp);
if($frame === null){
	fwrite(STDOUT, "FAIL no pong\n");
	exit(1);
}
$s = new JavaBinaryStream($frame[0]);
$id = $s->readVarInt();
if($id !== 0x01){
	fwrite(STDOUT, "FAIL expected pong 0x01, got 0x" . dechex($id) . "\n");
	exit(1);
}
$time = $s->readLong();
if($time !== 1234567890123){
	fwrite(STDOUT, "FAIL pong payload mismatch: $time\n");
	exit(1);
}
fwrite(STDOUT, "PONG OK (echo $time)\nSTATUS TEST PASSED\n");
fclose($fp);
exit(0);
