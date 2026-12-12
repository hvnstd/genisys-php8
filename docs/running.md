# 运行 genisys-php8

仓库只包含源码，**不包含 PHP 运行时**（`bin/` 被 `.gitignore` 忽略）。
clone 下来后按下面三条路径任选一条即可启动。服务端入口始终是
`src/pocketmine/PocketMine.php`，首次启动会跑安装向导并在当前目录生成
`server.properties`、`worlds/`、`players/`、`plugins/` 等运行时文件
（均已被 `.gitignore` 忽略，不要提交）。

启动成功标志：日志出现 `Done (x.xxxs)!`。PE 0.14 监听 UDP 端口见
`server.properties` 的 `server-port`；Java 1.19.2 互通监听 TCP 25565。

## 路径一：系统 PHP（shim 单线程，最省事）

适合：快速试跑、开发调试、CI。无线程扩展时自动走单线程 shim
（`src/pocketmine/compat/pthreads-shim.php`）：异步任务同步执行，
区块生成等变同步，启动和 tick 都比真线程慢，但功能完整。

要求：

- PHP **8.3–8.5**（CI 用 8.3，本地验证过 8.4；8.1 以下不要用）
- 必需扩展：`sockets`、`curl`、`sqlite3`、`zlib`
  （`PocketMine.php` 启动时逐个检查，缺了直接报错退出）
- `yaml` 可选：缺失时自动用内置 polyfill（`compat/yaml-polyfill.php`）
- `mbstring`、`openssl` 建议装（部分插件/功能会用到）

安装示例（Debian/Ubuntu）：

```bash
sudo apt install php-cli php-sockets php-curl php-sqlite3 php-zip php-mbstring
# php-zip 提供 zlib；不同发行版包名略有差异，用 php -m 核对
php -m | grep -Ei 'sockets|curl|sqlite3|zlib'
```

macOS（Homebrew）：

```bash
brew install php@8.4
```

启动：

```bash
./start.sh            # 自动探测 bin/php → php8.5/8.4/8.3 → php，并检查版本与扩展
./start.sh -p /path/to/php   # 指定 PHP
./start.sh -l         # 崩溃/退出后自动重启（循环模式）
```

`start.sh` 会在启动前检查 PHP 版本与必需扩展，缺什么会明确报出来，
并提示当前是真线程还是 shim 模式。传给服务端的参数直接跟在后面，
例如 `./start.sh --no-wizard`（跳过首次安装向导）。

## 路径二：PHP 8.5 ZTS + pmmpthread 6.3（真线程，推荐长期运行）

适合：正式开服。真线程下 RakLib 网络循环、AsyncTask 异步执行恢复
原生架构，启动约 2 秒，tick 性能远好于 shim。适配层在
`src/pocketmine/compat/pmmpthread-adapter.php`，把旧 pthreads API
桥接到 `pmmp\thread\` 命名空间；入口检测到 `pmmpthread` 扩展即自动启用，
无需改配置。

运行时获取：PocketMine-MP 官方预编译 PHP 构建发布在
[pmmp/PHP-Binaries releases](https://github.com/pmmp/PHP-Binaries/releases)，
选 `pm5-php-8.5-latest` 里对应平台的包（Linux/macOS/Windows 均有，
含 ZTS + pmmpthread + yaml/sockets/sqlite3/curl/openssl/mbstring）。
注意该仓库已于 2026-08 归档只读，8.5 构建为 pre-release；
若下载不可用，可用其 `compile.sh` 自行构建，或走路径一。

解压后把运行时放到仓库根目录的 `bin/php/`，布局需为：

```
bin/php/php        # 可执行文件（Windows 为 php.exe）
bin/php/php.ini    # 配置（extension_dir 指向自带扩展目录）
bin/php/...        # 扩展 .so/.dll 等
```

`php.ini` 建议至少包含：

```ini
error_reporting = E_ALL & ~E_DEPRECATED
extension_dir = "<解压包内的扩展目录>"
extension = pmmpthread
extension = yaml
extension = sockets
extension = sqlite3
extension = curl
extension = mbstring
extension = openssl
```

（官方构建包通常已带好 `php.ini`，核对 `extension_dir` 路径正确即可。）

启动：`./start.sh` 会优先使用 `./bin/php/php` 并把 `PHPRC` 指向
`bin/php`（等价于 `-c bin/php`）。macOS 也可双击 `start-mac.command`。

验证真线程已启用：

```bash
./bin/php/php -m | grep -i pmmpthread
./bin/php/php -v   # 应显示 (ZTS ...)
```

## 路径三：Windows bin/php

适合：Windows 上开服。布局与路径二相同，运行时放 `bin\php\`：

```
bin\php\php.exe
bin\php\php.ini
```

获取方式同路径二（pmmp/PHP-Binaries 的 Windows 包，PHP 8.5 ZTS x64 +
pmmpthread 6.3）。**先装 Visual C++ Redistributable**，否则 php.exe
起不来。启动：

```bat
start.cmd
:: 或手动：
bin\php\php.exe -c bin\php src\pocketmine\PocketMine.php --no-wizard
```

`start.cmd` 优先用 `bin\php\php.exe`，没有则回退系统 `php`（shim 路径，
需自行保证扩展齐全）。若 `bin\mintty.exe` 存在会用它开窗口。

Windows 控制台中文输入有已知坑（代码页 65001 下 conhost 损坏 CJK），
英文命令可靠；细节见 `AGENTS.md`。

## 常见问题

- **`[ERROR] Couldn't find a working PHP binary`**：没装 PHP 且无
  `bin/php`。装系统 PHP 8.3+ 或按路径二放运行时，或 `-p` 指定。
- **`Unable to find the Socket/cURL/SQLite3/Zlib extension`**：
  系统 PHP 缺扩展，按路径一装齐后 `php -m` 核对。
- **启动很慢 / tick 卡**：多半在 shim 单线程模式。`start.sh` 启动时会
  打印模式；长期运行请换路径二真线程。
- **端口占用 / can't bind**：先查残留进程（`ps aux | grep -E "PocketMine|Genisys"`、
  `lsof -iTCP:25565 -iUDP:<pe端口>`），杀干净再启动。
- **首次启动向导**：交互式询问语言等；无人值守用 `--no-wizard`
  并预先准备好 `server.properties`。
