<?php

/*
 * Standalone Java 1.19.2 framing audit.
 * Run: bin/php/php tools-port/test-java-framing-audit.php
 *
 * This test intentionally includes malformed compression vectors. A failed
 * rejection assertion is a confirmed protocol-validation defect in the
 * implementation under test, not a network/server test failure.
 */

require __DIR__ . "/../src/pocketmine/network/java/JavaBinaryStream.php";
require __DIR__ . "/../src/pocketmine/network/java/JavaFraming.php";
require __DIR__ . "/../src/pocketmine/network/java/JavaFrameDecoder.php";

use pocketmine\network\java\JavaBinaryStream;
use pocketmine\network\java\JavaFrameDecoder;
use pocketmine\network\java\JavaFraming;

$fail = 0;
$pass = 0;

function checkResult(string $name, bool $condition) : void{
	global $fail, $pass;
	if($condition){
		++$pass;
		echo "PASS $name\n";
	}else{
		++$fail;
		echo "FAIL $name\n";
	}
}

function checkThrows(string $name, callable $callback) : void{
	$thrown = false;
	$previous = set_error_handler(function() : bool{
		return true;
	});
	try{
		$callback();
	}catch(\Throwable $e){
		$thrown = true;
	}finally{
		restore_error_handler();
	}
	checkResult($name, $thrown);
}

function varInt(int $value) : string{
	$s = new JavaBinaryStream();
	$s->writeVarInt($value);
	return $s->getBuffer();
}

function compressedFrame(string $packetBytes, int $declaredLength) : string{
	$body = varInt($declaredLength) . zlib_encode($packetBytes, ZLIB_ENCODING_DEFLATE);
	return varInt(strlen($body)) . $body;
}

function decodeOne(string $frame, int $threshold = JavaFraming::NO_COMPRESSION) : array{
	$decoder = new JavaFrameDecoder();
	$decoder->setThreshold($threshold);
	$result = $decoder->push($frame);
	if(count($result) !== 1){
		throw new RuntimeException("expected one packet, got " . count($result));
	}
	return $result[0];
}

function protocolMappings(array $types) : array{
	return $types["packet"][1][0]["type"][1]["mappings"] ?? [];
}

echo "== valid frame vectors ==\n";
$frame = JavaFraming::encodePacket(0x00, "hello");
checkResult("uncompressed wire vector", $frame === "\x06\x00hello");
checkResult("uncompressed packet id and payload", decodeOne($frame) === [0x00, "hello"]);

$frame = JavaFraming::encodePacket(0x80, "x");
checkResult("two-byte packet id", decodeOne($frame) === [0x80, "x"]);
$frame = JavaFraming::encodePacket(0x3fff, "packet");
checkResult("three-byte packet id boundary", decodeOne($frame) === [0x3fff, "packet"]);

$longPayload = str_repeat("L", 127);
$frame = JavaFraming::encodePacket(0x2a, $longPayload);
$outer = new JavaBinaryStream($frame);
$outerLength = $outer->readVarInt();
checkResult("two-byte frame length boundary", $outerLength === 128 and $outerLength === strlen($outer->getRemaining()));
checkResult("frame length and packet id roundtrip", decodeOne($frame) === [0x2a, $longPayload]);

// Every split point must preserve a partial frame until the final byte arrives.
echo "== partial uncompressed frames ==\n";
$frame = JavaFraming::encodePacket(0x11, str_repeat("partial", 20));
for($cut = 0; $cut <= strlen($frame); ++$cut){
	$decoder = new JavaFrameDecoder();
	$first = $decoder->push(substr($frame, 0, $cut));
	$second = $decoder->push(substr($frame, $cut));
	$expectedFirst = $cut === strlen($frame) ? 1 : 0;
	$expectedSecond = $cut === strlen($frame) ? 0 : 1;
	$ok = count($first) === $expectedFirst and count($second) === $expectedSecond;
	if($expectedSecond === 1){
		$ok = $ok and $second[0] === [0x11, str_repeat("partial", 20)];
	}
	checkResult("partial uncompressed split $cut", $ok);
}

$two = JavaFraming::encodePacket(0x01, "one") . JavaFraming::encodePacket(0x02, "two");
$decoder = new JavaFrameDecoder();
$packets = $decoder->push($two);
checkResult("two coalesced uncompressed frames", $packets === [[0x01, "one"], [0x02, "two"]]);

