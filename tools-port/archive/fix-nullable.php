<?php
// PHP 8.4+:带类型参数隐式 nullable(= null)已弃用,批量加显式 ? 前缀
$root = $argv[1] ?? 'src';
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$total = 0; $files = 0;
foreach($it as $f){
	if(!$f->isFile() or strtolower($f->getExtension()) !== 'php') continue;
	$path = $f->getPathname();
	$src = file_get_contents($path);
	$out = preg_replace('/(?<![\w\\\\])((?:\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*)\s+(&?\$\w+)\s*=\s*null)(?![\w\\\\])/', '?$1', $src, -1, $n);
	if($n > 0){
		file_put_contents($path, $out);
		++$files; $total += $n;
		echo "$path: $n\n";
	}
}
echo "TOTAL files=$files occurrences=$total\n";
