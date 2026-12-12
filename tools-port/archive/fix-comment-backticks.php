<?php
// 处理注释内的反引号,防止 fix-backticks 误转换
$bt = chr(96);
$qt = chr(39);
// Normal.php 文件头 ASCII logo 里的反引号全部换成单引号
$p = 'zts85/src/pocketmine/level/generator/normal/Normal.php';
$s = file_get_contents($p);
$s = str_replace($bt, $qt, $s);
file_put_contents($p, $s);
// Terminal.php 第 97 行注释里的 `tput `
$p = 'zts85/src/pocketmine/utils/Terminal.php';
$lines = file($p);
$lines[96] = str_replace($bt, $qt, $lines[96]);
file_put_contents($p, implode('', $lines));
echo "comment backticks cleaned\n";
