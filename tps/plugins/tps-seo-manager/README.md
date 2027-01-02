# TPS SEO Manager

Plugin del TPS Core (`twc-plugin-api-1`) per misurare traffico e posizionamento del sito e trovare cosa migliorare.
Non modifica i contenuti: le modifiche SEO restano a SEO Autopilot e alla redazione, tramite l'editor del Core.

## Dove si vede

| Pannello | Sezione | Permesso | Contenuto |
|---|---|---|---|
| Operativo | **Analytics** | `analytics.view` | Traffico dai log del server; scheda **Accessi totali (log)** |
| Operativo | **SEO** | `seo.manage` (moduli), `seo.manage`/`analytics.view` per vedere | Search Console, parole chiave, opportunità, indicizzazione, salute, registro |
| Tecnico | **SEO Manager** | `seo.configure` (solo Amministratore tecnico) | Collegamenti, impostazioni, lavori manuali |
| Tecnico | **Analytics**, **SEO** | `seo.configure` | Le stesse dashboard del pannello operativo. In SEO → Parole chiave si aggiungono e si tolgono le parole seguite; il resto è in sola lettura |

## Fonti dei dati

**Log di Apache del server** (`~/access-logs/<dominio>-ssl_log` su cPanel; percorso trovato in automatico o impostato a mano).
- Lettura incrementale ogni ora; un file ruotato si riconosce e si rilegge dall'inizio.
- Una visita conta solo se è una richiesta GET di una pagina (non file statici, non `/backend`, non `/api`) con esito 200 o 304, e se non viene da un bot.
- Visitatori unici: impronta di 16 caratteri di IP + user agent con un sale casuale del giorno. Il sale si cancella dopo due giorni, poi l'impronta non è più riconducibile. **Non si salvano IP, user agent né query string.**
- **Accessi totali** (0.6.0, scheda «Accessi totali (log)»): ogni riga valida del log, senza filtri, per tipo (pagine, file, bot, squadra, pannello), esito e byte, più gli indirizzi diversi del giorno con la stessa impronta col sale.
- I bot si riconoscono dallo user agent: motori di ricerca, crawler AI, altri bot. Il riconoscimento non è verificato con il DNS inverso.

**Google Search Console** (API gratuita, ambito `webmasters.readonly`).
- Account di servizio aggiunto alla proprietà con permesso *Limitato*.
- La chiave JSON viene cifrata (libsodium, chiave derivata da `app.key` del Core) nella cartella privata del plugin.
- Download giornaliero:
  - il primo giro scarica 16 mesi;
  - poi gli ultimi 5 giorni, che Google aggiorna.
- Dati scaricati: totali, ricerca+pagina, paese e dispositivo.
- URL Inspection a rotazione, 40 pagine al giorno (impostabile).

**Google Analytics 4** (0.7.0, Data API gratuita, ambito `analytics.readonly`).
- Lettura: OAuth o account di servizio; una raccolta a notte, dati per giorno nelle tabelle `ga4_*`. Le dashboard e l'API leggono solo le tabelle.
- Misurazione sul sito, separata e facoltativa: `/api/ga4.php` serve `assets/ga4-consent.js` solo in produzione e se attivata. È Basic Consent Mode: prima del consenso il tag non si carica.
- Contatti: clic su `tel:`, `mailto:` e WhatsApp sono automatici. Un modulo segnala l'invio riuscito con `document.dispatchEvent(new CustomEvent('tps:lead', { detail: { form: 'contatti' } }))`.
- I numeri riguardano solo chi accetta: sono più bassi delle visite dei log.

**File pubblicati del sito** (salute SEO).
- Si parte dalla sitemap e si leggono le pagine dal disco, senza richieste web.
- Controlli su ogni pagina: titolo, descrizione, H1, canonical, hreflang, noindex, JSON-LD, alt delle immagini, contenuto scarso.
- Controlli sull'insieme del sito: link interni rotti (i redirect 301 del `.htaccess` sono riconosciuti), titoli e descrizioni doppi, pagine orfane.

**Archivio dell'editor del Core** (sola lettura): revisioni di `autopilot` e `claude`, misure SEO registrate.

## Altre fonti (0.5.0)

Registrazioni e chiavi: [docs/tps/SEO-PROVIDER-SETUP.md](../../../docs/tps/SEO-PROVIDER-SETUP.md).

| Fonte | Chiave | Frequenza | Scheda |
|---|---|---|---|
| Bing Webmaster Tools API | chiave API (cifrata) | ogni notte | Bing e Copilot |
| IndexNow | chiave pubblica, file `<chiave>.txt` nella radice | ogni notte (solo pagine cambiate) | registro dei lavori |
| PageSpeed Insights API | chiave API Google (cifrata) | una volta a settimana | Velocità |
| Newsletter (`newsletter.stats`) e UTM | — | a ogni apertura | Analytics |
| OpenSEO (backlink, visibilità AI) | sessione Claude, rapporti in `seo-reports/` | mensile | AI e backlink |

## Dati e tabelle

Tabelle `twc_p_tps_seo_manager_*` (comprese nei backup del Core):
- `daily`, `vis`, `pages`, `sources`, `dims`, `bots`, `botpages`, `notfound`, `hits`, `hits_days`;
- `gsc_days`, `gsc_rows`, `gsc_dims`, `gsc_index`;
- `ga4_days`, `ga4_rows`;
- `keywords`, `runs`.

File nella cartella privata `plugin-data/tps-seo-manager/`:
- `settings.json`
- `gsc.key.enc`
- `ga4.key.enc`, `ga4-state.json`
- `log-state.json`
- `health.json`
- `salts/`

## Lavori (cron del Core)

| Lavoro | Frequenza | Cosa fa |
|---|---|---|
| `log` | ogni ora | Legge le righe nuove del log |
| `nightly` | una volta al giorno | Salute del sito → Search Console → indicizzazione (indirizzi della sitemap pubblicata) → Bing → IndexNow → Google Analytics 4 (se collegato) |
| `audit` | ogni ora, invia una volta al giorno dalle 01:00 | Email di audit del giorno precedente all'Amministratore tecnico |

Dal pannello tecnico si può lanciare ogni lavoro subito.

## Audit giornaliero (0.6.0)

Ogni giorno dalle **01:00 ora italiana**, al primo passaggio del cron del Core (ogni ora al minuto 7), parte un'email di solo testo all'**Amministratore tecnico**. Contiene i dati del giorno precedente:
- visite;
- accessi totali dal log;
- bot e 404;
- Search Console, Bing e parole chiave seguite;
- salute del sito e velocità;
- errori dei lavori.

In testa c'è l'elenco «Da guardare».

L'invio passa dall'SMTP del Core (`$tps->mailAdmin`, Runtime 1.7) e il plugin non vede l'indirizzo. Se l'invio non riesce, si riprova all'ora successiva. Lo stato è in `plugin-data/tps-seo-manager/audit-state.json`. Nel pannello tecnico (SEO Manager → Audit giornaliero) c'è il pulsante «Invia adesso l'audit di ieri».

## Servizio per altri plugin

`seo.summary` restituisce i totali di traffico e di ricerca degli ultimi 28 giorni.

## Rimozione d'emergenza

Cancella o rinomina `backend/plugins/tps-seo-manager/` (FTP o File Manager di cPanel). Il sito pubblico non dipende dal plugin.

## Test

`php tps/plugins/tps-seo-manager/tests/PluginTest.php` (eseguito anche da `scripts/test-php.sh` in CI). Il test usa:
- un log Apache sintetico;
- un Google finto, che verifica la firma JWT;
- un sito statico di prova.
