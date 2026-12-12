# archive/ — 一次性移植脚本（历史存档）

这里是 PHP 8 移植期间用过的一次性批量改写/扫描脚本，**已经跑完，不要再对活代码 `src/` 运行**（多数是无幂等保证的正则改写，重跑可能误伤）。保留它们是为了追溯移植过程：某个写法为什么长这样、当时批量改了什么，可以在这里找到出处。

## fix-*.php — 批量改写脚本

| 脚本 | 当时解决的问题 |
|---|---|
| fix-backticks.php | PHP 8.6 弃用的反引号 shell 语法 → `shell_exec()` |
| fix-comment-backticks.php | 注释内反引号预处理，防止 fix-backticks 误转换 |
| fix-braces.php | 老式 `{}` 字符串/数组偏移 → `[]`（基于 tokenizer） |
| fix-nullable.php | PHP 8.4 隐式 nullable 参数批量加显式 `?` |
| fix-nullable-undo.php | 修复 fix-nullable 的 `??Type`、`?static` 误伤 |
| fix-nullable-fp.php | 修复 fix-nullable 对可见性/static 修饰符的误伤 |
| fix-objid.php | `spl_object_hash(` → `spl_object_id(` |
| fix-reserved-classnames.php | 保留字类名改名：`Object`→`GeneratorObject`、`Void`→`VoidGenerator` |
| fix-rtc.php | 给 ArrayAccess/Countable 等接口方法加 `#[\ReturnTypeWillChange]` |
| fix-bcl-foreach.php | BaseClassLoader lookup 的 foreach 改走 `toArray()` |
| fix-shifts.php / fix-shifts2.php / fix-shifts3.php | 浮点坐标位运算显式 `(int)` 化，及后续两轮形态修正 |
| fix-main-logger.php | 旧插件路径 `plugins/Genisys/...` 的 logger 取法修正（路径已不存在） |
| fix-ml-cp.php | MainLogger Windows 代码页判断改 `sapi_windows_cp_get("output")` |

## scan*.php — 兼容性扫描

- `scan.php`：全库语法移除项 + 运行时移除项统计。
- `scan85.php`：统计旧 `zts85/src` 树里 PHP 8+ 移除/弃用模式分布（目标树已不存在）。

## tmp-* — 个人机器探针

- `tmp-cp-probe.bat`：Windows 上探代码页/控制台行为（写死了个人桌面路径）。
- `tmp-list-tags.ps1`：列 windows.php.net 上 PHP 8.5 Win32 包（选运行时版本时用）。

这些脚本默认参数里还留着当年的相对路径（如 `zts85/src`），仅作历史参考。
