<?php
// 把 PHP 8.6 中已弃用的反引号 shell 语法转换为 shell_exec() 调用
foreach(array_slice($argv, 1) as $path){
	$src = file_get_contents($path);
	$n = 0;
	$out = preg_replace_callback('/`([^`\n]+)`/', function($m) use (&$n){
		++$n;
		return 'shell_exec("' . addcslashes($m[1], '"\\$') . '")';
	}, $src, -1, $cnt);
	file_put_contents($path, $out);
	echo "$path: converted $cnt backticks\n";
}
