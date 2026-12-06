<?php
// 调试用:输出 JavaCodec::build() 的原始网络 NBT 到 stdout
require __DIR__ . '/../src/pocketmine/network/java/JavaNbt.php';
require __DIR__ . '/../src/pocketmine/network/java/JavaCodec.php';

echo pocketmine\network\java\JavaCodec::build();