echo "== valid compressed frames ==\n";
$threshold = 32;
$largePayload = str_repeat("compressed-data-", 20);
$frame = JavaFraming::encodePacket(0x2a, $largePayload, $threshold);
$decoder = new JavaFrameDecoder();
$decoder->setThreshold($threshold);
$packets = $decoder->push($frame);
checkResult("compressed packet roundtrip", $packets === [[0x2a, $largePayload]]);

$outer = new JavaBinaryStream($frame);
$outerLength = $outer->readVarInt();
$body = new JavaBinaryStream($outer->get($outerLength));
$declaredLength = $body->readVarInt();
checkResult("compressed data length is exact", $declaredLength === strlen(varInt(0x2a) . $largePayload));
checkResult("compressed frame consumes declared length", $outer->feof());

$smallPayload = "below-threshold";
$frame = JavaFraming::encodePacket(0x0b, $smallPayload, $threshold);
$outer = new JavaBinaryStream($frame);
$outerLength = $outer->readVarInt();
$body = new JavaBinaryStream($outer->get($outerLength));
checkResult("small compressed-mode packet uses data length zero", $body->readVarInt() === 0);
checkResult("small compressed-mode packet roundtrip", decodeOne($frame, $threshold) === [0x0b, $smallPayload]);

// Check every split point for a compressed frame as well.
$frame = JavaFraming::encodePacket(0x33, str_repeat("Z", 100), $threshold);
for($cut = 0; $cut <= strlen($frame); ++$cut){
	$decoder = new JavaFrameDecoder();
	$decoder->setThreshold($threshold);
	$first = $decoder->push(substr($frame, 0, $cut));
	$second = $decoder->push(substr($frame, $cut));
	$expectedFirst = $cut === strlen($frame) ? 1 : 0;
	$expectedSecond = $cut === strlen($frame) ? 0 : 1;
	$ok = count($first) === $expectedFirst and count($second) === $expectedSecond;
	if($expectedSecond === 1){
		$ok = $ok and $second[0] === [0x33, str_repeat("Z", 100)];
	}
	checkResult("partial compressed split $cut", $ok);
}

$two = JavaFraming::encodePacket(0x01, str_repeat("A", 64), $threshold)
	. JavaFraming::encodePacket(0x02, str_repeat("B", 64), $threshold);
$decoder = new JavaFrameDecoder();
$decoder->setThreshold($threshold);
$packets = $decoder->push($two);
checkResult("two coalesced compressed frames", $packets === [[0x01, str_repeat("A", 64)], [0x02, str_repeat("B", 64)]]);

echo "== malformed frame guards ==\n";
// 2^21 (2097152), one above the documented 2^21-1 limit.
$tooLargePrefix = "\x80\x80\x80\x01" . "x";
checkThrows("reject frame length above 2^21-1", function() use($tooLargePrefix) : void{
	(new JavaFrameDecoder())->push($tooLargePrefix);
});

// The protocol's uncompressed length is exact, not merely a zlib output cap.
$packet = varInt(0x2a) . str_repeat("m", 39); // 40 uncompressed bytes
checkThrows("reject compressed frame with declared length larger than output", function() use($packet, $threshold) : void{
	decodeOne(compressedFrame($packet, strlen($packet) + 1), $threshold);
});

// A non-zero data length below the negotiated threshold is a protocol
// violation: packets smaller than the threshold must be sent uncompressed
// with data length 0. The decoder must reject this (fixed after the
// 2026-12-12 audit; previously this assertion locked in the buggy
// acceptance as a PASS).
$shortPacket = varInt(0x2a) . str_repeat("s", 19); // 20 uncompressed bytes
checkThrows("reject compressed frame with non-zero data length below threshold", function() use($shortPacket, $threshold) : void{
	decodeOne(compressedFrame($shortPacket, strlen($shortPacket)), $threshold);
});

// A non-zero data length smaller than the actual output is also invalid.
$packet = varInt(0x2a) . str_repeat("n", 39); // 40 uncompressed bytes
checkThrows("reject compressed frame with declared length smaller than output", function() use($packet, $threshold) : void{
	decodeOne(compressedFrame($packet, strlen($packet) - 1), $threshold);
});

// Java's VarInt is capped at five bytes. A sixth byte must be rejected.
$malformedPacketId = "\x06\x80\x80\x80\x80\x80\x00";
checkThrows("reject packet id VarInt longer than five bytes", function() use($malformedPacketId) : void{
	(new JavaFrameDecoder())->push($malformedPacketId);
});

