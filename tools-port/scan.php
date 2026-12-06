<?php
// 全库兼容性扫描:语法移除项 + 运行时移除项统计
$root = $argv[1] ?? 'src';
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$braceFiles = [];   // $var{...} 偏移
$eachFiles = [];    // each()
$cfFiles = [];      // create_function()
$voidRefs = [];     // generator\Void 引用
$objectRefs = [];   // generator\object\Object 引用
$totalBrace = 0;
foreach ($it as $f) {
    if (!$f->isFile() || strtolower($f->getExtension()) !== 'php') continue;
    $p = $f->getPathname();
    $c = file_get_contents($p);
    if (preg_match_all('/\$\w+\s*\{/', $c, $m)) {
        $braceFiles[$p] = count($m[0]);
        $totalBrace += count($m[0]);
    }
    if (preg_match_all('/(?<![\w>$])each\s*\(/i', $c, $m)) $eachFiles[$p] = count($m[0]);
    if (preg_match_all('/(?<![\w>$])create_function\s*\(/i', $c, $m)) $cfFiles[$p] = count($m[0]);
}
echo "== \$var{...} brace offsets: files=" . count($braceFiles) . " occurrences=$totalBrace\n";
foreach ($braceFiles as $p => $n) echo "  $p x$n\n";
echo "== each(): files=" . count($eachFiles) . "\n";
foreach ($eachFiles as $p => $n) echo "  $p x$n\n";
echo "== create_function(): files=" . count($cfFiles) . "\n";
foreach ($cfFiles as $p => $n) echo "  $p x$n\n";
