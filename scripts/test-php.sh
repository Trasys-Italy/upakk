#!/bin/sh
# Test PHP senza database. I test *-mysql.php richiedono MySQL 8 (vedi workflow CI).
set -eu
cd "$(dirname "$0")/.."
# In CI l'annotazione ::error:: rende visibile quale file/test ha fallito anche senza aprire i log completi.
run() {
  echo "== $1"
  php "$1" || { rc=$?; echo "::error title=test-php::$1 fallito (exit $rc)"; exit "$rc"; }
}
for f in backend/*.php backend/commerce/*.php backend/shop/*.php backend/pudo/*.php backend/catalog/*.php backend/content/*.php backend/tools/*.php; do php -l "$f" >/dev/null || { echo "::error title=test-php::lint $f fallito"; exit 1; }; done
for f in tps/plugins/*/src/*.php; do php -l "$f" >/dev/null || { echo "::error title=test-php::lint $f fallito"; exit 1; }; done
for t in tps/plugins/*/tests/*.php; do run "$t"; done
for t in tests/*.php; do
  case "$t" in *mysql*) continue;; esac
  run "$t"
done
