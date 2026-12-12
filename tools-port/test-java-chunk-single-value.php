<?php

require __DIR__ . "/../src/pocketmine/block/BlockCarrier.php";
require __DIR__ . "/../src/pocketmine/network/java/JavaBinaryStream.php";
require __DIR__ . "/../src/pocketmine/network/java/JavaNbt.php";
require __DIR__ . "/../src/pocketmine/network/java/JavaCodec.php";
require __DIR__ . "/../src/pocketmine/network/java/JavaBlockMap.php";
require __DIR__ . "/../src/pocketmine/network/java/JavaChunkSerializer.php";

use pocketmine\network\java\JavaBinaryStream;
use pocketmine\network\java\JavaChunkSerializer;

class TestServer{
	public static function getInstance(){
		return new self();
	}
	public function getFilePath() : string{
		return dirname(__DIR__) . "/";
	}
}

class TestFullChunk{
	private $blocks;
	private $meta;
	public function __construct(string $blocks, string $meta){
		$this->blocks = $blocks;
		$this->meta = $meta;
	}
	public function getBlockIdArray() : string{
		return $this->blocks;
	}
	public function getBlockDataArray() : string{
		return $this->meta;
	}
	public function getBiomeId(int $x, int $z) : int{
		return 1;
	}
	public function getTiles() : array{
		return [];
	}
	public function getLevel(){
		return null;
	}
}

class TestHarness{
	private static $failures = 0;
	public static function check(string $name, bool $ok) : void{
		echo ($ok ? "PASS " : "FAIL ") . $name . "\n";
		if(!$ok){
			++self::$failures;
		}
	}
	public static function finish() : void{
		echo self::$failures === 0 ? "ALL TESTS PASSED\n" : self::$failures . " TEST(S) FAILED\n";
		exit(self::$failures === 0 ? 0 : 1);
	}
}

function varIntLength(int $value) : int{
	$value &= 0xffffffff;
	$length = 1;
	while(($value & ~0x7f) !== 0){
		$value >>= 7;
		++$length;
	}
	return $length;
}

function skipNbtName(JavaBinaryStream $stream) : string{
	$length = $stream->readUShort();
	return $stream->get($length);
}

function skipChunkHeightmap(JavaBinaryStream $stream) : void{
	if($stream->readUByte() !== 10 || skipNbtName($stream) !== ""){
		throw new RuntimeException("Expected root NBT compound");
	}
	while(true){
		$type = $stream->readUByte();
		if($type === 0){
			return;
		}
		$name = skipNbtName($stream);
		if($type !== 12 || ($name !== "MOTION_BLOCKING" && $name !== "WORLD_SURFACE")){
			throw new RuntimeException("Unexpected heightmap NBT tag $type:$name");
		}
		$count = unpack("N", $stream->get(4))[1];
		$stream->get($count * 8);
	}
}

function readChunkSections(string $packet, int $expectedSections) : array{
	$stream = new JavaBinaryStream($packet);
	$stream->readInt();
	$stream->readInt();
	skipChunkHeightmap($stream);
	$dataLen = $stream->readVarInt();
	$data = new JavaBinaryStream($stream->get($dataLen));
	$sections = [];
	for($section = 0; $section < $expectedSections; ++$section){
		$start = $data->getOffset();
		$blockCount = $data->readShort();
		$blockBits = $data->readUByte();
		if($blockBits === 0){
			$blockPalette = [$data->readVarInt()];
			$blockLongCount = $data->readVarInt();
		}elseif($blockBits === 15){
			//direct palette: no palette array, storage holds global state ids
			$blockPalette = [];
			$blockLongCount = $data->readVarInt();
			$data->get($blockLongCount * 8);
		}else{
			$paletteCount = $data->readVarInt();
			$blockPalette = [];
			for($i = 0; $i < $paletteCount; ++$i){
				$blockPalette[] = $data->readVarInt();
			}
			$blockLongCount = $data->readVarInt();
			$data->get($blockLongCount * 8);
		}
		$biomeBits = $data->readUByte();
		if($biomeBits !== 0){
			throw new RuntimeException("Biome palette is expected to remain single-value");
		}
		$biomePalette = [$data->readVarInt()];
		$biomeLongCount = $data->readVarInt();
		$sections[] = [
			"start" => $start,
			"length" => $data->getOffset() - $start,
			"blockCount" => $blockCount,
			"blockBits" => $blockBits,
			"blockPalette" => $blockPalette,
			"blockLongCount" => $blockLongCount,
			"biomeBits" => $biomeBits,
			"biomePalette" => $biomePalette,
			"biomeLongCount" => $biomeLongCount,
		];
	}
	if(!$data->feof()){
		throw new RuntimeException("Section data has " . strlen($data->getRemaining()) . " trailing bytes");
	}
	return [$sections, $stream];
}

