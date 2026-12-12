<?php
// 统计 zts85 源码里 PHP8+ 移除/弃用模式的分布
$root = rtrim($argv[1] ?? 'zts85/src', '/\\');
$patterns = [
	'backtick'      => '/`/',
	'mcrypt'        => '/mcrypt/i',
	'each('         => '/\beach\s*\(/',
	'create_function' => '/create_function\s*\(/',
	'spl_object_hash' => '/spl_object_hash\s*\(/',
	'utf8_encode'   => '/utf8_(en|de)code\s*\(/',
	'class Void|Object' => '/\bclass\s+(Void|Object)\b/i',
	'Volatile'      => '/\bVolatile\b/',
	'preg /e'       => '/preg_replace\s*\(\s*[\'"].*\/e[a-z]*[\'"]/i',
	'get_magic_quotes' => '/get_magic_quotes/i',
	'Serializable'  => '/implements[^{]*\bSerializable\b/',
	'old ${var} interp' => '/"[^"]*\$\{[a-zA-Z_][a-zA-Z0-9_]*\}/',
	'mysql_*'       => '/\bmysql_(connect|query|fetch|select|escape|close|error|num_rows|result|real_escape|ping|insert|free)\w*\s*\(/',
	'money_format'  => '/money_format\s*\(/',
	'Mutex'         => '/\bMutex\b/',
	'threaded funcs' => '/\b(pthread_mutex|thread_|class_alias)\w*\s*\(/',
];
$hits = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
	if (!$f->isFile() || strtolower($f->getExtension()) !== 'php') continue;
	$path = $f->getPathname();
	$src = file_get_contents($path);
	// 跳过纯注释行干扰:逐行匹配
	$lines = explode("\n", $src);
	foreach ($lines as $ln => $line) {
		foreach ($patterns as $name => $re) {
			if (@preg_match($re, $line)) {
				$hits[$name][] = "$path:" . ($ln + 1) . ": " . trim($line);
			}
		}
	}
}
foreach ($patterns as $name => $re) {
	$list = $hits[$name] ?? [];
	echo "=== $name : ", count($list), " ===\n";
	foreach (array_slice($list, 0, 50) as $l) echo "  $l\n";
}
