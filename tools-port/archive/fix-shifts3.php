<?php
//修复 fix-shifts 转义 bug 产生的全部坏形态(确定性字面替换)
$vars = [
	'this->x', 'this->z',
	'pos->x', 'pos->z',
	'v->x', 'v->z',
	'b->x', 'b->z',
	'sound->x', 'sound->z',
	'particle->x', 'particle->z',
	'newPos->x', 'newPos->z',
	'target->x', 'target->z',
	'block->x', 'block->z',
	'x', 'z',
	'source->getX()', 'source->getZ()',
	'tile->getX()', 'tile->getZ()',
	'spawn->getX()', 'spawn->getZ()',
];
$files = [
	"src/pocketmine/Player.php",
	"src/pocketmine/level/Level.php",
	"src/pocketmine/entity/Entity.php",
	"src/pocketmine/level/format/generic/BaseFullChunk.php",
];
foreach($files as $path){
	$src = file_get_contents($path);
	$n = 0;
	foreach($vars as $v){
		$good = '((int) $' . $v . ' >> 4)';
		//坏形态 1:((int) V >> 4) >> 4
		$src = str_replace('((int) ' . $v . ' >> 4) >> 4', $good, $src, $c1);
		//坏形态 2:(int) ((int) V >> 4) >> 4
		$src = str_replace('(int) ((int) ' . $v . ' >> 4) >> 4', $good, $src, $c2);
		//坏形态 3:(int) V >> 4) >> 4
		$src = str_replace('(int) ' . $v . ' >> 4) >> 4', $good, $src, $c3);
		//坏形态 4:(int) ((int) V >> 4)(前缀残留,不含 >> 4)
		$src = str_replace('(int) ((int) $' . $v . ' >> 4)', $good, $src, $c4);
		$n += $c1 + $c2 + $c3 + $c4;
	}
	file_put_contents($path, $src);
	echo "$path: $n\n";
}
