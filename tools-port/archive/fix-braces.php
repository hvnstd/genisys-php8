<?php
// 把老式 {} 字符串/数组偏移精确转换为 [] 语法(基于 tokenizer,不动字符串插值和代码块)
$root = $argv[1] ?? 'src';
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$fixedOcc = 0; $fixedFiles = 0;
foreach ($it as $f) {
    if (!$f->isFile() || strtolower($f->getExtension()) !== 'php') continue;
    $path = $f->getPathname();
    $src = file_get_contents($path);
    $tokens = token_get_all($src);
    $n = count($tokens);
    $out = ''; $changed = false;
    for ($i = 0; $i < $n; $i++) {
        $t = $tokens[$i];
        if (is_array($t)) { $out .= $t[1]; continue; }
        if ($t !== '{') { $out .= $t; continue; }
        // 找前面最近的非空白 token,判断这个 { 是不是偏移开括号
        $j = $i - 1;
        while ($j >= 0 && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) $j--;
        $prev = $tokens[$j] ?? null;
        $isOffset = false;
        if (is_array($prev)) {
            if ($prev[0] === T_VARIABLE) {
                $isOffset = true;
            } elseif ($prev[0] === T_STRING) {
                $k = $j - 1;
                while ($k >= 0 && is_array($tokens[$k]) && $tokens[$k][0] === T_WHITESPACE) $k--;
                $pp = $tokens[$k] ?? null;
                if (is_string($pp) ? $pp === '->' : (is_array($pp) && $pp[0] === T_OBJECT_OPERATOR)) $isOffset = true;
            }
        } elseif (is_string($prev) && $prev === ']') {
            $isOffset = true;
        }
        if (!$isOffset) { $out .= '{'; continue; }
        // 从这里做花括号配对,找到匹配的闭 }
        $depth = 0; $closeIdx = -1;
        for ($k2 = $i; $k2 < $n; $k2++) {
            $tk = $tokens[$k2];
            if (is_string($tk)) {
                if ($tk === '{') $depth++;
                elseif ($tk === '}') { $depth--; if ($depth === 0) { $closeIdx = $k2; break; } }
            }
        }
        if ($closeIdx === -1) { $out .= '{'; continue; }
        for ($m = $i; $m <= $closeIdx; $m++) {
            if ($m === $i) $out .= '[';
            elseif ($m === $closeIdx) $out .= ']';
            elseif (is_array($tokens[$m])) $out .= $tokens[$m][1];
            else $out .= $tokens[$m];
        }
        $i = $closeIdx;
        $changed = true; $fixedOcc++;
    }
    if ($changed) { file_put_contents($path, $out); $fixedFiles++; echo "fixed: $path\n"; }
}
echo "TOTAL occurrences=$fixedOcc files=$fixedFiles\n";
