<?php
// 保留字类名处理:Object → GeneratorObject、Void → VoidGenerator(文件同步改名)
$root = 'zts85/src/pocketmine/';

// 1) Void 类定义改名 + 文件改名
$p = $root . 'level/generator/Void.php';
$s = file_get_contents($p);
$s2 = preg_replace('/\bclass Void\b/', 'class VoidGenerator', $s, 1, $n1);
if ($n1 !== 1) { fwrite(STDERR, "Void class not found\n"); exit(1); }
file_put_contents($p, $s2);
rename($p, $root . 'level/generator/VoidGenerator.php');
echo "Void.php -> VoidGenerator.php\n";

// 2) Server.php 引用同步
$p = $root . 'Server.php';
$s = file_get_contents($p);
$s2 = str_replace(
	['use pocketmine\level\generator\Void;', 'Generator::addGenerator(Void::class, "void");'],
	['use pocketmine\level\generator\VoidGenerator;', 'Generator::addGenerator(VoidGenerator::class, "void");'],
	$s, $n2);
if ($n2 !== 2) { fwrite(STDERR, "Server.php Void refs replaced=$n2 (expect 2)\n"); exit(1); }
file_put_contents($p, $s2);
echo "Server.php Void refs updated\n";

// 3) Object 类改名(无其它引用)
$p = $root . 'level/generator/object/Object.php';
$s = file_get_contents($p);
$s2 = preg_replace('/\babstract class Object\b/', 'abstract class GeneratorObject', $s, 1, $n3);
if ($n3 !== 1) { fwrite(STDERR, "Object class not found\n"); exit(1); }
file_put_contents($p, $s2);
echo "Object -> GeneratorObject\n";
