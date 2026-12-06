#!/bin/bash
#
# macOS 双击启动脚本:打开终端并运行 Genisys 服务端
# 用法: 在访达里双击本文件,或在终端执行 ./start-mac.command
#

# 切到脚本所在目录(双击时 cwd 是用户主目录)
cd "$(dirname "$0")" || exit 1

# 终端编码统一为 UTF-8,避免中文乱码
export LANG="${LANG:-en_US.UTF-8}"
export LC_ALL="${LC_ALL:-en_US.UTF-8}"

PHP_BINARY="./bin/php/php"
POCKETMINE_FILE="./src/pocketmine/PocketMine.php"

if [ ! -x "$PHP_BINARY" ]; then
    echo "[ERROR] 找不到 PHP 运行时: $PHP_BINARY"
    echo "       请先构建 bin/php(macOS 版 PHP 8.5 ZTS),或改用 ./start.sh -p \$(which php)"
    echo
    read -r -p "按回车键关闭窗口..."
    exit 1
fi

if [ ! -f "$POCKETMINE_FILE" ]; then
    echo "[ERROR] 找不到服务端入口: $POCKETMINE_FILE"
    read -r -p "按回车键关闭窗口..."
    exit 1
fi

# 开发/测试用启动物品包(可选):取消下面一行的注释
# export GENISYS_JAVA_STARTER=1

echo "=============================================="
echo " Genisys 1.1dev — Minecraft: PE (0.14.x)"
echo " Java Edition 1.19.2 互通监听: 25565"
echo " PE 监听: 27557 (server.properties)"
echo " 输入 stop 回车可正常关服"
echo "=============================================="
echo

"$PHP_BINARY" -c bin/php "$POCKETMINE_FILE" "$@"

EXIT_CODE=$?

echo
echo "[INFO] 服务端已退出 (exit=$EXIT_CODE)"

# 非正常退出时停一下,方便看报错
if [ "$EXIT_CODE" -ne 0 ]; then
    read -r -p "按回车键关闭窗口..."
fi