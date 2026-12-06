<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_|  | | | | |  __/_____| |  | |  __/
 * |_|   \___| \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * 0.14 FullChunk(16x16x128 列式存储,索引 (x<<11)|(z<<7)|y) → 1.19.2 map_chunk 包体。
 * 世界高度按自定义 codec 为 128 → 8 个 section;
 * - biome:PE 每列 biome id → codec 注册索引,每 section 64 项(4x4x4, x 最快)palette
 * - 光照:PE skyLight/blockLight 数组按 section 重组(洞穴不再全亮,火把有光)
 * - block entities:箱子/熔炉/刷怪笼/牌子/酿造台/头颅 tile → Java NBT
 * 注意:1.18+ 区块内的 packed long 数组是小端(entry 不跨 long),与 NBT 大端不同。
 *
 */

namespace pocketmine\network\java;

use pocketmine\level\format\FullChunk;

class JavaChunkSerializer{

	const SECTIONS = 8; //128 / 16,与 JavaCodec 的 dimension height 一致
	/** light 段数 = sections + 2(1.19.2 客户端按此解析 mask 长度) */
	const LIGHT_SECTIONS = self::SECTIONS + 2;
	/** 10 位全 1 的 light mask */
	const LIGHT_MASK_ALL = 0x3FF;

	/**
	 * 序列化完整 map_chunk(0x21) 包体
	 * 注意:坐标必须用调用方循环里的真实区块坐标(chunk 对象的 getX/getZ 可能未初始化)
	 */
	public static function serialize(FullChunk $chunk, int $chunkX, int $chunkZ) : string{
		$blocks = $chunk->getBlockIdArray();
		$meta = $chunk->getBlockDataArray();

		$stream = new JavaBinaryStream();
		$stream->writeInt($chunkX);
		$stream->writeInt($chunkZ);

		$heightmap = self::computeHeightmap($blocks);
		$stream->put(JavaNbt::writeRoot([
			"MOTION_BLOCKING" => JavaNbt::longArray($heightmap),
			"WORLD_SURFACE" => JavaNbt::longArray($heightmap),
		]));

		$neighborAt = self::makeNeighborLookup($chunk, $chunkX, $chunkZ);
		//排查开关:GENISYS_NO_BIOME=1 关闭 biome 翻译(全 plains)
		$biome64 = getenv("GENISYS_NO_BIOME") === "1"
			? array_fill(0, 64, JavaCodec::biomeIndexOfPe(1))
			: self::computeBiomePalette($chunk);
		$data = self::serializeSections($blocks, $meta, $neighborAt, $biome64);
		$stream->writeVarInt(strlen($data));
		$stream->put($data);

		//block entities(箱子/熔炉/刷怪笼/牌子/酿造台/头颅)
		$ents = self::serializeBlockEntities($chunk);
		$stream->writeVarInt(count($ents));
		foreach($ents as $nbt){
			$stream->put($nbt);
		}

		//light:1.19.2 的 light 段数是 sections + 2(下方预留段 + 各 section + 顶部预留段),
		//即 8 + 2 = 10 段。mask 长度必须与段数一致,否则原版客户端整包解析错位、
		//区块被丢弃,表现为永远卡在"加载地形"界面。
		//McRegion 存档不保存光照(运行时重算),PE 数组长度不对时 fallback:sky 全亮 / block 空。
		//McRegion 存档不保存光照 → 近似计算:skyLight 列遮挡扫描,blockLight 发光方块 BFS 泛光
		//排查开关:GENISYS_NO_LIGHT=1 关闭(全亮 fallback)
		if(getenv("GENISYS_NO_LIGHT") === "1"){
			$skyLight = null;
			$blockLight = null;
		}else{
			list($skyLight, $blockLight) = self::computeLight($blocks);
		}
		//协议下标:light 段 0 = section -1(世界底下),1-8 = 世界段,9 = 世界顶上
		$stream->writeBool(true); //trustEdges
		self::writeBitSet($stream, self::LIGHT_MASK_ALL); //skyLightMask: 10 位全 1
		$blockMask = 0;
		if($blockLight !== null){
			foreach($blockLight as $s => $data2){
				if($data2 !== null){
					$blockMask |= (1 << ($s + 1));
				}
			}
		}
		self::writeBitSet($stream, $blockMask); //blockLightMask
		self::writeBitSet($stream, 0); //emptySkyLightMask
		self::writeBitSet($stream, (~$blockMask) & self::LIGHT_MASK_ALL); //emptyBlockLightMask

		$stream->writeVarInt(self::LIGHT_SECTIONS); //skyLight 段数 = 10
		for($i = 0; $i < self::LIGHT_SECTIONS; ++$i){
			if($i === 0){
				$sectionData = str_repeat("\x00", 2048); //section -1(y<0)无天光
			}elseif($i === self::LIGHT_SECTIONS - 1){
				$sectionData = str_repeat("\xff", 2048); //世界顶上恒亮
			}else{
				$sectionData = ($skyLight !== null and isset($skyLight[$i - 1])) ? $skyLight[$i - 1] : str_repeat("\xff", 2048);
			}
			$stream->writeVarInt(strlen($sectionData));
			$stream->put($sectionData);
		}
		$blockSections = [];
		if($blockLight !== null){
			foreach($blockLight as $s => $data2){
				if($data2 !== null){
					$blockSections[$s + 1] = $data2;
				}
			}
		}
		$stream->writeVarInt(count($blockSections)); //blockLight:只发非空段
		foreach($blockSections as $data2){
			$stream->writeVarInt(strlen($data2));
			$stream->put($data2);
		}

		return $stream->getBuffer();
	}

