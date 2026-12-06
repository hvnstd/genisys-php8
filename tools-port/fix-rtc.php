<?php
// 给 ArrayAccess/Countable/IteratorAggregate 接口方法加 #[\ReturnTypeWillChange](PHP 8.1+ 弃用通知)
$root = $argv[1] ?? 'src';
$names = "offsetExists|offsetGet|offsetSet|offsetUnset|count|getIterator|current|next|key|rewind|valid";
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$files = 0; $total = 0;
foreach($it as $f){
	if(!$f->isFile() or strtolower($f->getExtension()) !== 'php') continue;
	$path = $f->getPathname();
	$src = file_get_contents($path);
	$out = preg_replace_callback(
		'/^([ \t]*)(public|protected) function (' . $names . ')\s*\(([^\n]*)$/m',
		function($m){
			if(strpos($m[4], ": ") !== false or strpos($m[4], " :") !== false){
				return $m[0]; // 已有返回类型声明,跳过
			}
			return $m[1] . "#[\ReturnTypeWillChange]\n" . $m[1] . $m[2] . " function " . $m[3] . "(" . $m[4];
		},
		$src, -1, $n
	);
	if($n > 0){
		file_put_contents($path, $out);
		++$files; $total += $n;
		echo "$path: $n\n";
	}
}
echo "TOTAL files=$files occurrences=$total\n";