// The fifth VarInt byte carries only four payload bits for a signed 32-bit
// value. The current reader accepts the invalid high nibble.
$invalidFifthByte = "\x05\x80\x80\x80\x80\x10";
checkThrows("reject packet id VarInt with invalid fifth byte", function() use($invalidFifthByte) : void{
	(new JavaFrameDecoder())->push($invalidFifthByte);
});

echo "== socket and lifecycle source checks ==\n";
// TODO(audit 2026-12-12 P2-23): the four checks below are source-string
// matches, not behavior tests. They false-fail on renames/refactors and
// false-pass if the logic around the matched line breaks. They cannot be
// converted to offline behavior tests here because JavaNetServer /
// JavaInterface / JavaSession need a running server (sockets, threads,
// Level) to exercise; replace them with integration tests against a
// booted server when that harness exists. Kept for now as tripwires for
// the specific lines the audit flagged.
$netSource = file_get_contents(__DIR__ . "/../src/pocketmine/network/java/JavaNetServer.php");
$interfaceSource = file_get_contents(__DIR__ . "/../src/pocketmine/network/java/JavaInterface.php");
$sessionSource = file_get_contents(__DIR__ . "/../src/pocketmine/network/java/JavaSession.php");
checkResult("socket write keeps unsent suffix", strpos($netSource, '$sendBuf[$id] = (string)substr($sendBuf[$id], $n);') !== false);
$interfaceCloseStart = strpos($interfaceSource, 'public function closeSession(');
$interfaceCloseEnd = strpos($interfaceSource, "\n\tpublic function onPlayReady", $interfaceCloseStart);
$interfaceCloseBody = $interfaceCloseStart === false ? "" : substr($interfaceSource, $interfaceCloseStart, $interfaceCloseEnd === false ? null : $interfaceCloseEnd - $interfaceCloseStart);
$playerCloseStart = strpos($interfaceSource, 'public function close(Player $player');
$playerCloseEnd = $playerCloseStart === false ? false : strpos($interfaceSource, "\n\tpublic function setName", $playerCloseStart);
$playerCloseBody = $playerCloseStart === false ? "" : substr($interfaceSource, $playerCloseStart, $playerCloseEnd === false ? null : $playerCloseEnd - $playerCloseStart);
$sessionCloseStart = strpos($sessionSource, 'public function close(){');
$sessionCloseBody = $sessionCloseStart === false ? "" : substr($sessionSource, $sessionCloseStart);
checkResult("JavaSession close delegates to interface", strpos($sessionCloseBody, '$this->interface->closeSession(') !== false);
// JavaSession::close() delegates bookkeeping to JavaInterface::closeSession;
// the interface's explicit player-close path owns the C command.
checkResult("player close enqueues socket close", strpos($playerCloseBody, '$this->forceCloseSession(') !== false && strpos($interfaceSource, '$this->dropConnection($sessionId);') !== false);
checkResult("socket close removes pending send queue", strpos($netSource, 'unset($idBySocket[spl_object_id($clients[$cid])], $clients[$cid], $sendBuf[$cid], $clientAddr[$cid], $lastActivity[$cid]);') !== false);

echo "== packet id resources ==\n";
$resourceDir = __DIR__ . "/../src/pocketmine/resources/java1.19.2";
$ids = json_decode(file_get_contents($resourceDir . "/packet-ids.json"), true);
$protocol = json_decode(file_get_contents($resourceDir . "/protocol.json"), true);
$resourcePaths = [
	"handshaking.toServer" => ["handshaking", "toServer"],
	"status.toClient" => ["status", "toClient"],
	"status.toServer" => ["status", "toServer"],
	"login.toClient" => ["login", "toClient"],
	"login.toServer" => ["login", "toServer"],
	"play.toClient" => ["play", "toClient"],
	"play.toServer" => ["play", "toServer"],
];
foreach($resourcePaths as $label => [$phase, $direction]){
	$actual = [];
	foreach(protocolMappings($protocol[$phase][$direction]["types"]) as $hex => $name){
		$actual[$name] = intval($hex, 0);
	}
	$match = isset($ids[$label]) and count($ids[$label]) === count($actual);
	if($match){
		foreach($ids[$label] as $name => $id){
			if(!isset($actual[$name]) or $actual[$name] !== $id){
				$match = false;
				break;
			}
		}
	}
	checkResult("$label matches protocol.json", $match);
}

printf("\n%d passed, %d failed\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