	/**
	 * 空区块(全空气):客户端按视距要求所有区块都存在,缺失会永远卡在加载界面
	 */
	public static function serializeEmpty(int $chunkX, int $chunkZ) : string{
		$stream = new JavaBinaryStream();
		$stream->writeInt($chunkX);
		$stream->writeInt($chunkZ);

		//heightmap 全 0
		$stream->put(JavaNbt::writeRoot([
			"MOTION_BLOCKING" => JavaNbt::longArray(array_fill(0, 32, 0)),
			"WORLD_SURFACE" => JavaNbt::longArray(array_fill(0, 32, 0)),
		]));

		$entry = new JavaBinaryStream();
		$entry->writeShort(0); //blockCount
		$entry->writeUByte(0); //bits=0 single-value palette
		$entry->writeVarInt(0); //single block state palette value:air
		$entry->writeVarInt(0); //single-value storage still has a zero-long array length
		$entry->writeUByte(0); //biome bits=0
		$entry->writeVarInt(0); //single biome palette value:plains
		$entry->writeVarInt(0); //single-value biome storage:zero longs
		$section = $entry->getBuffer();

		$stream->writeVarInt(strlen($section) * self::SECTIONS);
		for($i = 0; $i < self::SECTIONS; ++$i){
			$stream->put($section);
		}

		$stream->writeVarInt(0); //block entities

		$stream->writeBool(true); //trustEdges
		self::writeBitSet($stream, self::LIGHT_MASK_ALL); //skyLightMask: 10 位全 1
		self::writeBitSet($stream, 0); //blockLightMask
		self::writeBitSet($stream, 0); //emptySkyLightMask
		self::writeBitSet($stream, self::LIGHT_MASK_ALL); //emptyBlockLightMask

		$stream->writeVarInt(self::LIGHT_SECTIONS);
		for($i = 0; $i < self::LIGHT_SECTIONS; ++$i){
			$stream->writeVarInt(2048);
			$stream->put(str_repeat("\xff", 2048));
		}
		$stream->writeVarInt(0);

		return $stream->getBuffer();
	}

