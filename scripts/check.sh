#!/usr/bin/env sh
set -eu
cd "$(dirname "$0")/.."
PHP_BIN=${PHP_BIN:-php}
export PHP_BIN
find . -name '*.php' -not -path './vendor/*' -not -path './.git/*' -print0 | xargs -0 -n1 "$PHP_BIN" -l
"$PHP_BIN" tests/run.php
python3 tests/http_test.py
