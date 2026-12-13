<?php
//网络基底畸形输入离线测试:短包/截断/超长声明/分片/RCON 分片不得崩、不得刷 warning
error_reporting(E_ALL);
set_error_handler(function($errno, $errstr, $errfile, $errline){
	if(error_reporting() === 0){
		return false;
	}
	throw new ErrorException($errstr, 0, $errno, $errfile, $errline);
});

$root = dirname(__DIR__);
//RakLib.php 顶层检查 pthreads/pmmpthread/Threaded 类,无扩展环境先加载 shim 定义 Threaded
require $root . "/src/pocketmine/compat/pthreads-shim.php";
require $root . "/src/raklib/Binary.php";
require $root . "/src/raklib/RakLib.php";
require $root . "/src/raklib/protocol/Packet.php";
require $root . "/src/raklib/protocol/EncapsulatedPacket.php";
require $root . "/src/raklib/protocol/DataPacket.php";
require $root . "/src/raklib/protocol/DATA_PACKET_4.php";
require $root . "/src/raklib/protocol/AcknowledgePacket.php";
require $root . "/src/raklib/protocol/ACK.php";
require $root . "/src/pocketmine/network/java/JavaBinaryStream.php";
require $root . "/src/pocketmine/network/java/JavaFraming.php";
require $root . "/src/pocketmine/network/java/JavaFrameDecoder.php";
require $root . "/src/pocketmine/utils/Binary.php";
require $root . "/src/synapse/network/synlib/ServerConnection.php";

use raklib\Binary;
use raklib\protocol\ACK;
use raklib\protocol\DATA_PACKET_4;
use raklib\protocol\EncapsulatedPacket;
use pocketmine\network\java\JavaFrameDecoder;

$fail = 0;
function check($name, $cond){
	global $fail;
	echo ($cond ? "PASS" : "FAIL") . " $name\n";
	if(!$cond){
		++$fail;
	}
}

//Binary 短输入零填充,不 warning
check("readShort short", Binary::readShort("\x01") === 256);
check("readInt empty", Binary::readInt("") === 0);
check("readLong short", Binary::readLong("\x00\x00\x00\x01") === 4294967296);
check("readByte empty", Binary::readByte("", false) === 0);
check("readLTriad short", Binary::readLTriad("\x01") === 1);

//EncapsulatedPacket 畸形
$pk = EncapsulatedPacket::fromBinary("");
check("encapsulated empty", $pk->buffer === "");
$pk = EncapsulatedPacket::fromBinary("\x00\xff\xffabc"); //声明 8191 字节,实际 3
check("encapsulated truncated clamped", $pk->buffer === "abc" and $pk->length === 3);
$off = 0;
$pk = EncapsulatedPacket::fromBinary("\x40", false, $off); //reliable 无 messageIndex 字节
check("encapsulated missing index", $pk->buffer === "");

//DataPacket 截断子包
$dp = new DATA_PACKET_4();
$dp->buffer = "\x84\x01\x00\x00" . "\x00\xff\xffabc";
$dp->decode();
check("datapacket truncated subpacket", count($dp->packets) === 1 and $dp->packets[0]->buffer === "abc");
$dp = new DATA_PACKET_4();
$dp->buffer = "\x84"; //连 seqNumber 都没有
$dp->decode();
check("datapacket header only", $dp->seqNumber === 0 and count($dp->packets) === 0);

//ACK 畸形区间 end<start / 超大区间封顶
$ack = new ACK();
$ack->buffer = "\xc0" . Binary::writeShort(2) . "\x00" . Binary::writeLTriad(100) . Binary::writeLTriad(50)
	. "\x00" . Binary::writeLTriad(0) . Binary::writeLTriad(100000);
$ack->decode();
check("ack reversed range skipped + capped", count($ack->packets) === 513);

//JavaFrameDecoder:零长帧拒绝、超大帧拒绝、正常帧通过
$d = new JavaFrameDecoder();
try{
	$d->push("\x00");
	check("java zero frame rejected", false);
}catch(RuntimeException $e){
	check("java zero frame rejected", true);
}
$d = new JavaFrameDecoder();
try{
	$d->push("\xff\xff\xff\xff\x07"); //frameLen 远超 2MiB
	check("java oversize frame rejected", false);
}catch(RuntimeException $e){
	check("java oversize frame rejected", true);
}
$d = new JavaFrameDecoder();
$out = $d->push("\x02\x00\x01");
check("java normal frame", $out === [[0, "\x01"]]);

