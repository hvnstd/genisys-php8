<?php
$path = 'src/pocketmine/utils/MainLogger.php';
$c = file_get_contents($path);
$from = 'sapi_windows_cp_is_utf8(1) ? "UTF-8" : "GB18030"';
$to = 'sapi_windows_cp_get("output") === 65001 ? "UTF-8" : "GB18030"';
$c = str_replace($from, $to, $c, $n);
file_put_contents($path, $c);
echo "replaced: $n\n";
