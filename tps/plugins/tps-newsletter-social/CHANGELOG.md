# Changelog — TPS Newsletter e Social

## 0.3.0 — 01/01/2027
- Pannello tecnico: elenco degli iscritti (tutti, confermati, in attesa, cancellati) con ricerca e cancellazione dalla riga (password + codice). Sostituisce il modulo «Cancellazione su richiesta».
- **Invia di nuovo la conferma** a chi è in attesa, nel pannello tecnico e nella dashboard operativa: una volta ogni 24 ore, al massimo 3 volte per richiesta. Il consenso registrato non cambia e il link vale altri `confirm_days` giorni.
- **Cancellazione dal sito** (`action=unsubscribe_request`): indirizzo, email con il link, conferma. Risposta identica che l'indirizzo sia iscritto o no; l'email parte dopo la risposta. Antispam come l'iscrizione, 5 richieste l'ora per impronta IP, 3 email al giorno per indirizzo. Testi predefiniti it/en/pl, modificabili con `texts[lingua]['unsub_mail']`.
- Il vecchio link di conferma non riattiva più un indirizzo cancellato.
- **Iscrizioni mai confermate eliminate dopo 30 giorni** (`pending_days`) dal giro orario; i giorni ripartono con un reinvio. Confermati, cancellati ed ex iscritti non si toccano.
- Nuova tabella `service_mails` (si crea da sola).

## 0.2.3 — 01/01/2027
- Testi del pannello senza riferimenti al sito di origine.

## 0.2.2 — 01/01/2027
- Invio automatico: impostazione `moved` (es. `{"guide": "blog"}`) per una sezione che cambia directory. Gli articoli già noti prendono il nuovo indirizzo senza generare email e le email già programmate partono lo stesso.

## 0.2.1 — 08/12/2026
- Testata delle email con il **logo** del sito (configurazione `logo`: URL https di un PNG, `logo_width`), collegato alla home. Senza logo resta il nome del marchio in testo. Vale per conferma iscrizione, email automatiche, invii dal pannello e archivio online.

## 0.2.0 — 05/12/2026
- Dashboard operativa (Runtime 1.1): sezione **Newsletter** con email inviate e programmate (anteprima in iframe sandbox, Ferma, Invia subito, Elimina, Prova), editor **Nuova email** per lingua (testo semplice convertito in HTML sicuro), **Iscritti** (ricerca, filtri, pagine, cancellazione su richiesta). Permesso `newsletter.manage`.
- **Invio automatico di ogni nuovo contenuto** (`src/Auto.php`): sitemap + pagine già online, modello "articolo" per lingua con foto e UTM, attesa configurabile (uPakk: 2 ore), primo avvio senza email, invio fermato se la pagina sparisce.
- **Coda** a blocchi con il cron orario (`per_run`), una consegna per iscritto e campagna (tabella `deliveries`).
- **Archivio pubblico**: `action=leggi` e `action=archivio` (noindex), "Leggi online" e "Archivio" in ogni email.
- Configurazione unica: l'adattatore del Template restituisce la configurazione quando è incluso con `TPS_NEWSLETTER_CONFIG` (pannello e cron).
- Nuove tabelle SQLite: `campaigns`, `deliveries`, `known_pages`, `meta` (create da sole, nessuna migrazione dei dati esistenti).

## 0.1.0 — 03/12/2026
- Prima versione. Riunisce i pezzi sparsi di uPakk: API newsletter (`public/api/newsletter.php`, ora adattatore), connettore social (`backend/social/social-core.php`), regole dei canali (`backend/social/channels.json`), test social.
- Newsletter: stesso archivio SQLite, stessi link, stessi stati e stessa versione del consenso (nessuna migrazione dei dati).
- Pannello: sezioni Newsletter e Social, cancellazione su richiesta (password + TOTP), verifica dry-run dei pacchetti, servizio `newsletter.stats`.