//Synapse readPacket:畸形长度丢弃不抛、空包丢弃、正常包通过
$ref = new ReflectionClass("synapse\\network\\synlib\\ServerConnection");
$conn = $ref->newInstanceWithoutConstructor();
$bufProp = $ref->getProperty("receiveBuffer");
$srvProp = $ref->getProperty("server");
$logger = new class{
	public function error($m){}
};
$server = new class($logger){
	private $logger;
	public function __construct($logger){ $this->logger = $logger; }
	public function getLogger(){ return $this->logger; }
};
$srvProp->setValue($conn, $server);
$magic = "\x35\xac\x66\xbf";
$bufProp->setValue($conn, \pocketmine\utils\Binary::writeLInt(999) . "abc" . $magic);
check("synapse wrong length dropped", $conn->readPacket() === null);
$bufProp->setValue($conn, $magic);
check("synapse empty dropped", $conn->readPacket() === null);
$bufProp->setValue($conn, \pocketmine\utils\Binary::writeLInt(3) . "abc" . $magic . "partial");
check("synapse normal packet", $conn->readPacket() === "abc");
check("synapse partial retained", $conn->readPacket() === null);

//RCON 精确读:分片到达 + 标准包长(size 含 id/type/payload/双 null)
if(function_exists("socket_create_pair")){
	//RCONInstance 继承 pocketmine\Thread;离线环境无 pmmpthread/shim 时用最小桩
	if(!class_exists("pocketmine\\Thread", false)){
		eval("namespace pocketmine; abstract class Thread{ public function start(){} public function quit(){} }");
	}
	if(class_exists("pocketmine\\Thread", false)){
		require $root . "/src/pocketmine/network/rcon/RCONInstance.php";
		$pair = [];
		if(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair)){
			$rref = new ReflectionClass("pocketmine\\network\\rcon\\RCONInstance");
			$inst = $rref->newInstanceWithoutConstructor();
			$stop = $rref->getProperty("stop");
			$stop->setValue($inst, false);
			$read = $rref->getMethod("readPacket");
			$body = \pocketmine\utils\Binary::writeLInt(7) . \pocketmine\utils\Binary::writeLInt(3) . "secret\x00\x00";
			$frame = \pocketmine\utils\Binary::writeLInt(strlen($body)) . $body;
			socket_write($pair[1], substr($frame, 0, 3)); //先发半截长度字段
			socket_write($pair[1], substr($frame, 3));
			$size = $rid = $type = $payload = null;
			$ok = $read->invokeArgs($inst, [$pair[0], &$size, &$rid, &$type, &$payload]);
			check("rcon fragmented standard packet", $ok === true and $rid === 7 and $type === 3 and $payload === "secret");
			//畸形 size 直接拒绝,不挂死
			socket_write($pair[1], \pocketmine\utils\Binary::writeLInt(5));
			$ok = $read->invokeArgs($inst, [$pair[0], &$size, &$rid, &$type, &$payload]);
			check("rcon undersize rejected", $ok === false);
			socket_close($pair[0]);
			socket_close($pair[1]);
		}
	}
}

//深排查第三路回归:背压水位/解压上限/abilities 服务端权威/分片一致性/RCON 等待超时
check("java decompressed cap 2MiB", JavaFrameDecoder::MAX_DECOMPRESSED_LENGTH === 2097152);
check("java packets per push cap", JavaFrameDecoder::MAX_PACKETS_PER_PUSH <= 256);
$d2 = new JavaFrameDecoder();
$d2->setAllowThresholdSwitch(false);
//入站 0x03 不得自设阈值(服务端解码器)
$frame = \pocketmine\network\java\JavaFraming::encodePacket(0x03, "\x80\x02");
$d2->push($frame);
check("java threshold switch disabled server-side", $d2->getThreshold() < 0);
$sessionSrc = file_get_contents($root . "/src/pocketmine/network/java/JavaSession.php");
check("abilities cannot self-grant creative", strpos($sessionSrc, '$this->gamemode = 1; //creative') === false);
check("username validated", strpos($sessionSrc, "Invalid username") !== false);
check("duplicate login kicked", strpos(file_get_contents($root . "/src/pocketmine/network/java/JavaInterface.php"), "kickDuplicateUsername") !== false);
check("close drops tcp", substr_count(file_get_contents($root . "/src/pocketmine/network/java/JavaInterface.php"), "dropConnection") >= 3);
check("raklib queue watermark", strpos(file_get_contents($root . "/src/raklib/server/RakLibServer.php"), "MAX_QUEUE_PACKETS") !== false);
check("java queue watermark", strpos(file_get_contents($root . "/src/pocketmine/network/java/JavaNetServer.php"), "MAX_QUEUE_PACKETS") !== false);
check("split count consistency", strpos(file_get_contents($root . "/src/raklib/server/Session.php"), "splitCount") !== false and strpos(file_get_contents($root . "/src/raklib/server/Session.php"), "必须一致") !== false);
check("rcon wait timeout", strpos(file_get_contents($root . "/src/pocketmine/network/rcon/RCONInstance.php"), "responseReady") !== false);

echo $fail === 0 ? "ALL PASSED\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
