#!/bin/sh
# Test PHP senza database. I test *-mysql.php richiedono MySQL 8 (vedi workflow CI).
set -eu
cd "$(dirname "$0")/.."
for f in backend/*.php backend/commerce/*.php backend/shop/*.php backend/pudo/*.php backend/catalog/*.php backend/shipping/*.php backend/indabox/*.php backend/content/*.php backend/tools/*.php; do php -l "$f" >/dev/null; done
for f in tps/plugins/*/src/*.php; do php -l "$f" >/dev/null; done
for t in tps/plugins/*/tests/*.php; do php "$t"; done
for t in tests/*.php; do
  case "$t" in *mysql*) continue;; esac
  php "$t"
done
