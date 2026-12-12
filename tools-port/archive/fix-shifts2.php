<?php
//统一标准化:((int) X) >> 4 与被破坏的 (int) X) >> 4 形态 → ((int) X >> 4)
$targets = [
	'$this->x', '$this->z',
	'$pos->x', '$pos->z',
	'$v->x', '$v->z',
	'$b->x', '$b->z',
	'$sound->x', '$sound->z',
	'$particle->x', '$particle->z',
	'$newPos->x', '$newPos->z',
	'$target->x', '$target->z',
	'$block->x', '$block->z',
	'$x', '$z',
	'$source->getX()', '$source->getZ()',
	'$tile->getX()', '$tile->getZ()',
	'$spawn->getX()', '$spawn->getZ()',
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
	foreach($targets as $t){
		$src = str_replace('((int) ' . $t . ') >> 4', '((int) ' . $t . ' >> 4)', $src, $c1);
		$n += $c1;
	}
	//残留的坏形态:手工 (int) 前缀 + 被吃掉左括号的 (int) X) >> 4
	foreach($targets as $t){
		$src = str_replace('(int) ' . $t . ') >> 4', '((int) ' . $t . ' >> 4)', $src, $c2);
		$n += $c2;
	}
	file_put_contents($path, $src);
	echo "$path: $n\n";
}
