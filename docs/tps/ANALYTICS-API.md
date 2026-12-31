# API di lettura Analytics/SEO (TPS Core)

> Portata nel master dalla scheda D1 di Trasys (`docs/divergenze-core-master.md`, 20/12/2026) il 21/12/2026. Host del sito e prefisso della chiave arrivano da `backend/site.php` (`slug`, `environments.<ambiente>.host`): niente valori scritti nel Core. Esempi con `www.upakk.com`; su ogni sito TPS vale il suo dominio.

Endpoint macchina-macchina in **sola lettura** sui dati aggregati già raccolti
dal plugin TPS SEO Manager (log del server, Search Console, indicizzazione,
salute del sito, crawler, Bing, PageSpeed). Serve agli agenti AI (Muse, Claude) per baseline,
diagnosi e verifica degli interventi SEO senza sessione browser, password o
2FA. Nessun dato personale, nessun contenuto di contatti o richieste, nessuna scrittura
sulle tabelle dati.

**GA4** (SEO Manager 0.7.0): la rotta `ga4-summary` legge i dati già raccolti di notte, senza
chiamare Google. Risponde `not_configured` finché la proprietà non è collegata dal pannello
(SEO Manager → Google Analytics 4) e `empty` se è collegata ma senza dati.

## Autenticazione

Chiave singola, trasportata in uno di due header equivalenti:
`Authorization: Bearer <chiave>` oppure `X-TPS-Analytics-Key: <chiave>`.
Il secondo trasporto serve sugli hosting dove `Authorization` non arriva a
PHP nonostante il passthrough in `backend/.htaccess` (verificato su Trasys il
25/12/2026: richieste nei log e PHP eseguito, chiave valida respinta 401 sia
da Muse sia da curl del titolare, nessun errore in cPanel). Se entrambi gli
header sono presenti devono portare la stessa chiave valida; un header
presente ma malformato respinge la richiesta. Mai chiave in query string.
Lato server si conserva solo l'hash SHA-256 in
`analytics-api.json` nella cartella privata dell'ambiente (0600, fuori dal
webroot, fuori dalla radice del sito).

**Percorso principale, senza terminale:** pannello tecnico del sito (backend,
amministratore tecnico) → sezione **SEO Manager** → riquadro
**API di lettura per gli agenti (Muse, Claude)** → **Genera la chiave API** (password attuale +
codice Authenticator). La chiave compare **nel riquadro**, nel campo
«Chiave API da copiare ora» (sola lettura, con pulsante di copia): va copiata
subito nel flusso sicuro dell'agente (connettore Muse o segreto dell'ambiente di Claude), mai in chat, email o repository. Resta
visibile per 10 minuti dalla generazione — anche ricaricando la pagina — o
finché non si chiude l'avviso con «Ho copiato la chiave, chiudi»; in chiaro
esiste solo nella sessione server-side, mai in URL, log o `last-actions.json`.
L'«ID chiave» mostrato nello stato non è la chiave e non va inserito nell'agente.
Dallo
stesso riquadro si ruota la chiave e si revocano tutte le chiavi (con
conferma e riautenticazione); lo stato mostra numero di chiavi, id e data di
creazione, mai gli hash. Se una chiave esiste già, generarne una nuova la
ruota e la precedente resta valida come seconda chiave finché non viene
revocata o sostituita da un'altra rotazione.

Alternativa da terminale, se disponibile:

```bash
php backend/tools/analytics-api-key.php generate --env=production
php backend/tools/analytics-api-key.php status   --env=production
php backend/tools/analytics-api-key.php revoke   --env=production
```

Senza chiave configurata l'endpoint risponde `503 not_configured`; con chiave
errata `401 unauthorized` generico. Dopo 10 richieste respinte in 10 minuti
lo stesso indirizzo resta fuori per il resto della finestra (come
`promote-api.php`); tetto complessivo 120 richieste al minuto per indirizzo.

## Rotte

Base: `GET https://www.upakk.com/backend/analytics-api.php?route=...`
Solo `GET` (altri metodi: `405`). Parametri comuni: `from`/`to`
(`YYYY-MM-DD`, massimo 366 giorni; default ultimi 28 giorni), `limit`
(1–1000, default 100), `offset`, `compare=previous` dove previsto.

