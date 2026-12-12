#!/bin/bash

# Genisys (genisys-php8) start script.
# Usage: ./start.sh [-p <php-binary>] [-f <phar-or-entry>] [-l] [-- server args...]
#   -p  PHP binary to use (default: ./bin/php/php, else php8.5/8.4/8.3/php on PATH)
#   -f  Server file: a .phar or src/pocketmine/PocketMine.php (default: auto-detect)
#   -l  Loop: restart the server after it exits
# Any remaining arguments are passed through to the server (e.g. --no-wizard).
# See docs/running.md for the three runtime options.

DIR="$(cd -P "$( dirname "${BASH_SOURCE[0]}" )" && pwd)"
cd "$DIR" || exit 1

DO_LOOP="no"
PHP_BINARY=""
POCKETMINE_FILE=""

while getopts "p:f:l" OPTION 2> /dev/null; do
	case ${OPTION} in
		p)
			PHP_BINARY="$OPTARG"
			;;
		f)
			POCKETMINE_FILE="$OPTARG"
			;;
		l)
			DO_LOOP="yes"
			;;
		\?)
			break
			;;
	esac
done
shift $((OPTIND - 1))

# --- Locate PHP -------------------------------------------------------------
if [ "$PHP_BINARY" == "" ]; then
	# Bundled runtime first (PHP 8.5 ZTS + pmmpthread, true threads).
	# PHPRC points at ./bin/php so its php.ini is used, equivalent to
	# start-mac.command's `-c bin/php`.
	if [ -x ./bin/php/php ]; then
		export PHPRC="$DIR/bin/php"
		PHP_BINARY="./bin/php/php"
	else
		# Fall back to system PHP (shim path: no pmmpthread needed).
		for candidate in php8.5 php8.4 php8.3 php; do
			if command -v "$candidate" > /dev/null 2>&1; then
				PHP_BINARY=$(command -v "$candidate")
				break
			fi
		done
	fi
fi

if [ "$PHP_BINARY" == "" ] || [ ! -x "$PHP_BINARY" ]; then
	echo "[ERROR] Couldn't find a working PHP binary."
	echo "        Options:"
	echo "          1. Install PHP 8.3+ (shim mode), e.g. apt install php-cli"
	echo "             php-sockets php-curl php-sqlite3 php-zip php-mbstring"
	echo "          2. Put a PHP 8.5 ZTS + pmmpthread runtime in ./bin/php/"
	echo "             (prebuilt: https://github.com/pmmp/PHP-Binaries/releases)"
	echo "          3. Pass -p <php-binary> to this script."
	echo "        See docs/running.md for details."
	exit 1
fi

# --- Check PHP version and required extensions ------------------------------
# Required by src/pocketmine/PocketMine.php; yaml is optional (polyfill),
# pmmpthread is optional (single-thread shim fallback).
PHP_CHECK=$("$PHP_BINARY" -r '
	$missing = [];
	foreach (["sockets", "curl", "sqlite3", "zlib"] as $ext) {
		if (!extension_loaded($ext)) $missing[] = $ext;
	}
	echo PHP_VERSION, "|", implode(",", $missing), "|",
		extension_loaded("pmmpthread") ? "pmmpthread" : "shim";
' 2>/dev/null)

if [ "$PHP_CHECK" == "" ]; then
	echo "[ERROR] $PHP_BINARY does not run. Check the binary and its php.ini"
	echo "        (extension_dir, missing shared libraries). See docs/running.md."
	exit 1
fi

PHP_VERSION="${PHP_CHECK%%|*}"
PHP_REST="${PHP_CHECK#*|}"
PHP_MISSING="${PHP_REST%%|*}"
PHP_MODE="${PHP_REST##*|}"

PHP_MAJOR="${PHP_VERSION%%.*}"
PHP_MINOR="${PHP_VERSION#*.}"
PHP_MINOR="${PHP_MINOR%%.*}"
if [ "$PHP_MAJOR" -lt 8 ] || { [ "$PHP_MAJOR" -eq 8 ] && [ "$PHP_MINOR" -lt 1 ]; }; then
	echo "[ERROR] PHP $PHP_VERSION is too old; genisys-php8 needs PHP 8.3-8.5."
	echo "        Binary: $PHP_BINARY. See docs/running.md."
	exit 1
fi
if [ "$PHP_MAJOR" -ne 8 ] || [ "$PHP_MINOR" -lt 3 ] || [ "$PHP_MINOR" -gt 5 ]; then
	echo "[WARN] PHP $PHP_VERSION is outside the tested range (8.3-8.5); continuing anyway."
fi

if [ "$PHP_MISSING" != "" ]; then
	echo "[ERROR] PHP is missing required extension(s): $PHP_MISSING"
	echo "        Binary: $PHP_BINARY (PHP $PHP_VERSION)"
	echo "        Debian/Ubuntu: apt install php-sockets php-curl php-sqlite3 php-zip"
	echo "        (package names vary by distro; verify with: $PHP_BINARY -m)"
	echo "        See docs/running.md."
	exit 1
fi

if [ "$PHP_MODE" == "pmmpthread" ]; then
	echo "[INFO] PHP $PHP_VERSION ($PHP_BINARY), true-thread mode (pmmpthread)."
else
	echo "[INFO] PHP $PHP_VERSION ($PHP_BINARY), single-thread shim mode (no pmmpthread)."
	echo "[INFO] For long-term hosting, use a PHP 8.5 ZTS + pmmpthread runtime in ./bin/php/ (docs/running.md)."
fi

# --- Locate server entry ----------------------------------------------------
if [ "$POCKETMINE_FILE" == "" ]; then
	if [ -f ./PocketMine-iTX.phar ]; then
		POCKETMINE_FILE="./PocketMine-iTX.phar"
	elif [ -f ./Genisys*.phar ]; then
		POCKETMINE_FILE="./Genisys*.phar"
	elif [ -f ./PocketMine-MP.phar ]; then
		POCKETMINE_FILE="./PocketMine-MP.phar"
	elif [ -f ./src/pocketmine/PocketMine.php ]; then
		POCKETMINE_FILE="./src/pocketmine/PocketMine.php"
	else
		echo "[ERROR] Couldn't find a valid Genisys installation."
		echo "        Expected src/pocketmine/PocketMine.php or a .phar in $DIR."
		exit 1
	fi
fi

LOOPS=0

set +e
while [ "$LOOPS" -eq 0 ] || [ "$DO_LOOP" == "yes" ]; do
	if [ "$DO_LOOP" == "yes" ]; then
		"$PHP_BINARY" "$POCKETMINE_FILE" "$@"
	else
		exec "$PHP_BINARY" "$POCKETMINE_FILE" "$@"
	fi
	((LOOPS++))
done

if [ ${LOOPS} -gt 1 ]; then
	echo "[INFO] Restarted $LOOPS times"
fi
