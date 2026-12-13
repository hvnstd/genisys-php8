<?php
/*
 * Tick 热点微基准(桩环境,不启动服务端)。
 * 测两件事:
 *  1. AI 扫描:全量 getEntities() + NETWORK_ID 谓词 vs Level NETWORK_ID 索引子集 + 同谓词
 *     (模拟 2000 实体世界,僵尸占 5%,13 个 AI 任务各扫一遍的量级)
 *  2. Level::getBlock 的 floor() Vector3 分配 vs 内联 (int)floor
 * 无法离线测的:真实 tick 耗时(实体物理/区块/网络)、真线程 AsyncPool、
 * JavaSession tick——需真机 /ms 与 timings 对比。
 * 用法: php tools-port/bench-tick.php
 */

function bench($name, $iters, callable $fn){
	$fn(); //warmup
	$t = microtime(true);
	for($i = 0; $i < $iters; ++$i){
		$fn();
	}
	$ms = (microtime(true) - $t) * 1000;
	printf("%-46s %8.2f ms  (%d iters)\n", $name, $ms, $iters);
	return $ms;
}

// ---- 1. AI 扫描 ----
class BenchEntity{
	const NETWORK_ID = -1;
	public $id;
	public function __construct($id){ $this->id = $id; }
}
class BenchZombie extends BenchEntity{ const NETWORK_ID = 32; }
class BenchCow extends BenchEntity{ const NETWORK_ID = 11; }
class BenchItem extends BenchEntity{ const NETWORK_ID = 64; }
class BenchArrow extends BenchEntity{ const NETWORK_ID = 80; }

$entities = [];
$byNetworkId = [];
$id = 0;
$mix = [[BenchZombie::class, 100], [BenchCow::class, 200], [BenchItem::class, 1200], [BenchArrow::class, 500]];
foreach($mix as [$class, $n]){
	for($i = 0; $i < $n; ++$i){
		$e = new $class(++$id);
		$entities[$id] = $e;
		$byNetworkId[$e::NETWORK_ID][$id] = $e;
	}
}
echo "entities: " . count($entities) . " (zombie 100 / cow 200 / item 1200 / arrow 500)\n";

$old = bench("AI scan full getEntities + predicate", 2000, function() use ($entities){
	$found = 0;
	foreach($entities as $zo){
		if($zo::NETWORK_ID == BenchZombie::NETWORK_ID){
			++$found;
		}
	}
	return $found;
});
$new = bench("AI scan NETWORK_ID index subset + predicate", 2000, function() use ($byNetworkId){
	$found = 0;
	foreach($byNetworkId[BenchZombie::NETWORK_ID] as $zo){
		if($zo::NETWORK_ID == BenchZombie::NETWORK_ID){
			++$found;
		}
	}
	return $found;
});
printf("  -> index scan %.1fx faster in this mix\n", $old / max($new, 0.001));

// 多类合并(CowAI 式 7 个 NETWORK_ID)
$old2 = bench("AI scan full, 7-id predicate (CowAI-like)", 2000, function() use ($entities){
	$found = 0;
	foreach($entities as $zo){
		$nid = $zo::NETWORK_ID;
		if($nid == 11 or $nid == 16 or $nid == 12 or $nid == 13 or $nid == 22 or $nid == 14 or $nid == 15){
			++$found;
		}
	}
	return $found;
});
$new2 = bench("AI scan index merge 7 buckets + predicate", 2000, function() use ($byNetworkId){
	$out = [];
	foreach([11, 16, 12, 13, 22, 14, 15] as $nid){
		if(isset($byNetworkId[$nid])){
			$out += $byNetworkId[$nid];
		}
	}
	$found = 0;
	foreach($out as $zo){
		++$found;
	}
	return $found;
});
printf("  -> index merge %.1fx faster in this mix\n", $old2 / max($new2, 0.001));

// ---- 2. getBlock floor 分配 ----
class BenchVector3{
	public $x, $y, $z;
	public function __construct($x, $y, $z){ $this->x = $x; $this->y = $y; $this->z = $z; }
	public function floor(){
		return new BenchVector3((int) floor($this->x), (int) floor($this->y), (int) floor($this->z));
	}
}
$pos = new BenchVector3(123.7, 64.2, -45.9);
$old3 = bench("getBlock pos->floor() allocation", 200000, function() use ($pos){
	$p = $pos->floor();
	return $p->x + $p->y + $p->z;
});
$new3 = bench("getBlock inline (int)floor", 200000, function() use ($pos){
	$x = (int) floor($pos->x);
	$y = (int) floor($pos->y);
	$z = (int) floor($pos->z);
	return $x + $y + $z;
});
printf("  -> inline floor %.1fx faster\n", $old3 / max($new3, 0.001));

echo "note: real tick time / timings / JavaSession tick need a live server (/ms) to compare.\n";
