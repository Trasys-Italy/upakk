# Changelog — TPS SEO Manager

## 0.8.2 — 02/01/2027 (segnalazione #209)

- **Modulo «Aggiungi parole chiave» anche nel pannello tecnico.** Dal 17/12/2026 (0.6.0) la sezione SEO del pannello tecnico era in sola lettura: il modulo c'era solo nel pannello operativo. Ora l'Amministratore tecnico aggiunge, segue e toglie le parole chiave con le stesse regole.
- Con una pagina obiettivo il modulo usa le regole di `track`: una parola già seguita senza pagina viene collegata; una già seguita per un'altra pagina non cambia e compare come conflitto con la sua pagina, invece di contare fra le «già seguite».

## 0.8.1 — 01/01/2027 (segnalazione #199)

- Google Analytics 4: evento `newsletter_signup` quando un visitatore invia l'iscrizione alla newsletter, con il punto del sito (`form_name`) e mai l'indirizzo. Solo con il consenso. Conta le richieste, prima della conferma via email, e non entra nei contatti. Richiede il tema 0.6.4.

## 0.8.0 — 01/01/2027 (segnalazione #197)

- **SEO → Panoramica: riquadri Google Analytics 4** con sessioni, utenti, canale principale, contatti (moduli, telefono, email, WhatsApp) e ultimo aggiornamento. Stessi numeri della scheda Analytics → Google Analytics, con il collegamento al dettaglio. Se GA4 non è collegato, non ha ancora dati o non ha visite con consenso nel periodo, il riquadro lo dice.
- **Indicizzazione: il controllo legge la sitemap pubblicata in quel momento**, non più l'elenco dell'ultimo controllo della salute del sito. Dopo un cambio di directory (da `/guide/` a `/blog/`) gli indirizzi vecchi escono subito dal conteggio, anche con il comando manuale e anche se Google risponde con un errore; i nuovi si controllano per primi.
- **Velocità: pagine scelte dal sito, non più quelle di uPakk.** Le sezioni erano scritte fisse (`/ricette/`, `/dispensa/`, `/calabria/`) e sugli altri siti la misura si fermava su pagine inesistenti. Ora si misurano la home, le 3 sezioni con più pagine nella sitemap e le pagine più viste.

## 0.7.1 — 01/01/2027 (correzione preparata il 22/12 come 0.6.5)

- **Correzione dell'incidente del lotto 1 SEO.** Costruito dentro la transazione di una richiesta all'editor, il SEO Manager creava la tabella `server_errors` (schema 4, 0.6.2). Su MySQL il CREATE TABLE ha chiuso la transazione con un commit implicito e la richiesta è finita con «There is no active transaction».
- Ora il costruttore non esegue CREATE/ALTER quando c'è una transazione aperta: gli schemi mancanti si creano alla costruzione successiva, fuori transazione.
- Il servizio `seo.keywords` costruisce il SEO Manager quando viene risolto, cioè prima della transazione (`content-run.php`).

## 0.7.0 — 31/12/2026

