<?php

/*
 * Java 协议基础件回归测试:VarInt/VarLong/基础类型/Position/分帧压缩
 * 运行: bin\php\php.exe tools-port\test-java-codec.php
 */

require __DIR__ . "/../src/pocketmine/network/java/JavaBinaryStream.php";
require __DIR__ . "/../src/pocketmine/network/java/JavaFraming.php";
require __DIR__ . "/../src/pocketmine/network/java/JavaFrameDecoder.php";

use pocketmine\network\java\JavaBinaryStream;
use pocketmine\network\java\JavaFraming;
use pocketmine\network\java\JavaFrameDecoder;

$fail = 0;
function check(string $name, bool $cond){
	global $fail;
	echo ($cond ? "PASS " : "FAIL ") . $name . "\n";
	if(!$cond){
		$fail++;
	}
}

function rt(string $type, $value, callable $write, callable $read){
	$s = new JavaBinaryStream();
	$write($s, $value);
	$r = new JavaBinaryStream($s->getBuffer());
	$got = $read($r);
	check("$type roundtrip (" . var_export($value, true) . " => " . var_export($got, true) . ")", $got === $value && $r->feof());
}

echo "== VarInt 已知向量 ==\n";
$vecs = [
	0 => "\x00",
	1 => "\x01",
	2 => "\x02",
	127 => "\x7f",
	128 => "\x80\x01",
	255 => "\xff\x01",
	256 => "\x80\x02",
	2097151 => "\xff\xff\x7f",
	2147483647 => "\xff\xff\xff\xff\x07",
	-1 => "\xff\xff\xff\xff\x0f",
];
foreach($vecs as $v => $bytes){
	$s = new JavaBinaryStream();
	$s->writeVarInt($v);
	check("varint vec $v", $s->getBuffer() === $bytes);
	$r = new JavaBinaryStream($bytes);
	check("varint parse $v", $r->readVarInt() === $v);
}

echo "== VarLong 向量与 roundtrip ==\n";
$s = new JavaBinaryStream();
$s->writeVarLong(0);
check("varlong 0", $s->getBuffer() === "\x00");
$s = new JavaBinaryStream();
$s->writeVarLong(-1);
check("varlong -1", $s->getBuffer() === "\xff\xff\xff\xff\xff\xff\xff\xff\xff\x01");
foreach([0, 1, -1, 127, 128, 2147483647, PHP_INT_MAX, PHP_INT_MIN] as $v){
	rt("varlong", $v, function($s, $v){ $s->writeVarLong($v); }, function($s){ return $s->readVarLong(); });
}

echo "== 基础类型 roundtrip ==\n";
foreach([0, 1, -1, 2147483647, -2147483648] as $v){
	rt("int", $v, function($s, $v){ $s->writeInt($v); }, function($s){ return $s->readInt(); });
}
foreach([0, -1, PHP_INT_MAX, PHP_INT_MIN, 1234567890123] as $v){
	rt("long", $v, function($s, $v){ $s->writeLong($v); }, function($s){ return $s->readLong(); });
}
foreach([-32768, 32767, 0] as $v){
	rt("short", $v, function($s, $v){ $s->writeShort($v); }, function($s){ return $s->readShort(); });
}
foreach([65535, 0] as $v){
	rt("ushort", $v, function($s, $v){ $s->writeUShort($v); }, function($s){ return $s->readUShort(); });
}
rt("byte", -128, function($s, $v){ $s->writeByte($v); }, function($s){ return $s->readByte(); });
rt("ubyte", 255, function($s, $v){ $s->writeUByte($v); }, function($s){ return $s->readUByte(); });
rt("float", 3.1400001049041748 /*float32(3.14)*/, function($s, $v){ $s->writeFloat($v); }, function($s){ return $s->readFloat(); });
rt("double", -2.718281828459045, function($s, $v){ $s->writeDouble($v); }, function($s){ return $s->readDouble(); });
rt("string", "你好世界 Hello", function($s, $v){ $s->writeString($v); }, function($s){ return $s->readString(); });
rt("bool", true, function($s, $v){ $s->writeBool($v); }, function($s){ return $s->readBool(); });
rt("uuid", "069a79f444e94726a5befca90e38aaf5", function($s, $v){ $s->writeUUID($v); }, function($s){ return $s->readUUID(); });
rt("position", [-5, 70, 300], function($s, $v){ $s->writePosition($v[0], $v[1], $v[2]); }, function($s){ return $s->readPosition(); });
rt("position2", [-33554432, -2048, 33554431], function($s, $v){ $s->writePosition($v[0], $v[1], $v[2]); }, function($s){ return $s->readPosition(); });

echo "== 分帧 ==\n";
//无压缩: varint(0)+hello = \x00hello 共 6 字节,前缀 \x06
check("frame no-compress vec", JavaFraming::encodePacket(0x00, "hello", JavaFraming::NO_COMPRESSION) === "\x06\x00hello");

$d = new JavaFrameDecoder();
$pkts = $d->push("\x06\x00he");
check("frame partial 1", count($pkts) === 0);
$pkts = $d->push("llo");
check("frame partial complete", count($pkts) === 1 and $pkts[0][0] === 0x00 and $pkts[0][1] === "hello");

//粘包两帧一次 push
$two = JavaFraming::encodePacket(0x01, "ab", JavaFraming::NO_COMPRESSION) . JavaFraming::encodePacket(0x02, "cd", JavaFraming::NO_COMPRESSION);
$d = new JavaFrameDecoder();
$pkts = $d->push($two);
check("frame two packets", count($pkts) === 2 and $pkts[0] === [0x01, "ab"] and $pkts[1] === [0x02, "cd"]);

//压缩:大包走 zlib,小包走 dataLen=0
$d = new JavaFrameDecoder();
$d->setThreshold(64);
$big = str_repeat("A", 200) . random_bytes(64);
$enc = JavaFraming::encodePacket(0x2A, $big, 64);
$pkts = $d->push($enc);
check("frame compressed big", count($pkts) === 1 and $pkts[0] === [0x2A, $big]);

$d = new JavaFrameDecoder();
$d->setThreshold(64);
$small = "tiny";
$enc = JavaFraming::encodePacket(0x0B, $small, 64);
$pkts = $d->push($enc);
check("frame uncompressed small (dataLen=0)", count($pkts) === 1 and $pkts[0] === [0x0B, $small]);

//压缩 + 分片
$d = new JavaFrameDecoder();
$d->setThreshold(32);
$mid = str_repeat("Z", 100);
$enc = JavaFraming::encodePacket(0x33, $mid, 32);
$half = intdiv(strlen($enc), 2);
$pkts = $d->push(substr($enc, 0, $half));
check("frame compressed split 1", count($pkts) === 0);
$pkts = $d->push(substr($enc, $half));
check("frame compressed split 2", count($pkts) === 1 and $pkts[0] === [0x33, $mid]);

echo "\n" . ($fail === 0 ? "ALL TESTS PASSED" : "$fail TEST(S) FAILED") . "\n";
exit($fail === 0 ? 0 : 1);
