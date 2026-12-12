<?php
// 修复 fix-nullable 对可见性/static 修饰符关键字的误伤:
//   "public ?static $x"  → "public static $x"
//   "?private $x"        → "private $x"
// (?private 之类永远非法,可放心全库归位)
$root = rtrim($argv[1] ?? 'zts85/src', '/\\');
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$files = 0; $total = 0;
foreach ($it as $f) {
	if (!$f->isFile() || strtolower($f->getExtension()) !== 'php') continue;
	$path = $f->getPathname();
	$src = file_get_contents($path);
	$n = 0;
	$out = preg_replace('/\s+\?(static|public|protected|private|var)\s/', ' $1 ', $src, -1, $c1);
	$n += $c1;
	if ($n > 0) {
		file_put_contents($path, $out);
		++$files; $total += $n;
		echo "$path: $n\n";
	}
}
echo "TOTAL files=$files occurrences=$total\n";
