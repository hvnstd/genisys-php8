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

	/** 快照格式版本:字段增删时递增,指纹随之变化,旧缓存自然失效 */
	const SNAPSHOT_VERSION = 1;

	/**
	 * 序列化完整 map_chunk(0x21) 包体(同步路径,API 不变)
	 * 注意:坐标必须用调用方循环里的真实区块坐标(chunk 对象的 getX/getZ 可能未初始化)
	 */
	public static function serialize(FullChunk $chunk, int $chunkX, int $chunkZ) : string{
		return self::serializeSnapshot(self::extractSnapshot($chunk, $chunkX, $chunkZ));
	}

	/**
	 * 同步缓存路径:快照 → 指纹 → 查 JavaChunkCache,未命中现算并回填。
	 * $worldId 用 Level::getId() 转字符串即可(缓存仅运行时存在,不落盘)。
	 * 返回的是帧前包体(sendPacket(0x21, $bytes) 的 $bytes),与 serialize() 相同。
	 */
	public static function serializeCached(FullChunk $chunk, string $worldId, int $chunkX, int $chunkZ) : string{
		$snapshot = self::extractSnapshot($chunk, $chunkX, $chunkZ);
		$key = JavaChunkCache::keyFor($worldId, $chunkX, $chunkZ);
		$fingerprint = self::fingerprint($snapshot);
		$hit = JavaChunkCache::get($key, $fingerprint);
		if($hit !== null){
			return $hit;
		}
		$bytes = self::serializeSnapshot($snapshot);
		JavaChunkCache::put($key, $fingerprint, $bytes);
		return $bytes;
	}

	/**
	 * 主线程廉价快照:只做字符串拷贝级提取(blocks/meta 原始串、biome 64 字节、
	 * tile 纯数据、邻居区块边缘条带),重活(状态翻译/palette/光照/NBT)留给
	 * serializeSnapshot(),可在 worker 线程执行。快照全是标量/字符串/纯数组,
	 * serialize() 后可安全塞进 AsyncTask 的 ThreadSafe 属性。
	 *
	 * 邻居条带:连接类方块在区块边缘要看邻居格子,旧实现跨区块走 Level 查询;
	 * 快照把 4 条边平面 + 4 条角柱预先切出来(未加载邻居为 null,与旧语义一致:
	 * 未加载不触发生成、邻居视为不存在)。
	 *
	 * @return array 快照(字段见 serializeSnapshot 的读取处)
	 */
	public static function extractSnapshot(FullChunk $chunk, int $chunkX, int $chunkZ) : array{
		//排查开关:GENISYS_NO_BIOME=1 关闭 biome 翻译(全 plains);开关状态进快照,
		//保证指纹与实际输出一致,切换开关后旧缓存自动失效
		$biome64 = getenv("GENISYS_NO_BIOME") === "1"
			? array_fill(0, 64, JavaCodec::biomeIndexOfPe(1))
			: self::computeBiomePalette($chunk);
		//codec 索引远小于 256,pack 的 C 格式取低字节,与逐个 chr($idx & 0xFF) 等价
		$biomePacked = pack("C*", ...$biome64);
		return [
			"v" => self::SNAPSHOT_VERSION,
			"x" => $chunkX,
			"z" => $chunkZ,
			"blocks" => $chunk->getBlockIdArray(),
			"meta" => $chunk->getBlockDataArray(),
			"biome" => $biomePacked,
			//排查开关:GENISYS_NO_LIGHT=1 关闭光照计算(全亮 fallback)
			"noLight" => getenv("GENISYS_NO_LIGHT") === "1",
			"tiles" => self::extractTiles($chunk),
			"borders" => self::extractBorders($chunk, $chunkX, $chunkZ),
		];
	}

	/**
	 * 快照内容指纹:xxh128(PHP 8.1+ 的 hash 扩展 C 实现) over 全部影响输出的字段。
	 * 内容变 → 指纹变 → 缓存自动失效,不依赖任何事件钩子。
	 * 128 位足够把碰撞压到可忽略(碰撞后果也只是发一份旧区块,下次内容再变即自愈)。
	 */
	public static function fingerprint(array $snapshot) : string{
		$tiles = serialize($snapshot["tiles"] ?? []);
		$borders = serialize($snapshot["borders"] ?? []);
		//增量喂入与旧拼接完全相同的字节流(指纹值不变),避免先把 blocks+meta 等
		//~50KB 内容拼成一整串再哈希的额外拷贝
		$ctx = hash_init("xxh128");
		hash_update($ctx, ($snapshot["v"] ?? 0) . "\x00" . ($snapshot["x"] ?? 0) . "\x00" . ($snapshot["z"] ?? 0) . "\x00"
			. (!empty($snapshot["noLight"]) ? "1" : "0") . "\x00"
			. strlen($snapshot["blocks"]) . "\x00");
		hash_update($ctx, $snapshot["blocks"]);
		hash_update($ctx, strlen($snapshot["meta"]) . "\x00");
		hash_update($ctx, $snapshot["meta"]);
		hash_update($ctx, ($snapshot["biome"] ?? "") . "\x00" . strlen($tiles) . "\x00");
		hash_update($ctx, $tiles);
		hash_update($ctx, strlen($borders) . "\x00");
		hash_update($ctx, $borders);
		return hash_final($ctx);
	}

	/**
	 * 纯快照序列化:不碰 FullChunk/Level/Server,可在 AsyncTask worker 里跑
	 * (前提:JavaBlockMap 已 init,见 JavaChunkSerializeTask 的处理)。
	 * 输出与旧 serialize() 逐字节一致(同一套 section/light/block-entity 逻辑)。
	 */
	public static function serializeSnapshot(array $snapshot) : string{
		$chunkX = (int)$snapshot["x"];
		$chunkZ = (int)$snapshot["z"];
		$blocks = $snapshot["blocks"];
		$meta = $snapshot["meta"];

		$stream = new JavaBinaryStream();
		$stream->writeInt($chunkX);
		$stream->writeInt($chunkZ);

		$heightmap = self::computeHeightmap($blocks);
		$stream->put(JavaNbt::writeRoot([
			"MOTION_BLOCKING" => JavaNbt::longArray($heightmap),
			"WORLD_SURFACE" => JavaNbt::longArray($heightmap),
		]));

		//邻居闭包以相对偏移(-1..1)被 JavaBlockMap 调用,基准坐标由 serializeSections
		//逐方块写入 $neighborOrigin(引用共享),闭包据此换算区块内绝对坐标
		$neighborOrigin = [0, 0, 0];
		$neighborAt = self::makeNeighborLookup($snapshot, $neighborOrigin);
		$biome64 = array_values(unpack("C*", $snapshot["biome"]));
		//biome 容器全 section 相同(PE 列 biome 全高一致),只算一次供 8 段复用
		$data = self::serializeSections($blocks, $meta, $neighborAt, $neighborOrigin, self::packBiomeSection($biome64));
		$stream->writeVarInt(strlen($data));
		$stream->put($data);

		//block entities(箱子/熔炉/刷怪笼/牌子/酿造台/头颅),1.19.2 chunkBlockEntity 格式
		$ents = self::serializeBlockEntities($snapshot["tiles"], $chunkX, $chunkZ);
		$stream->writeVarInt(count($ents));
		foreach($ents as $ent){
			$stream->put($ent);
		}

		//light:1.19.2 的 light 段数是 sections + 2(下方预留段 + 各 section + 顶部预留段),
		//即 8 + 2 = 10 段。mask 长度必须与段数一致,否则原版客户端整包解析错位、
		//区块被丢弃,表现为永远卡在"加载地形"界面。
		//McRegion 存档不保存光照(运行时重算),PE 数组长度不对时 fallback:sky 全亮 / block 空。
		//McRegion 存档不保存光照 → 近似计算:skyLight 列遮挡扫描,blockLight 发光方块 BFS 泛光
		//排查开关 GENISYS_NO_LIGHT 在 extractSnapshot 时已捕获进快照
		if(!empty($snapshot["noLight"])){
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
		//codec 注册顺序中 0 是 ocean、plains 是 1,必须查表不能写死 0
		$entry->writeVarInt(JavaCodec::biomeIndexOfPe(1)); //single biome palette value:plains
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
	private static function serializeSections(string $blocks, string $meta, ?callable $neighborAt, array &$neighborOrigin, string $biomeSection) : string{
		$out = "";
		$airState = JavaBlockMap::toJava(0, 0); //空气占区块大头,状态 id 只查一次
		for($s = 0; $s < self::SECTIONS; ++$s){
			$palette = [];
			$indices = array_fill(0, 4096, 0); //int 数组:palette 索引可达 255+,单字节 chr() 会回绕;预分配免 append 扩容
			$pos = 0;
			$blockCount = 0;

			//遍历顺序必须按 Java 约定 y,z,x(与 PE 的 x,z,y 存储序不同,读用 PE 索引)
			for($y = 0; $y < 16; ++$y){
				for($z = 0; $z < 16; ++$z){
					for($x = 0; $x < 16; ++$x){
						$gi = ($x << 11) | ($z << 7) | ($s << 4) | $y;
						$id = ord($blocks[$gi]);
						if($id === 0){
							$state = $airState;
						}else{
							$m = (ord($meta[$gi >> 1]) >> (($gi & 1) << 2)) & 0xf;
							//绑定本方块的区块内坐标,邻居闭包的相对偏移以此为基准
							$neighborOrigin[0] = $x; $neighborOrigin[1] = ($s << 4) | $y; $neighborOrigin[2] = $z; //原地改元素免逐格新建数组
							$state = JavaBlockMap::toJava($id, $m, $neighborAt);
							++$blockCount;
						}
						if(!isset($palette[$state])){
							$palette[$state] = count($palette);
						}
						$indices[$pos++] = $palette[$state];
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
			}elseif($paletteCount > 256){
				//indirect palette 上限 8bit/256 项;超出切 direct palette:
				//bits=15、无 palette 数组,storage 里直接存全局 state id
				$entry->writeUByte(15);
				//packIndices 带映射表直接把 palette 索引换成全局 state id,免建 4096 项中间数组
				$entry->put(self::packIndices($indices, 15, 4096, array_keys($palette)));
			}else{
				$bits = 4;
				while((1 << $bits) < $paletteCount){
					$bits += 1; //4..8(paletteCount <= 256)
				}
				$entry->writeUByte($bits);
				$entry->writeVarInt($paletteCount);
				foreach(array_keys($palette) as $stateId){
					$entry->writeVarInt($stateId);
				}
				$entry->put(self::packIndices($indices, $bits));
			}
			//biome 容器(每 section 64 项,PE 列 biome 全高一致)
			$entry->put($biomeSection);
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
		//codec 索引总数远小于 256 且此处只写单值,无 palette 回绕问题。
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
		//打包成单 int(emit | opaque<<4)直查,免逐格闭包返回数组
		$lpFor = function(int $id) use (&$lp) : int{
			if(!isset($lp[$id])){
				$props = JavaBlockMap::peLightProps($id);
				$lp[$id] = $props[0] | ($props[1] << 4);
			}
			return $lp[$id];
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
					if(($props & 0xF) > 0){
						$block[$idx] = chr($props & 0xF);
						$queue[] = $idx;
					}
					if($props >= 16){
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
				if($lpFor(ord($blocks[$nb])) >= 16){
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
			//按相邻 x 对(偶格低半字节、奇格高半字节)一次写整字节:迭代减半,
			//且不再逐格读回目标字节做掩码合并;sky/block 中存的本就是 0-15 的字节值
			for($y = 0; $y < 16; ++$y){
				for($z = 0; $z < 16; ++$z){
					$rowBase = ($z << 7) | ($s << 4) | $y;
					$outBase = ($y << 7) | ($z << 3);
					for($x = 0; $x < 16; $x += 2){
						$si = ($x << 11) | $rowBase; //奇格 si+2048(x+1 的列)
						$skySec[$outBase | ($x >> 1)] = chr(ord($sky[$si]) | (ord($sky[$si + 2048]) << 4));
						$bv = ord($block[$si]) | (ord($block[$si + 2048]) << 4);
						if($bv !== 0){
							$blockNonZero = true;
							$blockSec[$outBase | ($x >> 1)] = chr($bv);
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
	 * PE tile 名 => [1.19.2 block_entity_type 注册表 id, NBT id 字符串]
	 * 注册表 id 是原版静态注册顺序(protocol.json 无此表;按 yarn 1.19.2
	 * BlockEntityType 字段序核对:furnace=0, chest=1, sign=7, mob_spawner=8,
	 * brewing_stand=10, skull=14)。不在表内的 tile 一律跳过,绝不写猜测的 id。
	 */
	const TILE_TYPES = [
		"Chest" => [1, "minecraft:chest"],
		"Furnace" => [0, "minecraft:furnace"],
		"BrewingStand" => [10, "minecraft:brewing_stand"],
		"MobSpawner" => [8, "minecraft:mob_spawner"],
		"Sign" => [7, "minecraft:sign"],
		"Skull" => [14, "minecraft:skull"],
	];

	/**
	 * 主线程把 tile 对象提取成纯数据(快照用):容器只记 [slot,id,damage,count],
	 * 牌子只记原始文本行;Java 名字翻译与 NBT 组装留给 worker。
	 * getRealInventory 抛错/为 null 的容器 tile 记 items=null,序列化时整条跳过
	 * (与旧 inventoryNbt 返回 null 时 continue 的语义一致)。
	 * @return array[] 每项 [name,x,y,z,items,text]
	 */
	private static function extractTiles(FullChunk $chunk) : array{
		$out = [];
		foreach($chunk->getTiles() as $tile){
			$name = $tile->getName();
			if(!isset(self::TILE_TYPES[$name])){
				continue; //未知/未支持 tile 不进快照
			}
			$entry = [
				"name" => $name,
				"x" => (int)$tile->x,
				"y" => (int)$tile->y,
				"z" => (int)$tile->z,
				"items" => null,
				"text" => null,
			];
			if($name === "Chest" or $name === "Furnace" or $name === "BrewingStand"){
				try{
					$inv = $tile->getRealInventory();
				}catch(\Throwable $e){
					$inv = null;
				}
				if($inv !== null){
					$items = [];
					foreach($inv->getContents() as $slot => $item){
						if($item === null or $item->getCount() <= 0){
							continue;
						}
						$items[] = [(int)$slot, $item->getId(), $item->getDamage(), $item->getCount()];
					}
					$entry["items"] = $items;
				}
			}elseif($name === "Sign"){
				$text = $tile->getText();
				$entry["text"] = is_array($text) ? array_values($text) : [];
			}
			$out[] = $entry;
		}
		return $out;
	}

	/**
	 * 快照 tile 纯数据 → 1.19.2 chunkBlockEntity 元素数组(protocol.json 定义):
	 * packedXZ(byte,高半字节=区块内 x,低半字节=z) + y(i16)
	 * + type(VarInt 注册表 id) + optionalNbt(bool + root compound)
	 * @return string[]
	 */
	private static function serializeBlockEntities(array $tiles, int $chunkX, int $chunkZ) : array{
		$out = [];
		foreach($tiles as $tile){
			$name = $tile["name"];
			if(!isset(self::TILE_TYPES[$name])){
				continue; //未知/未支持 tile 安全跳过,不写坏格式
			}
			list($typeId, $nbtId) = self::TILE_TYPES[$name];
			$x = (int)$tile["x"];
			$y = (int)$tile["y"];
			$z = (int)$tile["z"];
			$localX = $x - ($chunkX << 4);
			$localZ = $z - ($chunkZ << 4);
			if($localX < 0 or $localX > 15 or $localZ < 0 or $localZ > 15 or $y < 0 or $y > 127){
				continue; //坐标不属于本区块(残留 tile),packedXZ 无法表达
			}
			$base = ["id" => JavaNbt::str($nbtId), "x" => JavaNbt::i($x), "y" => JavaNbt::i($y), "z" => JavaNbt::i($z)];
			switch($name){
				case "Chest":
					$items = self::inventoryNbt($tile["items"], 27);
					if($items === null){
						continue 2;
					}
					$base["Items"] = $items;
					break;
				case "Furnace":
					$items = self::inventoryNbt($tile["items"], 3);
					if($items === null){
						continue 2;
					}
					$base["Items"] = $items;
					break;
				case "BrewingStand":
					$items = self::inventoryNbt($tile["items"], 5);
					if($items === null){
						continue 2;
					}
					$base["Items"] = $items;
					break;
				case "Sign":
					$text = $tile["text"];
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
				default:
					//MobSpawner/Skull:只有 id+坐标,无附加数据
					break;
			}
			$entry = new JavaBinaryStream();
			$entry->writeUByte(($localX << 4) | $localZ); //packedXZ
			$entry->writeShort($y);
			$entry->writeVarInt($typeId);
			$entry->writeBool(true); //optionalNbt present
			$entry->put(JavaNbt::writeRoot($base));
			$out[] = $entry->getBuffer();
		}
		return $out;
	}

	/**
	 * 快照容器物品([slot,id,damage,count] 列表)→ Java Items NBT(list of compound);
	 * 超容量/空物品/无 Java 对应名跳过。$rawItems 为 null(提取时容器不可用)返回 null,
	 * 调用方整条 tile 跳过,与旧行为一致。
	 * @return array|null JavaNbt list 值
	 */
	private static function inventoryNbt(?array $rawItems, int $maxSlots) : ?array{
		if($rawItems === null){
			return null;
		}
		$items = [];
		foreach($rawItems as $raw){
			list($slot, $id, $damage, $count) = $raw;
			$slot = (int)$slot;
			if($slot >= $maxSlots or $count <= 0){
				continue;
			}
			$javaName = JavaBlockMap::peItemName((int)$id, (int)$damage);
			if($javaName === null or JavaBlockMap::blockItemId($javaName) === null){
				continue;
			}
			$items[] = [
				"Slot" => JavaNbt::b($slot),
				"id" => JavaNbt::str("minecraft:" . $javaName),
				"Count" => JavaNbt::b(min(64, (int)$count)),
			];
		}
		return JavaNbt::lst(JavaNbt::T_COMPOUND, $items);
	}

	/**
	 * N 个 $bits 位索引 → 小端 long 数组(entry 不跨 long);count 必须与 $indices 实际长度一致
	 * @param int[] $indices palette 索引(4..8bit)或 direct palette 的全局 state id(15bit)
	 */
	private static function packIndices(array $indices, int $bits, int $count = 4096, ?array $map = null) : string{
		$per = intdiv(64, $bits);
		$longCount = (int)ceil($count / $per);
		$head = new JavaBinaryStream();
		$head->writeVarInt($longCount);
		$parts = [$head->getBuffer()];
		for($i = 0; $i < $longCount; ++$i){
			$v = 0;
			for($j = 0; $j < $per; ++$j){
				$idx = $i * $per + $j;
				if($idx >= $count){
					break;
				}
				$v |= ($map === null ? $indices[$idx] : $map[$indices[$idx]]) << ($bits * $j);
			}
			//Java DataOutputStream 写 64 位大端;客户端按 high word -> low word 读
			$parts[] = pack("NN", ($v >> 32) & 0xFFFFFFFF, $v & 0xFFFFFFFF);
		}
		return implode("", $parts); //一次拼装,免逐 long 往增长中的字符串追加拷贝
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
	 * 主线程提取邻居区块边缘条带(快照用):4 条边平面 + 4 条角柱。
	 * 只读已加载邻居(isChunkLoaded 守卫在前,getChunk 不会触发磁盘读/生成);
	 * 未加载记 null,邻居查询返回 null,与旧跨区块语义一致。
	 * 条带布局(blocks 串 / meta 串):
	 * - w/e:邻居 x=15 / x=0 平面,索引 (z<<7)|y,长 2048/1024
	 * - n/s:邻居 z=15 / z=0 平面按 x 拼接,索引 (x<<7)|y,长 2048/1024
	 * - nw/ne/sw/se:对角邻居的单列,索引 y,长 128/64
	 * @return array dir => [blocksStrip, metaStrip]|null
	 */
	private static function extractBorders(FullChunk $chunk, int $chunkX, int $chunkZ) : array{
		$borders = ["w" => null, "e" => null, "n" => null, "s" => null,
			"nw" => null, "ne" => null, "sw" => null, "se" => null];
		$level = null;
		try{
			$level = $chunk->getLevel();
		}catch(\Throwable $e){
		}
		if($level === null){
			return $borders;
		}
		//dir => [邻居区块偏移 dx,dz, 条带类型]
		$defs = [
			"w" => [-1, 0, "planeX15"], "e" => [1, 0, "planeX0"],
			"n" => [0, -1, "planeZ15"], "s" => [0, 1, "planeZ0"],
			"nw" => [-1, -1, "col", 15, 15], "ne" => [1, -1, "col", 0, 15],
			"sw" => [-1, 1, "col", 15, 0], "se" => [1, 1, "col", 0, 0],
		];
		foreach($defs as $dir => $def){
			list($dcx, $dcz, $kind) = $def;
			$ncx = $chunkX + $dcx;
			$ncz = $chunkZ + $dcz;
			if(!$level->isChunkLoaded($ncx, $ncz)){
				continue; //未加载不触发生成/读盘
			}
			$neighbor = $level->getChunk($ncx, $ncz);
			if($neighbor === null){
				continue;
			}
			$nb = $neighbor->getBlockIdArray();
			$nm = $neighbor->getBlockDataArray();
			if(!is_string($nb) or strlen($nb) !== 32768 or !is_string($nm) or strlen($nm) !== 16384){
				continue; //数据形态异常:宁可当无邻居,不切坏条带
			}
			switch($kind){
				case "planeX15": //x 平面在 PE 存储中连续
					$borders[$dir] = [substr($nb, 15 << 11, 2048), substr($nm, 15 << 10, 1024)];
					break;
				case "planeX0":
					$borders[$dir] = [substr($nb, 0, 2048), substr($nm, 0, 1024)];
					break;
				case "planeZ15":
				case "planeZ0":
					$z = ($kind === "planeZ15") ? 15 : 0;
					$stripB = "";
					$stripM = "";
					for($x = 0; $x < 16; ++$x){
						$base = ($x << 11) | ($z << 7);
						$stripB .= substr($nb, $base, 128);
						$stripM .= substr($nm, $base >> 1, 64);
					}
					$borders[$dir] = [$stripB, $stripM];
					break;
				default: //"col" 单列,列坐标在 def[3]/def[4]
					$base = ($def[3] << 11) | ($def[4] << 7);
					$borders[$dir] = [substr($nb, $base, 128), substr($nm, $base >> 1, 64)];
					break;
			}
		}
		return $borders;
	}

	/**
	 * 邻居查询闭包(快照版):连接类方块(栅栏/玻璃板/轨道/红石线…)计算 Java 状态时用。
	 * JavaBlockMap 传的是相对本方块的偏移(-1..1),$origin(引用)由
	 * serializeSections 逐方块写入当前方块的区块内坐标 [x,y,z],闭包相加换算。
	 * 本区块内直接查快照数组;越界查快照里的邻居条带(未加载邻居为 null)。
	 *
	 * @param int[] $origin 当前方块区块内坐标,调用方逐方块更新
	 * @return callable function(int dx, int dy, int dz) : ?array{int,int} PE (id,meta)
	 */
	private static function makeNeighborLookup(array $snapshot, array &$origin) : ?callable{
		$blocks = $snapshot["blocks"];
		$meta = $snapshot["meta"];
		$borders = $snapshot["borders"] ?? [];
		return function(int $dx, int $dy, int $dz) use ($blocks, $meta, $borders, &$origin) : ?array{
			$nx = $origin[0] + $dx;
			$ny = $origin[1] + $dy;
			$nz = $origin[2] + $dz;
			if($ny < 0 or $ny > 127){
				return null; //y 越界:无邻居
			}
			//本区块内:直接索引
			if($nx >= 0 and $nx <= 15 and $nz >= 0 and $nz <= 15){
				$gi = ($nx << 11) | ($nz << 7) | $ny;
				$id = ord($blocks[$gi]);
				$m = ($id === 0) ? 0 : ((ord($meta[$gi >> 1]) >> (($gi & 1) << 2)) & 0xf);
				return [$id, $m];
			}
			//跨区块:按越界方向选条带与条带内索引(布局见 extractBorders)
			if($nx < 0 and $nz < 0){
				$strip = $borders["nw"] ?? null;
				$idx = $ny;
			}elseif($nx > 15 and $nz < 0){
				$strip = $borders["ne"] ?? null;
				$idx = $ny;
			}elseif($nx < 0 and $nz > 15){
				$strip = $borders["sw"] ?? null;
				$idx = $ny;
			}elseif($nx > 15 and $nz > 15){
				$strip = $borders["se"] ?? null;
				$idx = $ny;
			}elseif($nx < 0){
				$strip = $borders["w"] ?? null;
				$idx = ($nz << 7) | $ny;
			}elseif($nx > 15){
				$strip = $borders["e"] ?? null;
				$idx = ($nz << 7) | $ny;
			}elseif($nz < 0){
				$strip = $borders["n"] ?? null;
				$idx = ($nx << 7) | $ny;
			}else{ //$nz > 15
				$strip = $borders["s"] ?? null;
				$idx = ($nx << 7) | $ny;
			}
			if($strip === null){
				return null; //邻居未加载:与旧语义一致,不触发生成
			}
			$id = ord($strip[0][$idx]);
			$m = ($id === 0) ? 0 : ((ord($strip[1][$idx >> 1]) >> (($idx & 1) << 2)) & 0xf);
			return [$id, $m];
		};
	}

}