	/**
	 * 8 个 section 的 chunk data 部分
	 */
	private static function serializeSections(string $blocks, string $meta, ?callable $neighborAt, array $biome64) : string{
		$out = "";
		for($s = 0; $s < self::SECTIONS; ++$s){
			$palette = [];
			$indices = "";
			$blockCount = 0;

			//遍历顺序必须按 Java 约定 y,z,x(与 PE 的 x,z,y 存储序不同,读用 PE 索引)
			for($y = 0; $y < 16; ++$y){
				for($z = 0; $z < 16; ++$z){
					for($x = 0; $x < 16; ++$x){
						$gi = ($x << 11) | ($z << 7) | ($s << 4) | $y;
						$id = ord($blocks[$gi]);
						if($id === 0){
							$state = JavaBlockMap::toJava(0, 0);
						}else{
							$m = (ord($meta[$gi >> 1]) >> (($gi & 1) << 2)) & 0xf;
							$state = JavaBlockMap::toJava($id, $m, $neighborAt);
							++$blockCount;
						}
						if(!isset($palette[$state])){
							$palette[$state] = count($palette);
						}
						$indices .= chr($palette[$state]);
					}
				}
			}

			$paletteCount = count($palette);
			$entry = new JavaBinaryStream();
			$entry->writeShort($blockCount);
			if($paletteCount === 1){
				//单值段仍需写出 zero-long storage 的 VarInt 长度
				$entry->writeUByte(0);
				$entry->writeVarInt(array_keys($palette)[0]);
				$entry->writeVarInt(0);
			}else{
				$bits = 4;
				while((1 << $bits) < $paletteCount){
					$bits += 1; //4..8 足够(段内唯一状态 < 256)
				}
				$entry->writeUByte($bits);
				$entry->writeVarInt($paletteCount);
				foreach(array_keys($palette) as $stateId){
					$entry->writeVarInt($stateId);
				}
				$entry->put(self::packIndices($indices, $bits));
			}
			//biome 容器(每 section 64 项,PE 列 biome 全高一致)
			$entry->put(self::packBiomeSection($biome64));
			$out .= $entry->getBuffer();
		}
		return $out;
	}

	/**
	 * PE 列 biome → 64 项 codec 索引数组(全 section 相同,算一次)
	 * Java biome 数组顺序:x 最快,其次 z,y 最慢;index = (y>>2)*16 + (z>>2)*4 + (x>>2)
	 * @return int[] 64 个 codec biome 索引
	 */
	private static function computeBiomePalette(FullChunk $chunk) : array{
		$out = [];
		for($yq = 0; $yq < 4; ++$yq){
			for($zq = 0; $zq < 4; ++$zq){
				for($xq = 0; $xq < 4; ++$xq){
					//取 4x4 列组第一列的 biome id(0.14 biome 全列一致)
					$pe = $chunk->getBiomeId($xq * 4, $zq * 4);
					$out[] = JavaCodec::biomeIndexOfPe($pe);
				}
			}
		}
		return $out;
	}

	/**
	 * 64 项 biome 索引 → 1.19.2 biome palette 容器(无全局 palette,值 = codec 索引)
	 */
	private static function packBiomeSection(array $biome64) : string{
		//单值 biome(取本段最高频的 codec 索引):bits=0 最简形态,杜绝多值 palette 的解析风险。
		//(PE 0.14 每列单 biome,精度损失仅限 4x4 组交界处;一旦稳定可再恢复精细多值)
		$counts = array_count_values($biome64);
		arsort($counts);
		$val = (int)array_key_first($counts);
		$entry = new JavaBinaryStream();
		$entry->writeUByte(0);
		$entry->writeVarInt($val);
		$entry->writeVarInt(0);
		return $entry->getBuffer();
	}

