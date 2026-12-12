<?php
// 修复 fix-nullable 的两类误伤:??Type(双问号)和 ?static $x(静态属性/变量)
$root = $argv[1] ?? 'src';
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$files = 0; $total = 0;
foreach($it as $f){
	if(!$f->isFile() or strtolower($f->getExtension()) !== 'php') continue;
	$path = $f->getPathname();
	$src = file_get_contents($path);
	$n = 0;
	// ??Type $x = null -> ?Type $x = null
	$src = preg_replace('/\?\?((?:\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*)\s+&?\$\w+\s*=\s*null)/', '?$1', $src, -1, $c1);
	// ?static $x = null -> static $x = null(静态属性/静态变量不是参数,不能有 ?)
	$src = preg_replace('/\?static(\s+&?\$\w+\s*=\s*null)/', 'static$1', $src, -1, $c2);
	// ?private/public/protected/var $x = null -> 去掉 ?(可见性关键字被当成类型误改)
	$src = preg_replace('/\?(private|public|protected|var)(\s+&?\$\w+\s*=\s*null)/', '$1$2', $src, -1, $c3);
	$n = $c1 + $c2 + $c3;
	if($n > 0){
		file_put_contents($path, $src);
		++$files; $total += $n;
		echo "$path: double=$c1 static=$c2\n";
	}
}
echo "TOTAL files=$files fixes=$total\n";
