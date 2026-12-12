<?php
$path = 'plugins/Genisys/src/Genisys/Main.php';
$c = file_get_contents($path);
$n = 0;
$c = str_replace('new JavaListener($this->getLogger(), 25565)', 'new JavaListener($this->getServer()->getLogger(), 25565)', $c, $c1);
$n += $c1;
file_put_contents($path, $c);
echo "replaced: $n\n";