	/**
	 * 光照近似计算:
	 * - skyLight:每列从顶往下,遇不透明方块后归 0(PE 索引 y 连续,列扫描高效)
	 * - blockLight:发光方块(SIMPLE/直查表 emitLight)作为光源,全区块 6 向 BFS 衰减
	 *
	 * @return string[][] [skyLight 8×2048, blockLight 8×2048(全 0 段为 null)]
	 */
	private static function computeLight(string $blocks) : array{
		$sky = str_repeat("\x0f", 32768);
		$block = str_repeat("\x00", 32768);
		$queue = [];
		//局部查表缓存:每区块每 id 只真正调用一次 peLightProps(否则 32k 次函数调用,单区块秒级)
		$lp = [];
		$lpFor = function(int $id) use (&$lp) : array{
			return $lp[$id] ?? ($lp[$id] = JavaBlockMap::peLightProps($id));
		};
		//单 pass:列扫描 sky + 收集光源
		for($x = 0; $x < 16; ++$x){
			for($z = 0; $z < 16; ++$z){
				$base = ($x << 11) | ($z << 7);
				$light = 15;
				for($y = 127; $y >= 0; --$y){
					$idx = $base | $y;
					$id = ord($blocks[$idx]);
					$props = $lpFor($id);
					if($props[0] > 0){
						$block[$idx] = chr($props[0]);
						$queue[] = $idx;
					}
					if($props[1] === 1){
						$light = 0;
					}
					$sky[$idx] = chr($light);
					if($light === 0){
						//该列剩余部分全 0,直接填完跳出
						for($yy = $y - 1; $yy >= 0; --$yy){
							$sky[$base | $yy] = "\x00";
						}
						break;
					}
				}
			}
		}
		//BFS 泛光(6 邻,亮度 -1,不透光格停止)
		$head = 0;
		$n = count($queue);
		while($head < $n){
			$idx = $queue[$head++];
			$v = ord($block[$idx]);
			if($v <= 1){
				continue;
			}
			$y = $idx & 0x7F;
			$rest = $idx >> 7;
			$z = $rest & 0x0F; //PE 索引:z 占 4 位(x<<11 | z<<7 | y)
			$x = $rest >> 4;
			$neighbors = [];
			if($x > 0) $neighbors[] = $idx - 2048;
			if($x < 15) $neighbors[] = $idx + 2048;
			if($z > 0) $neighbors[] = $idx - 128;
			if($z < 15) $neighbors[] = $idx + 128;
			if($y > 0) $neighbors[] = $idx - 1;
			if($y < 127) $neighbors[] = $idx + 1;
			$nv = $v - 1;
			foreach($neighbors as $nb){
				$props = $lpFor(ord($blocks[$nb]));
				if($props[1] === 1){
					continue;
				}
				if(ord($block[$nb]) < $nv){
					$block[$nb] = chr($nv);
					if($nv > 1){
						$queue[] = $nb;
						++$n;
					}
				}
			}
		}
		//重排为 section(y,z,x 顺序,每段 2048)
		$skyOut = [];
		$blockOut = [];
		for($s = 0; $s < self::SECTIONS; ++$s){
			//协议:每段恒 2048 字节,每字节 2 格(nibble):偶格低半字节、奇格高半字节
			$skySec = str_repeat("\x00", 2048);
			$blockSec = str_repeat("\x00", 2048);
			$blockNonZero = false;
			for($y = 0; $y < 16; ++$y){
				for($z = 0; $z < 16; ++$z){
					for($x = 0; $x < 16; ++$x){
						$si = ($x << 11) | ($z << 7) | ($s << 4) | $y;
						$di = ($y << 8) | ($z << 4) | $x;
						$sv = ord($sky[$si]);
						$bv = ord($block[$si]);
						if($sv !== 0){
							if(($di & 1) === 0){
								$skySec[$di >> 1] = chr((ord($skySec[$di >> 1]) & 0xF0) | $sv);
							}else{
								$skySec[$di >> 1] = chr((ord($skySec[$di >> 1]) & 0x0F) | ($sv << 4));
							}
						}
						if($bv !== 0){
							$blockNonZero = true;
							if(($di & 1) === 0){
								$blockSec[$di >> 1] = chr((ord($blockSec[$di >> 1]) & 0xF0) | $bv);
							}else{
								$blockSec[$di >> 1] = chr((ord($blockSec[$di >> 1]) & 0x0F) | ($bv << 4));
							}
						}
					}
				}
			}
			$skyOut[$s] = $skySec;
			$blockOut[$s] = $blockNonZero ? $blockSec : null;
		}
		return [$skyOut, $blockOut];
	}

