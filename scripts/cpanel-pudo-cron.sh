#!/usr/bin/env bash
# Cron dei punti di ritiro InPost sullo staging (cPanel API2 Cron).
#   ensure  aggiunge il cron solo se manca (usato a ogni deploy di staging)
#   reset   rimuove le righe esistenti e lo reinstalla (workflow manuale)
# Richiede CPANEL_HOST, CPANEL_USER, CPANEL_TOKEN nell'ambiente.
set -euo pipefail
mode="${1:-ensure}"
CPANEL_HOST=$(printf '%s' "$CPANEL_HOST" | tr -d '[:space:]' | sed -E 's#^[a-zA-Z]+://##; s#[/?].*$##; s#:[0-9]+$##')
echo "::add-mask::$CPANEL_HOST"
AUTH="Authorization: cpanel $CPANEL_USER:$CPANEL_TOKEN"
home=$(curl -sS --max-time 60 -H "$AUTH" "https://$CPANEL_HOST:2083/execute/Variables/get_user_information" | jq -r '.data.home')
echo "::add-mask::$home"
{ test -n "$home" && test "$home" != null; } || { echo "::error::home dell'account non disponibile"; exit 1; }
# Credenziali InPost Global API (ES, BE, NL, LU): se i secret esistono, le scrive nella directory privata (0600).
if [ -n "${INPOST_GLOBAL_ID:-}" ] && [ -n "${INPOST_GLOBAL_KEY:-}" ]; then
  echo "::add-mask::$INPOST_GLOBAL_KEY"
  envdir="$home/upakk-private/staging"
  content=$(jq -cn --arg id "$INPOST_GLOBAL_ID" --arg s "$INPOST_GLOBAL_KEY" --arg api "${INPOST_GLOBAL_API:-production}" '{client_id:$id, secret:$s, api:$api}')
  w=$(curl -sS --max-time 60 -H "$AUTH" "https://$CPANEL_HOST:2083/execute/Fileman/save_file_content" \
    --data-urlencode "dir=$envdir" --data-urlencode "file=inpost-global.json" --data-urlencode "content=$content")
  [ "$(jq -r '.status' <<<"$w")" = 1 ] || { echo "::error::Credenziali InPost Global non scritte: $(jq -c '.errors' <<<"$w")"; exit 1; }
  curl -sS --max-time 60 -H "$AUTH" "https://$CPANEL_HOST:2083/json-api/cpanel" --data-urlencode "cpanel_jsonapi_user=$CPANEL_USER" \
    --data-urlencode cpanel_jsonapi_apiversion=2 --data-urlencode cpanel_jsonapi_module=Fileman --data-urlencode cpanel_jsonapi_func=fileop \
    --data-urlencode op=chmod --data-urlencode "sourcefiles=$envdir/inpost-global.json" --data-urlencode metadata=0600 >/dev/null
  echo "✓ Credenziali InPost Global aggiornate (Spagna, Belgio, Olanda, Lussemburgo)"
else
  echo "Credenziali InPost Global non presenti nei secret: Spagna, Belgio, Olanda e Lussemburgo restano senza punti"
fi
# Credenziali IndaBox (merchant): se i secret esistono, le scrive nella directory privata (0600). Vedi docs/indabox.md.
if [ -n "${INDABOX_MERCHANT_ID:-}" ] && [ -n "${INDABOX_API_KEY:-}" ]; then
  echo "::add-mask::$INDABOX_API_KEY"
  envdir="$home/upakk-private/staging"
  content=$(jq -cn --arg id "$INDABOX_MERCHANT_ID" --arg k "$INDABOX_API_KEY" '{merchant_id:$id, api_key:$k}')
  w=$(curl -sS --max-time 60 -H "$AUTH" "https://$CPANEL_HOST:2083/execute/Fileman/save_file_content" \
    --data-urlencode "dir=$envdir" --data-urlencode "file=indabox.json" --data-urlencode "content=$content")
  [ "$(jq -r '.status' <<<"$w")" = 1 ] || { echo "::error::Credenziali IndaBox non scritte: $(jq -c '.errors' <<<"$w")"; exit 1; }
  curl -sS --max-time 60 -H "$AUTH" "https://$CPANEL_HOST:2083/json-api/cpanel" --data-urlencode "cpanel_jsonapi_user=$CPANEL_USER" \
    --data-urlencode cpanel_jsonapi_apiversion=2 --data-urlencode cpanel_jsonapi_module=Fileman --data-urlencode cpanel_jsonapi_func=fileop \
    --data-urlencode op=chmod --data-urlencode "sourcefiles=$envdir/indabox.json" --data-urlencode metadata=0600 >/dev/null
  echo "✓ Credenziali IndaBox aggiornate"
else
  echo "Credenziali IndaBox non presenti nei secret: punti IndaBox non disponibili"
fi
cmd="/opt/cpanel/ea-php84/root/usr/bin/php $home/staging.upakk.com/backend/pudo/sync.php staging >> $home/upakk-private/staging/pudo-sync.log 2>&1"
api2() { curl -sS --max-time 60 -H "$AUTH" -G "https://$CPANEL_HOST:2083/json-api/cpanel" \
  --data-urlencode "cpanel_jsonapi_user=$CPANEL_USER" --data-urlencode cpanel_jsonapi_apiversion=2 \
  --data-urlencode cpanel_jsonapi_module=Cron "$@"; }
keys=$(api2 --data-urlencode cpanel_jsonapi_func=listcron | jq -r '.cpanelresult.data[]? | select((.command // "") | contains("backend/pudo/sync.php staging")) | .linekey')
if [ "$mode" = ensure ] && [ -n "$keys" ]; then echo "✓ Cron punti di ritiro già presente"; exit 0; fi
[ -n "$keys" ] && bash "$(dirname "$0")/cpanel-cron-remove.sh" "backend/pudo/sync.php staging"
minute=$(( ( $(date -u +%-M) + 2 ) % 60 ))
r=$(api2 --data-urlencode cpanel_jsonapi_func=add_line --data-urlencode "command=$cmd" \
  --data-urlencode "minute=$minute" --data-urlencode "hour=*" --data-urlencode "day=*" --data-urlencode "month=*" --data-urlencode "weekday=*")
[ "$(jq -r '.cpanelresult.data[0].status // 0' <<<"$r")" = 1 ] || { echo "::error::Cron non installato: $(jq -c '.cpanelresult.error // .cpanelresult.data' <<<"$r")"; exit 1; }
echo "✓ Cron punti di ritiro installato: ogni ora al minuto $minute (primo giro tra circa 2 minuti)"