function testEmptySection() : void{
	$packet = JavaChunkSerializer::serializeEmpty(0, 0);
	$stream = new JavaBinaryStream($packet);
	$stream->readInt();
	$stream->readInt();
	skipChunkHeightmap($stream);
	$dataLength = $stream->readVarInt();
	$data = new JavaBinaryStream($stream->get($dataLength));
	$data->readShort();
	$blockBits = $data->readUByte();
	$blockState = $data->readVarInt();
	$blockLongCount = $data->readVarInt();
	$biomeBits = $data->readUByte();
	$biome = $data->readVarInt();
	$biomeLongCount = $data->readVarInt();
	TestHarness::check("empty section has zero-long block and biome storage", $blockBits === 0 && $blockState === 0 && $blockLongCount === 0 && $biomeBits === 0 && $biome === 1 && $biomeLongCount === 0); //biome palette 1 = plains in codec registry order (0 is ocean)
	TestHarness::check("empty section is 8 bytes and eight sections have exact boundary", $dataLength === 64 && $data->getOffset() === 8);
}

function testGeneratedChunk(string $name, string $blocks, string $meta, bool $terrain) : void{
	$chunk = new TestFullChunk($blocks, $meta);
	$packet = JavaChunkSerializer::serialize($chunk, 2, -3);
	list($sections, $outer) = readChunkSections($packet, JavaChunkSerializer::SECTIONS);
	$allBoundaries = count($sections) === 8;
	foreach($sections as $section){
		$expectedSectionLength = 2 + 1;
		if($section["blockBits"] === 0){
			$expectedSectionLength += varIntLength($section["blockPalette"][0]);
		}else{
			$expectedSectionLength += varIntLength(count($section["blockPalette"]));
			foreach($section["blockPalette"] as $stateId){
				$expectedSectionLength += varIntLength($stateId);
			}
		}
		$expectedSectionLength += varIntLength($section["blockLongCount"]) + $section["blockLongCount"] * 8;
		$expectedSectionLength += 1 + varIntLength($section["biomePalette"][0]) + varIntLength($section["biomeLongCount"]);
		$allBoundaries = $allBoundaries && $section["length"] === $expectedSectionLength;
		$allBoundaries = $allBoundaries && $section["blockLongCount"] === ($section["blockBits"] === 0 ? 0 : 256);
		$allBoundaries = $allBoundaries && $section["biomeLongCount"] === 0;
		$allBoundaries = $allBoundaries && $section["biomeBits"] === 0;
	}
	$outer->readVarInt(); // block entity count
	$outer->readBool();
	for($i = 0; $i < 4; ++$i){
		$outer->get($outer->readVarInt() * 8);
	}
	$skyArrays = $outer->readVarInt();
	for($i = 0; $i < $skyArrays; ++$i){
		$outer->get($outer->readVarInt());
	}
	$blockArrays = $outer->readVarInt();
	for($i = 0; $i < $blockArrays; ++$i){
		$outer->get($outer->readVarInt());
	}
	TestHarness::check("$name section boundaries, palette storage, and total packet length", $allBoundaries && $outer->feof());
	if(!$terrain){
		TestHarness::check("$name has single-value block state and biome in all sections", count(array_filter($sections, function($s){ return $s["blockBits"] === 0 && $s["blockLongCount"] === 0 && $s["biomeBits"] === 0 && $s["biomeLongCount"] === 0; })) === 8);
	}else{
		TestHarness::check("$name has terrain sections on both sides of y=16 boundary", $sections[0]["blockCount"] === 256 && $sections[1]["blockCount"] === 0 && $sections[2]["blockCount"] === 256 && $sections[3]["blockCount"] === 0 && $sections[4]["blockCount"] === 0 && $sections[5]["blockCount"] === 0 && $sections[6]["blockCount"] === 0 && $sections[7]["blockCount"] === 0);
		TestHarness::check("$name multi-value block sections retain 256 packed longs for 4096 states", $sections[0]["blockLongCount"] === 256 && $sections[2]["blockLongCount"] === 256);
	}
}

// Test-only Server and FullChunk stubs keep execution independent of server startup.
class_alias(TestServer::class, "pocketmine\\Server");
class_alias(TestFullChunk::class, "pocketmine\\level\\format\\FullChunk");

// Build deterministic PE arrays: all-air, then full stone layers at y=0 and y=32.
$airBlocks = str_repeat("\x00", 32768);
$emptyMeta = str_repeat("\x00", 16384);
$terrainBlocks = $airBlocks;
for($x = 0; $x < 16; ++$x){
	for($z = 0; $z < 16; ++$z){
		$base = ($x << 11) | ($z << 7);
		$terrainBlocks[$base] = "\x01";
		$terrainBlocks[$base | 32] = "\x01";
	}
}

testEmptySection();
testGeneratedChunk("all-air chunk", $airBlocks, $emptyMeta, false);
testGeneratedChunk("terrain chunk", $terrainBlocks, $emptyMeta, true);
TestHarness::finish();