	/**
	 * chunk 内 tile → Java block entity NBT(root compound)数组
	 * @return string[]
	 */
	private static function serializeBlockEntities(FullChunk $chunk) : array{
		$out = [];
		foreach($chunk->getTiles() as $tile){
			$name = $tile->getName();
			$x = (int)$tile->x;
			$y = (int)$tile->y;
			$z = (int)$tile->z;
			$base = ["id" => null, "x" => JavaNbt::i($x), "y" => JavaNbt::i($y), "z" => JavaNbt::i($z)];
			switch($name){
				case "Chest":
					$items = self::inventoryNbt($tile, 27);
					if($items === null){
						continue 2;
					}
					$base["id"] = JavaNbt::str("minecraft:chest");
					$base["Items"] = $items;
					break;
				case "Furnace":
					$items = self::inventoryNbt($tile, 3);
					if($items === null){
						continue 2;
					}
					$base["id"] = JavaNbt::str("minecraft:furnace");
					$base["Items"] = $items;
					break;
				case "BrewingStand":
					$items = self::inventoryNbt($tile, 5);
					if($items === null){
						continue 2;
					}
					$base["id"] = JavaNbt::str("minecraft:brewing_stand");
					$base["Items"] = $items;
					break;
				case "MobSpawner":
					$base["id"] = JavaNbt::str("minecraft:mob_spawner");
					break;
				case "Sign":
					$base["id"] = JavaNbt::str("minecraft:sign");
					$text = $tile->getText();
					for($i = 1; $i <= 4; ++$i){
						$line = is_array($text) ? (string)($text[$i - 1] ?? "") : "";
						//0.14 牌子 Text 存的可能是 JSON 文本组件,已带 { 则直接透传
						if($line !== "" and $line[0] === "{"){
							$base["Text$i"] = JavaNbt::str($line);
						}else{
							$json = json_encode(["text" => $line], JSON_UNESCAPED_UNICODE);
							$base["Text$i"] = JavaNbt::str($json === false ? "" : $json);
						}
					}
					break;
				case "Skull":
					$base["id"] = JavaNbt::str("minecraft:skull");
					break;
				default:
					continue 2;
			}
			$out[] = JavaNbt::writeRoot($base);
		}
		return $out;
	}

	/**
	 * PE 容器 tile → Java Items NBT(list of compound);超容量/空物品跳过
	 * @return array|null JavaNbt list 值
	 */
	private static function inventoryNbt($tile, int $maxSlots) : ?array{
		try{
			$inv = $tile->getRealInventory();
		}catch(\Throwable $e){
			return null;
		}
		if($inv === null){
			return null;
		}
		$items = [];
		foreach($inv->getContents() as $slot => $item){
			$slot = (int)$slot;
			if($slot >= $maxSlots or $item === null or $item->getCount() <= 0){
				continue;
			}
			$javaName = JavaBlockMap::peItemName($item->getId(), $item->getDamage());
			if($javaName === null or JavaBlockMap::blockItemId($javaName) === null){
				continue;
			}
			$items[] = [
				"Slot" => JavaNbt::b($slot),
				"id" => JavaNbt::str("minecraft:" . $javaName),
				"Count" => JavaNbt::b(min(64, $item->getCount())),
			];
		}
		return JavaNbt::lst(JavaNbt::T_COMPOUND, $items);
	}

