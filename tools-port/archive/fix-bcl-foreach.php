<?php
$replacements = [
	'foreach($this->lookup as $p){' => 'foreach($this->lookup->toArray() as $p){',
	'foreach($this->lookup as $i => $p){' => 'foreach($this->lookup->toArray() as $i => $p){',
	'foreach($this->lookup as $path){' => 'foreach($this->lookup->toArray() as $path){',
	'foreach($this->classes as $class){' => 'foreach($this->classes->toArray() as $class){',
];
$path = 'src/spl/BaseClassLoader.php';
$src = file_get_contents($path);
$n = 0;
foreach($replacements as $from => $to){
	$src = str_replace($from, $to, $src, $c);
	$n += $c;
}
file_put_contents($path, $src);
echo "replaced: $n\n";