| route | Contenuto |
|---|---|
| `status` | Fonti configurate, ultimo giorno con dati per fonte, ultimi lavori del plugin |
| `traffic` | Totali log (viste, visitatori, ingressi da ricerca), serie giornaliera, canali, pagine, sorgenti, campagne UTM, 404 |
| `gsc-summary` | Clic, impressioni, CTR, posizione Search Console, serie giornaliera, paese e dispositivo |
| `gsc-queries` / `gsc-pages` | Query o pagine aggregate, con periodo precedente |
| `gsc-page-queries&page=<url>` | Query che portano traffico a una pagina |
| `indexing[&url=<url del sito>]` | Stato di indicizzazione URL Inspection |
| `health` | Ultimo controllo salute sito: punteggio, conteggi, problemi per pagina |
| `crawlers` | Bot dai log aggregati, Googlebot giornaliero, ultimo crawl per pagina |
| `bing` | Clic e impressioni Bing, query e pagine |
| `pagespeed[&device=mobile\|desktop]` | Ultima misura PageSpeed per pagina e andamento settimanale |
| `opportunities` | Query+pagina in posizione 4–20 e pagine con CTR sotto l'atteso |
| `keywords` | Parole chiave seguite: pagina obiettivo (`target`), autore, posizione, variazione, pagina posizionata. Senza dati Search Console l'elenco resta leggibile (`data_status: partial`, posizioni null): serve a scegliere le parole di una pagina nuova senza doppioni (operazione `track`) |
| `ga4-summary` | GA4: `totals` (sessioni, utenti, interazione, eventi chiave, `leads`), `rows` con `daily`, `channels`, `sources`, `landing_pages`, `events`; `compare=previous`. `freshness`: `last_data_date`, `synced_at`, `synced_through`, `connected`. Solo visitatori con consenso; `users` è la somma degli utenti giornalieri |

Ogni risposta dichiara `source`, `period`, `generated_at`, `data_status`
(`complete` | `partial` | `empty` | `not_configured`), `freshness` con
`last_data_date`, `totals` e `rows`. Errori:
`{"error": {"code": "...", "message": "..."}}` con codici stabili
(`unauthorized`, `bad_request`, `method_not_allowed`, `rate_limited`,
`not_configured`, `source_unavailable`).

## Esempi

```bash
curl -s -H "Authorization: Bearer $TPS_ANALYTICS_KEY" \
  "https://www.upakk.com/backend/analytics-api.php?route=status"

curl -s -H "Authorization: Bearer $TPS_ANALYTICS_KEY" \
  "https://www.upakk.com/backend/analytics-api.php?route=gsc-summary&from=2026-11-21&to=2026-12-18&compare=previous"

# Trasporto alternativo, stessa chiave, dove Authorization non arriva a PHP:
curl -s -H "X-TPS-Analytics-Key: $TPS_ANALYTICS_KEY" \
  "https://www.upakk.com/backend/analytics-api.php?route=status"
```

## Pubblicazione

Su cPanel PHP-FPM/CGI Apache scarta l'header `Authorization` prima di PHP
(401 anche con chiave corretta): `backend/.htaccess` contiene il blocco
marcato di passthrough (`SetEnvIf` + `RewriteRule E=HTTP_AUTHORIZATION` +
`CGIPassAuth`) insieme alle regole già presenti nel file. L'endpoint legge
`HTTP_AUTHORIZATION`, `REDIRECT_HTTP_AUTHORIZATION` e gli header grezzi
(`getallheaders`/`apache_request_headers`). Dove il passthrough non basta
(Trasys, 25/12/2026) si usa l'header `X-TPS-Analytics-Key`, letto da
`HTTP_X_TPS_ANALYTICS_KEY` o dagli header grezzi, con la stessa chiave.

Il deploy dello staging e `scripts/release-package.sh` ("Pubblica sito vetrina", prima installazione)
copiano `backend/` per intero (il `.htaccess` del backend incluso: l'esclusione `/.htaccess` vale solo per la radice)
e i plugin `tps/plugins/*` in `backend/plugins/`. `release-package.sh` fa fallire il pacchetto se
mancano l'endpoint, il blocco Authorization o il riquadro «Copia la chiave» nel plugin pubblicato.

Test: `php tests/analytics-api.php` (SQLite, nessun dato reale).
