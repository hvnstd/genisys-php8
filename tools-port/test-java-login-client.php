<?php

/*
 * 模拟 Java 1.19.2 客户端的 offline login,验证 login 全流程字节级正确
 * 运行(需服务端已启动): bin\php\php.exe tools-port\test-java-login-client.php [port]
 */

require __DIR__ . "/../src/pocketmine/network/java/JavaBinaryStream.php";
require __DIR__ . "/../src/pocketmine/network/java/JavaFraming.php";
require __DIR__ . "/../src/pocketmine/network/java/JavaFrameDecoder.php";

use pocketmine\network\java\JavaBinaryStream;
use pocketmine\network\java\JavaFraming;
use pocketmine\network\java\JavaFrameDecoder;

$port = (int)(isset($argv[1]) ? $argv[1] : 25565);
$name = isset($argv[2]) ? $argv[2] : "TestJavaPlayer";

$fp = @stream_socket_client("tcp://127.0.0.1:$port", $errno, $errstr, 5);
if($fp === false){
	fwrite(STDOUT, "FAIL connect: $errstr ($errno)\n");
	exit(1);
}
stream_set_timeout($fp, 5);
fwrite(STDOUT, "connected to 127.0.0.1:$port\n");

$dec = new JavaFrameDecoder();

function pump($fp, JavaFrameDecoder $dec) : array{
	//读 socket 直到凑出至少一个完整包
	while(true){
		$chunk = fread($fp, 65536);
		if($chunk === false or ($chunk === "" and feof($fp))){
			return [];
		}
		if($chunk !== ""){
			$pkts = $dec->push($chunk);
			if(count($pkts) > 0){
				return $pkts;
			}
		}
	}
}

//Handshake: next state=2 (login)
$hs = new JavaBinaryStream();
$hs->writeVarInt(760);
$hs->writeString("127.0.0.1");
$hs->writeUShort($port);
$hs->writeVarInt(2);
fwrite($fp, JavaFraming::encodePacket(0x00, $hs->getBuffer()));

//Login Start: username(+1.19.1+ 离线客户端 sig data=false)
$ls = new JavaBinaryStream();
$ls->writeString($name);
$ls->writeBool(false);
fwrite($fp, JavaFraming::encodePacket(0x00, $ls->getBuffer()));

$ok = true;

//期待 Set Compression 0x03
$pkts = pump($fp, $dec);
if(count($pkts) === 0){
	fwrite(STDOUT, "FAIL no login reply\n");
	exit(1);
}
list($id, $payload) = $pkts[0];
if($id !== 0x03){
	fwrite(STDOUT, "FAIL expected Set Compression 0x03, got 0x" . dechex($id) . "\n");
	$ok = false;
}else{
	$s = new JavaBinaryStream($payload);
	$threshold = $s->readVarInt();
	$dec->setThreshold($threshold);
	fwrite(STDOUT, "SET COMPRESSION OK (threshold $threshold)\n");
	//后续包(同批到达的)
	for($i = 1; $i < count($pkts); ++$i){
		$pkts2 = [$pkts[$i]];
		$id2 = (int)$pkts2[0][0];
		$pl2 = (string)$pkts2[0][1];
		if($id2 === 0x02){
			$s = new JavaBinaryStream($pl2);
			$uuid = $s->readUUID();
			$user = $s->readString();
			fwrite(STDOUT, "LOGIN SUCCESS OK (uuid " . bin2hex($uuid) . ", name $user)\n");
			if($user !== $name){
				fwrite(STDOUT, "WARN name mismatch: $user != $name\n");
				$ok = false;
			}
			fwrite(STDOUT, "LOGIN TEST " . ($ok ? "PASSED" : "FAILED") . "\n");
			fclose($fp);
			exit($ok ? 0 : 1);
		}
	}
}

//Login Success 可能在下一批(压缩后单独帧)
$pkts = pump($fp, $dec);
if(count($pkts) === 0){
	fwrite(STDOUT, "FAIL no Login Success\n");
	exit(1);
}
list($id, $payload) = $pkts[0];
if($id !== 0x02){
	fwrite(STDOUT, "FAIL expected Login Success 0x02, got 0x" . dechex($id) . "\n");
	exit(1);
}
$s = new JavaBinaryStream($payload);
$uuid = $s->readUUID();
$user = $s->readString();
fwrite(STDOUT, "LOGIN SUCCESS OK (uuid " . bin2hex($uuid) . ", name $user)\n");
if($user !== $name){
	fwrite(STDOUT, "WARN name mismatch: $user != $name\n");
	$ok = false;
}

fwrite(STDOUT, "LOGIN TEST " . ($ok ? "PASSED" : "FAILED") . "\n");
fclose($fp);
exit($ok ? 0 : 1);