- **Google Analytics 4** (segnalazione #183), nuovo riquadro nel pannello tecnico → SEO Manager:
  - collegamento in sola lettura (`analytics.readonly`) con OAuth 2.0 o account di servizio; si può riusare quello di Search Console senza incollare di nuovo il JSON;
  - campo con l'ID numerico della proprietà; password e Authenticator per collegare, cambiare, scollegare; credenziali cifrate nella cartella privata (0600); collegamenti e scollegamenti nel registro dei lavori;
  - raccolta notturna con una sola chiamata alla Data API (sessioni, utenti, canali, sorgente/mezzo, pagine di ingresso, interazione, eventi); il primo giro scarica un anno; il comando manuale non richiama Google prima di 10 minuti;
  - i parametri degli indirizzi non si salvano; cambiando proprietà i dati della precedente si cancellano.
- **Analytics → Google Analytics**: nuova scheda con contatti, canali, sorgenti, pagine di ingresso ed eventi.
- **Misurazione sul sito** in Basic Consent Mode, spenta finché non la si attiva: `public/api/ga4.php` e `assets/ga4-consent.js`. Prima di «Accetta» nessuna richiesta a Google; solo in produzione. Eventi: `generate_lead`, `click_phone`, `click_email`, `click_whatsapp`.
- Rotta `ga4-summary` dell'API di lettura con dati veri (`backend/analytics-api-core.php`).
- **Riportate dal sito Trasys** le differenze locali, così tutti i siti usano lo stesso plugin: nome del sito al posto di «uPakk» nei testi (`brand` o `project` in `backend/site.php`), lingue del sito da `langs`, adozione della chiave IndexNow già pubblicata, blocco delle letture contemporanee del log.
- Tabelle nuove `ga4_days` e `ga4_rows` (schema 5), create al bisogno e fuori dalle transazioni: MySQL chiude la transazione a ogni `CREATE TABLE`.

## 0.6.4 — 22/12/2026

- **API di lettura per gli agenti (Muse, Claude)**: nel pannello tecnico → SEO Manager il nuovo riquadro genera, ruota e revoca la chiave Bearer dell'endpoint del Core `backend/analytics-api.php`. Genera e revoca chiedono la riautenticazione.
  - La chiave si vede una sola volta, intera, in un campo a tutta larghezza con pulsante «Copia la chiave». Stile e script sono negli asset del plugin (`assets/seo.css`, `assets/seo-key.js`), compatibili con la CSP del pannello.
  - Resta in sessione per 10 minuti; sul server resta solo l'hash. L'«ID chiave» indicato nel riquadro non è la chiave.
- Portato da Trasys (scheda D1, 0.5.8) con host del sito e prefisso della chiave presi da `backend/site.php`.

## 0.6.3 — 22/12/2026

- **Servizio `seo.keywords`** per gli altri componenti: `list` (parole seguite) e `track` (seguire parole per una pagina).
- Lo usa la nuova operazione `track` delle richieste all'editor del Core: quando Claude crea o aggiorna una pagina, le parole chiave scelte entrano nella dashboard SEO nella stessa transazione, con autore `claude`.
- Regole di `track`: parola nuova aggiunta; parola già seguita senza pagina collegata alla pagina indicata; parola già seguita per un'altra pagina **non cambiata** e restituita come conflitto.
- Normalizzazione di parole e pagina obiettivo in un solo punto (`TpsSeoManager::normalizeKeyword()` e `normalizeTarget()`), usata anche dal modulo «Aggiungi» del pannello: comportamento invariato.

## 0.6.2 — 21/12/2026

- **Audit email: errori 5xx divisi per codice e percorso.** Nuova tabella `server_errors` (schema 4, creata al bisogno): ogni risposta 5xx del log si registra per giorno, codice HTTP e percorso senza query string. Nell'email, sotto gli accessi totali, compaiono i principali percorsi in errore con conteggi.
- Il **503 dell'endpoint analytics** (`/backend/analytics-api.php`, chiave non ancora generata) è etichettato «atteso» e non fa scattare l'avviso «Da guardare»; gli altri 5xx restano segnalati.

## 0.6.1 — 18/12/2026

- **Search Console via OAuth 2.0** come piano B all'account di servizio. Portato da Trasys (0.5.6, commit `8068cef` di `edomea/trasys`).
  - Client OAuth di tipo applicazione web e ambito `webmasters.readonly`, cioè sola lettura.
  - Accesso offline con PKCE e `state` monouso, con controllo della proprietà.
  - Refresh token cifrato e rinnovato in automatico.
  - Nuovo file del Core `backend/seo-oauth-return.php`: fa da tramite al ritorno da Google, senza sessione, per mantenere il cookie Strict del pannello. Il collegamento si completa nella sessione dell'Amministratore tecnico.
  - L'account di servizio resta supportato. Se ci sono entrambi si usa OAuth.
- Nessun cambio di configurazione su uPakk, che resta collegato con l'account di servizio.

## 0.6.0 — 17/12/2026

- **Accessi totali dal log**: nuova scheda «Accessi totali (log)» nella sezione Analytics. Conta ogni riga valida del log di Apache, senza filtri, divisa per tipo (pagine viste da persone, file delle pagine, bot e crawler, squadra, pannello `/backend`), per esito (2xx, 3xx, 4xx, 5xx) e per byte inviati. Mostra anche gli indirizzi diversi del giorno (impronta col sale del giorno, nessun IP salvato) e l'andamento giornaliero.
- Tabelle nuove `hits` e `hits_days`, create al bisogno (schema 3, nessun «Aggiorna database»).
- Siti già attivi: le righe del log lette prima della 0.6.0 si rileggono **solo per i totali**, a blocchi, senza contare due volte le visite.
- **Audit giornaliero via email** all'Amministratore tecnico. Parte ogni giorno dalle 01:00 ora italiana, al primo passaggio del cron del Core, con i dati del giorno precedente: visite, canali, fonti, pagine; accessi totali dal log; bot; 404; Search Console (ultimo giorno disponibile, ricerche, parole chiave seguite, indicizzazione); Bing; salute del sito; velocità; errori dei lavori. In testa c'è l'elenco «Da guardare».
  - Invio con l'SMTP del Core tramite `$tps->mailAdmin()` (Runtime 1.7): il plugin non vede l'indirizzo.
  - Se l'invio fallisce, si riprova all'ora successiva.
  - Nel pannello tecnico c'è il pulsante «Invia adesso l'audit di ieri». Nuova capacità richiesta: `mail`.
- **Pannello tecnico**: oltre a «SEO Manager» ci sono le sezioni «Analytics» e «SEO», con le stesse dashboard dell'Amministratore operativo, in sola lettura. Decisione del titolare: dashboard visibili a entrambi gli amministratori.

## 0.5.3 — 05/12/2026
- **PageSpeed anche da desktop**: ogni pagina viene misurata da mobile e da desktop.
- Scheda *Velocità*:
  - indicatori separati per mobile e desktop;
  - andamento con due linee;
  - tabella di confronto per pagina (📱/🖥: prestazioni, LCP, CLS, TBT).
- La colonna `device` si aggiunge da sola alla tabella `psi`; le misure precedenti restano mobile.

## 0.5.2 — 05/12/2026
- **Bing**: se nell'account il sito compare senza www (proprietà di dominio importata da Search Console) o viceversa, il plugin lo adotta da solo e aggiorna *Sito su Bing*.
- **IndexNow**:
  - invii a lotti di 40 indirizzi; il resto parte le notti seguenti;
  - con HTTP 429 (sito nuovo) le pagine restano in coda, con un messaggio chiaro.

## 0.5.1 — 05/12/2026
- Pannello tecnico riordinato: ogni fonte (log, Search Console, Bing, PageSpeed, IndexNow, salute del sito) è un riquadro a scomparsa.
  - Accanto al nome compare lo stato (collegato / non collegato / errore), con icona e colore.
  - Dentro ci sono istruzioni, chiave, impostazioni e comandi della sola fonte.
- L'esito dell'ultimo tentativo resta scritto nel riquadro della fonte, anche dopo il ricaricamento della pagina.
- Chiavi incollate ripulite da spazi e caratteri invisibili. Messaggi d'errore di Bing più chiari (HTTP, messaggio di Bing, server non raggiungibile). Tolto l'eventuale BOM dalle risposte di Bing.

## 0.5.0 — 05/12/2026
- **Bing Webmaster Tools** (chiave API cifrata): clic, impressioni, ricerche e pagine su Bing, che è anche il motore di ChatGPT Search e Copilot. Nuova scheda *Bing e Copilot*.
- **IndexNow**: ogni notte segnala a Bing, Yandex, Seznam e Naver solo le pagine nuove, cambiate o tolte (impronta del contenuto). La chiave pubblica `<chiave>.txt` nella radice del sito viene riconosciuta da sola.
- **PageSpeed Insights** (chiave API cifrata): prestazioni, SEO, accessibilità, buone pratiche e Core Web Vitals da mobile, una volta a settimana su home, sezioni e pagine più viste. Nuova scheda *Velocità*.
- **AI e backlink**:
  - crawler AI e visite arrivate dalle AI, dal log del server;
  - rapporti OpenSEO importati dalla cartella `imports/` (backlink ogni mese; visibilità AI solo su decisione del titolare);
  - collegamento ad *AI Performance* di Bing.
- **Pubblico**: iscritti alla newsletter (servizio `newsletter.stats`) e campagne UTM ("sorgente · campagna") in Analytics.
- Panoramica SEO con le altre fonti: Bing, velocità mobile, AI, siti che linkano.
- Tabelle nuove create al bisogno (`bing_days`, `bing_rows`, `psi`): non serve "Aggiorna database".

## 0.4.0 — 05/12/2026
- **Visite della squadra escluse** dal traffico. Chi apre il pannello (`/backend`) da un indirizzo, quel giorno non conta come visitatore da quell'indirizzo, su qualunque dispositivo.
  - L'indirizzo è conservato solo come impronta con il sale del giorno, come per i visitatori.
  - Alla prima lettura dopo l'aggiornamento i conteggi del traffico vengono ricalcolati rileggendo il log da capo.
- **Foglio di stile con l'impronta nell'indirizzo**: dopo un aggiornamento il browser non usa più la versione vecchia salvata.
- Asse dei grafici con tacche intere per i conteggi piccoli.

## 0.3.0 — 05/12/2026
- Nuovo aspetto del cruscotto, su richiesta del titolare:
  - testata sfumata con schede e periodo;
  - riquadri con colore e icona propri, variazioni in etichette colorate, tendenza come area sfumata;
  - grafici ad area con curve morbide;
  - anelli per salute SEO e pagine indicizzate;
  - canali, dispositivi e lingue con icona e barra colorata;
  - tabelle più ariose.
- Tutto resta SVG e CSS disegnati dal server (CSP del pannello rispettata), con colori validati in tema chiaro e scuro.

## 0.2.0 — 05/12/2026
- **Cruscotto grafico** in cima ad Analytics e alla Panoramica SEO:
  - riquadri con numero grande, variazione e tendenza;
  - barra segmentata per la provenienza delle visite e per la posizione delle parole chiave;
  - misure per dispositivi, lingue e paesi;
  - punteggio di salute SEO su 100 e pagine indicizzate, con stato (icona ed etichetta, mai il solo colore).
- Colori validati per daltonismo, in tema chiaro e scuro.
- Grafici a scala unica: clic e impressioni in due grafici separati. Bersagli più grandi per i tooltip.
- **Lavori avviati dal pannello limitati a 20 secondi**; dal pannello si controllano 8 pagine dell'indicizzazione, le altre le fa il cron.
  - Prima il controllo di 40 pagine durava circa 5 minuti: il server rispondeva 504 e la sessione restava bloccata fino alla fine.
- Timeout delle chiamate a Google ridotti (25 s, connessione 10 s).

## 0.1.0 — 05/12/2026
- Prima versione.
- **Analytics** (pannello operativo): traffico dai log di Apache del server.
  - Nessun cookie, nessuno script nelle pagine, nessun IP salvato.
  - Visitatori unici, pagine viste, canali e fonti (ricerca, AI, social, email, siti esterni), pagine, lingue, dispositivi.
  - Crawler dei motori e delle AI, pagine non trovate (404).
- **SEO** (pannello operativo): dati di Google Search Console con account di servizio.
  - Clic, impressioni, CTR e posizione media; ricerche e pagine principali.
  - Ranking delle parole chiave seguite, con i suggerimenti.
  - Opportunità: posizioni 4–20, CTR basso, pagine senza impressioni o non visitate da Googlebot, redirect da creare.
  - Stato di indicizzazione (URL Inspection API) e salute SEO delle pagine pubblicate.
  - Registro delle modifiche di SEO Autopilot e della redazione.
- **SEO Manager** (pannello tecnico): collegamento a Search Console, verifica del log, impostazioni, aggiornamento manuale dei dati.
- Cron: log ogni ora; salute del sito, Search Console e indicizzazione una volta al giorno.
