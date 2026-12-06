<?php
// 递归 lint 一个目录下所有 php 文件,输出语法错误的文件与错误信息
$root = rtrim($argv[1], '/\\');
$php = PHP_BINARY;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$count = 0;
$errors = 0;
foreach ($it as $f) {
	$path = $f->getPathname();
	$ext = strtolower($f->getExtension());
	if ($ext !== "php") {
		continue;
	}
	$count++;
	$cmd = escapeshellarg($php) . " -l " . escapeshellarg($path) . " 2>&1";
	exec($cmd, $out, $code);
	if ($code !== 0) {
		$errors++;
		echo $path, "\n    ", trim(implode("\n    ", $out)), "\n";
	}
	$out = [];
}
echo "Checked $count files, $errors with syntax errors\n";
