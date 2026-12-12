<?php
// 把浮点坐标的位运算统一显式 (int) 化(已含 (int) 的不重复处理)
$files = [
	"src/pocketmine/Player.php",
	"src/pocketmine/level/Level.php",
	"src/pocketmine/entity/Entity.php",
	"src/pocketmine/level/format/generic/BaseFullChunk.php",
];
$targets = [
	'$this->x >> 4', '$this->z >> 4',
	'$pos->x >> 4', '$pos->z >> 4',
	'$v->x >> 4', '$v->z >> 4',
	'$b->x >> 4', '$b->z >> 4',
	'$sound->x >> 4', '$sound->z >> 4',
	'$particle->x >> 4', '$particle->z >> 4',
	'$newPos->x >> 4', '$newPos->z >> 4',
	'$target->x >> 4', '$target->z >> 4',
	'$block->x >> 4', '$block->z >> 4',
	'$x >> 4', '$z >> 4',
	'$source->getX() >> 4', '$source->getZ() >> 4',
	'$tile->getX() >> 4', '$tile->getZ() >> 4',
	'$spawn->getX() >> 4', '$spawn->getZ() >> 4',
];
foreach($files as $path){
	$src = file_get_contents($path);
	$n = 0;
	foreach($targets as $t){
		$rep = '((int) ' . str_replace('$', '\$', $t) . ') >> 4';
		$src = str_replace($t, $rep, $src, $c);
		$n += $c;
	}
	//清理双重转换(之前手工修过 (int) $this->x >> 4 的会变成 ((int) ((int) ...
	$src = str_replace('((int) ((int)', '((int)', $src);
	file_put_contents($path, $src);
	echo "$path: $n\n";
}