	/**
	 * N 个 4..8bit 索引 → 小端 long 数组(entry 不跨 long);count 必须与 $indices 实际长度一致
	 */
	private static function packIndices(string $indices, int $bits, int $count = 4096) : string{
		$per = intdiv(64, $bits);
		$longCount = (int)ceil($count / $per);
		$out = (new JavaBinaryStream());
		$out->writeVarInt($longCount);
		for($i = 0; $i < $longCount; ++$i){
			$v = 0;
			for($j = 0; $j < $per; ++$j){
				$idx = $i * $per + $j;
				if($idx >= $count){
					break;
				}
				$v |= ord($indices[$idx]) << ($bits * $j);
			}
			//Java DataOutputStream 写 64 位大端;客户端按 high word -> low word 读
			$out->put(pack("NN", ($v >> 32) & 0xFFFFFFFF, $v & 0xFFFFFFFF));
		}
		return $out->getBuffer();
	}

	/**
	 * 每列最高非空气方块的 y+1,8bit 打包(高 128 → ceil(log2(129))=8),小端 long 数组
	 * @return int[] 32 个 long
	 */
	private static function computeHeightmap(string $blocks) : array{
		$bits = 8;
		$per = intdiv(64, $bits); //8 列/long
		$longCount = (int)ceil(256 / $per); //32
		$heights = [];
		for($z = 0; $z < 16; ++$z){ //Java heightmap 列序:z 外 x 内
			for($x = 0; $x < 16; ++$x){
				$top = 0;
				$base = ($x << 11) | ($z << 7);
				for($y = 127; $y >= 0; --$y){
					if(ord($blocks[$base | $y]) !== 0){
						$top = $y + 1;
						break;
					}
				}
				$heights[] = $top;
			}
		}
		$longs = [];
		for($i = 0; $i < $longCount; ++$i){
			$v = 0;
			for($j = 0; $j < $per; ++$j){
				$idx = $i * $per + $j;
				if($idx >= 256){
					break;
				}
				$v |= $heights[$idx] << ($bits * $j);
			}
			$longs[] = $v;
		}
		return $longs;
	}

	/**
	 * BitSet:VarInt long 数量 + long 数组
	 */
	private static function writeBitSet(JavaBinaryStream $stream, int $bits){
		if($bits === 0){
			$stream->writeVarInt(0);
			return;
		}
		$stream->writeVarInt(1);
		$stream->writeLong($bits);
	}

	/**
	 * 邻居查询闭包:连接类方块(栅栏/玻璃板/轨道/红石线…)计算 Java 状态时用。
	 * 本区块内直接查数组;跨区块走 Level(仅已加载区块,未加载视为 null)。
	 *
	 * @return callable function(int dx, int dy, int dz) : ?array{int,int} PE (id,meta)
	 */
	private static function makeNeighborLookup(FullChunk $chunk, int $chunkX, int $chunkZ) : ?callable{
		$blocks = $chunk->getBlockIdArray();
		$meta = $chunk->getBlockDataArray();
		$level = null;
		try{
			$level = $chunk->getLevel();
		}catch(\Throwable $e){
		}
		return function(int $dx, int $dy, int $dz) use ($blocks, $meta, $chunkX, $chunkZ, $level) : ?array{
			$nx = $dx;
			$nz = $dz;
			$ny = $dy;
			//本区块内:直接索引
			if($nx >= 0 and $nx <= 15 and $nz >= 0 and $nz <= 15 and $ny >= 0 and $ny <= 127){
				$gi = ($nx << 11) | ($nz << 7) | $ny;
				$id = ord($blocks[$gi]);
				$m = ($id === 0) ? 0 : ((ord($meta[$gi >> 1]) >> (($gi & 1) << 2)) & 0xf);
				return [$id, $m];
			}
			//y 越界:无邻居
			if($ny < 0 or $ny > 127){
				return null;
			}
			//跨区块
			if($level === null){
				return null;
			}
			$wx = ($chunkX << 4) + $nx;
			$wz = ($chunkZ << 4) + $nz;
			$ncx = $wx >> 4;
			$ncz = $wz >> 4;
			if(!$level->isChunkLoaded($ncx, $ncz)){
				return null; //未加载不触发生成
			}
			return [$level->getBlockIdAt($wx, $ny, $wz), $level->getBlockDataAt($wx, $ny, $wz)];
		};
	}
}
