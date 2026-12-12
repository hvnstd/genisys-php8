<?php
// spl_object_hash( → spl_object_id( 全库替换(PHP 8.6 弃用前者;id 返回 int,作数组 key 语义等价)
$root = rtrim($argv[1] ?? 'zts85/src', '/\\');
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$files = 0; $total = 0;
foreach ($it as $f) {
	if (!$f->isFile() || strtolower($f->getExtension()) !== 'php') continue;
	$path = $f->getPathname();
	$src = file_get_contents($path);
	$out = str_replace('spl_object_hash(', 'spl_object_id(', $src, $n);
	if ($n > 0) {
		file_put_contents($path, $out);
		++$files; $total += $n;
		echo "$path: $n\n";
	}
}
echo "TOTAL files=$files occurrences=$total\n";
