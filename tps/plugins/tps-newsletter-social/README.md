# TPS Newsletter e Social (`tps-newsletter-social`)

Plugin comune TPS per la **newsletter con doppio consenso** e l'**integrazione con i canali social** (Instagram, Facebook, TikTok, WhatsApp).
Versione 0.3.0 (01/01/2027; 0.1.0 del 03/12/2026), API `twc-plugin-api-1`. Sorgente master: `edomea/upakk` → `tps/plugins/tps-newsletter-social/`.

## Cosa contiene

| File | Ruolo |
|---|---|
| `src/Newsletter.php` | Classe `TpsNewsletter`: iscrizione "pending", email di conferma, conferma (scade dopo 7 giorni), cancellazione (link e one-click RFC 8058), limite di 5 tentativi l'ora per impronta IP, invio a blocchi con `List-Unsubscribe`, statistiche, storico invii. SQLite in cartella privata; IP mai in chiaro (impronta con sale locale). |
| `src/http.php` | API pubblica `tpsNewsletterHandle()` (funzione pura, testata) e `tpsNewsletterEmit()`. Contratto del modulo del tema: `subscribe`, `confirm`, `unsubscribe`, `unsubscribe_request`, `send`, `health`/`stats`, `antispam`. |
| `src/Social.php` | Connettore social: validazione del pacchetto `upakk.social-package/1` del Social Studio, impronta di revisione, chiavi idempotenti, piano di richieste **in dry-run** (nessuna rete, nessun token). |
| `channels.json` | Regole dei canali condivise con il Social Studio (Astro): limiti tecnici e consigliati, formati, parole vietate. |
| `src/plugin.php`, `src/panel.php` | Entrypoint del TPS Plugin Runtime: sezioni *Newsletter* e *Social* del pannello, azioni, servizio `newsletter.stats`. |

## Dashboard operativa → Newsletter (0.2.0)

- **Email inviate e programmate**: archivio e coda, anteprima, Ferma, Invia subito, Elimina (bozze e fermate mai consegnate), Prova al mittente.
- **Nuova email**: oggetto e testo per lingua (la prima obbligatoria); formato semplice convertito in HTML sicuro (`TpsNewsletter::markdownLite`).
- **Iscritti**: ricerca, filtri per stato e lingua, 50 per pagina, cancellazione su richiesta.
- **Invio automatico** (`src/Auto.php`, configurazione `auto` del Template): ogni contenuto nuovo trovato in `sitemap.xml` (pagina `og:type=article` con dati Recipe/Article/BlogPosting/NewsArticle sotto uno dei prefissi configurati) crea un'email con il modello "articolo", programmata dopo `delay_hours`. Primo avvio: i contenuti esistenti vengono solo registrati.
- **Coda**: cron orario del Core (`tools/cron.php`) e pulsante del pannello, `per_run` email per giro.
- **Archivio pubblico**: `api/newsletter.php?action=archivio&l=<lingua>` e `?action=leggi&n=<id>&l=<lingua>` (noindex, senza link personali).

## Pannello tecnico (dopo *Attiva* nella pagina Plugin)

- **Newsletter** (`newsletter.manage`): confermati / in attesa / cancellati, confermati per lingua, ultimi invii (prove comprese), **cancellazione** di un iscritto (password + TOTP). Dalla 0.3.0 elenca gli indirizzi, con ricerca, reinvio della conferma e cancellazione dalla riga.
- **Social** (`social.manage`): regole dei canali e **verifica in dry-run** di un pacchetto esportato dal Social Studio, con le richieste che verrebbero inviate.
- Servizio `newsletter.stats` per altri plugin (es. dashboard SEO): solo conteggi.

I permessi `newsletter.manage` e `social.manage` non sono ancora nel catalogo RBAC del Core: finché non vengono aggiunti valgono solo per l'Amministratore Tecnico (regola del runtime v1).

## Come lo usa un Template

L'API pubblica non passa dal runtime (che carica i plugin solo nel pannello): il Template ha un **adattatore** con la sola configurazione del progetto, che include `src/http.php`. Per uPakk è `public/api/newsletter.php`:

```php
require_once $pluginSrc . '/http.php';
$nl = new TpsNewsletter(['dir' => …, 'base' => 'https://www.example.com', 'env' => 'www', 'from' => 'info@…', 'from_name' => …,
  'brand' => …, 'accent' => '#b3261e', 'consent_version' => 'AAAA-MM-GG', 'langs' => ['it', …], 'pages' => ['it' => '/newsletter/', …],
  'texts' => ['it' => ['subject','hello','body','button','ignore','footer','unsub'], …], 'batch' => 40]);
tpsNewsletterEmit(tpsNewsletterHandle($nl, $request, ['site_key' => fn() => …, 'verify' => fn($response, $ip) => …]));
```

**Interruttore (03/12/2026):** l'adattatore legge lo stato del plugin nel Core con `TwcRuntime::isEnabled(<privato>, 'tps-newsletter-social')`. Con il plugin spento (o in quarantena, o mai attivato) risponde ad `action=status` con `{"enabled":false}` e a tutte le altre azioni con `{"state":"disattivo"}`, tranne `unsubscribe`: la cancellazione resta sempre possibile. Il modulo del tema (0.4.0) compare solo con `enabled:true`. Il workflow d'invio salta l'invio senza errori.

Il pannello trova l'archivio in `<privato>/newsletter.sqlite`, oppure, se il Core gira come `production`, nella cartella sorella `www` (layout uPakk).

## Sicurezza e rimozione d'emergenza

- Cartella non raggiungibile dal web (`.htaccess`); chiave di invio solo in cartella privata 0600; nessun indirizzo, chiave o backup nel repository.
- **Rimozione**: cancellare o rinominare `backend/plugins/tps-newsletter-social/` via FTP o File Manager di cPanel. Il pannello e gli altri plugin continuano a funzionare; l'API pubblica risponde `{"state":"errore"}` (503) e il modulo del sito mostra l'errore; i dati restano nella cartella privata. Alla pubblicazione successiva il plugin torna.
- Social: la pubblicazione reale è **bloccata** (`socialDispatch(..., live: true)` fallisce sempre) finché non ci sono app Meta/TikTok approvate, token cifrati nella configurazione privata, coda idempotente con audit e autorizzazione del titolare (vedi `docs/social-tool.md`).

## Fuori dal plugin (parti del Template)

- Modulo e pagina: tema TPS, `tps/themes/tps-base/components/NewsletterForm.astro` e `views/Newsletter.astro`.
- Riepilogo delle novità e invio: `scripts/newsletter-digest.mjs`, workflow `.github/workflows/newsletter.yml`, `newsletter/ultimo-invio.json` (dipendono dai contenuti di uPakk).
- Social Studio e campagne: `src/pages/studio/`, `src/social/`, `src/content/campagne/`.

## Test

`tests/NewsletterTest.php` (logica e contratto HTTP), `tests/CampaignTest.php` (campagne, coda, archivio, invio automatico), `tests/PluginTest.php` (attivazione nel runtime, sezioni, azioni, servizio, doppia esecuzione), `tests/SocialTest.php` (connettore). Eseguiti da `scripts/test-php.sh` nella CI.

## Prossimi passi

1. SMTP cifrato del Core al posto di `mail()` quando il runtime offrirà `mail()` ai plugin.
2. Sezioni nel pannello operativo (marketing) quando il runtime le supporterà; permessi nel catalogo RBAC.
3. Invio della newsletter dal pannello (oggi dal workflow GitHub).
4. Pubblicazione social reale, canale per canale, dopo le app approvate.
