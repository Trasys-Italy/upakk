#!/bin/sh
# Pacchetto di pubblicazione di un sito TPS (sito statico costruito + TPS Core senza e-commerce + plugin comuni),
# con il .cpanel.yml che lo installa nella cartella del dominio. Usato da "Pubblica sito vetrina" e dalla prima installazione.
#   sh scripts/release-package.sh <cartella del dominio sotto la home> <cartella privata dell'ambiente sotto la home> <commit>
# Si lancia dopo la build (dist/). Scrive release/ (public/ + .cpanel.yml + README.md).
set -eu
DOCROOT_DIR="$1"; PRIVATE_ENV="$2"; SHA="$3"
case "$DOCROOT_DIR$PRIVATE_ENV" in *..*|/*) echo "percorsi non validi" >&2; exit 2;; esac
rm -rf dist/studio release
test ! -e dist/backend
# Fuori da backend/ gli unici file PHP sono la newsletter (dati fuori dalla cartella pubblica) e lo script del consenso GA4.
test "$(find dist -name '*.php' | sort)" = "dist/api/ga4.php
dist/api/newsletter.php
dist/preview/index.php"
mkdir -p release/public
# Modelli delle pagine del Core (se il progetto li costruisce): nel backend protetto, mai nella parte pubblica.
sh scripts/content-models.sh dist release/public/backend
cp -a dist/. release/public/
rsync -a --exclude='*.md' --exclude='/commerce/' --exclude='/shop/' --exclude='/pudo/' --exclude='/catalog/' --exclude='/social/' backend/ release/public/backend/
sh scripts/build-totp-qr.sh release/public/backend/totp-qr-v1.js
# Editor del Core: Decap CMS (versione fissata) e foto del sito per il selettore delle foto.
sh scripts/build-editor.sh release/public/backend/editor/vendor
node scripts/editor-photos.mjs --out release/public/backend/content-schemas/photos.json
# Anteprima vera dell'editor: indice delle pagine pubblicate per tipo, slug e lingua.
node scripts/editor-pages.mjs dist --out release/public/backend/content-schemas/pages-index.json
# redirect 301 della build: il blocco va nel .htaccess del sito sul server (content-run.php htaccess), non nel pacchetto pubblico
if [ -f release/public/tps-redirects-block.txt ]; then mv release/public/tps-redirects-block.txt release/public/backend/content-schemas/redirects-build.txt; else rm -f release/public/backend/content-schemas/redirects-build.txt; fi
test -f release/public/backend/editor/vendor/decap-cms.js
test -f release/public/backend/content-schemas/.htaccess
# Plugin comuni TPS (sorgente master tps/plugins): solo codice, senza test e documentazione; mai raggiungibili dal web.
rsync -a --exclude='tests/' --exclude='*.md' tps/plugins/ release/public/backend/plugins/
python3 scripts/plugin-files-manifest.py release/public/backend/plugins
printf '# Cartella dei plugin TPS: codice incluso dal Core, mai raggiungibile dal web.\n# Per escludere un plugin che blocca il pannello: cancella o rinomina la sua cartella (FTP o File Manager di cPanel).\nRequire all denied\n' > release/public/backend/plugins/.htaccess
for p in release/public/backend/plugins/*/; do test -f "$p.htaccess"; done
for d in commerce shop pudo catalog social; do test ! -e "release/public/backend/$d"; done
test -f release/public/backend/tools/.htaccess
# API di lettura Analytics/SEO (docs/tps/ANALYTICS-API.md): endpoint, passthrough Authorization nel backend/.htaccess
# (sincronizzato dal rsync qui sotto: l'esclusione /.htaccess vale solo per la radice) e riquadro chiave del SEO Manager.
test -f release/public/backend/analytics-api.php && test -f release/public/backend/analytics-api-core.php
# Bozze da approvare (docs/tps/BOZZE-DA-APPROVARE.md): area protetta /preview + API deposito/esiti.
test -f release/public/preview/index.php && test -f release/public/backend/review-api.php && test -f release/public/backend/content/content-review.php
grep -q 'TPS analytics Authorization passthrough' release/public/backend/.htaccess
grep -q 'Copia la chiave' release/public/backend/plugins/tps-seo-manager/src/panels.php
# Sito diverso da uPakk: nessun riferimento residuo a uPakk (docs/tps/ATTIVAZIONE.md)
php scripts/check-site-identity.php --pacchetto release/public
echo "$SHA" > release/public/version.txt
PHP=/opt/cpanel/ea-php84/root/usr/bin/php
cat > release/.cpanel.yml <<YML
---
deployment:
  tasks:
    - export DEPLOYPATH=\$HOME/${DOCROOT_DIR}/
    - /usr/bin/rsync -a --delete --exclude=.well-known --exclude=/.htaccess --exclude=error_log --exclude=/activation-key.txt --exclude=/backend/plugins/ --exclude=/media/ public/ \$DEPLOYPATH
    - /bin/mkdir -p \$DEPLOYPATH/backend/plugins
    - /bin/rm -rf \$DEPLOYPATH/backend/plugins/tps-content-editor
    - /usr/bin/rsync -a public/backend/plugins/.htaccess \$DEPLOYPATH/backend/plugins/.htaccess
    - $PHP \$DEPLOYPATH/backend/tools/content-run.php pages >> \$HOME/${PRIVATE_ENV}/pages.log 2>&1 || true
    - $PHP \$DEPLOYPATH/backend/tools/content-run.php search >> \$HOME/${PRIVATE_ENV}/search.log 2>&1 || true
    - $PHP \$DEPLOYPATH/backend/tools/content-run.php htaccess >> \$HOME/${PRIVATE_ENV}/htaccess.log 2>&1 || true
YML
# Una riga per ogni plugin del repository: si aggiornano solo questi; i plugin installati dal pannello restano.
for d in release/public/backend/plugins/*/; do id=$(basename "$d"); printf '    - /usr/bin/rsync -a --delete public/backend/plugins/%s/ $DEPLOYPATH/backend/plugins/%s/\n' "$id" "$id" >> release/.cpanel.yml; done
echo "Branch generato dalla pubblicazione TPS a partire da $SHA. Non modificare a mano." > release/README.md
