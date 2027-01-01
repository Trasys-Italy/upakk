# Handover — Newsletter uPakk → chat "Newsletter e social"

Data: 03/12/2026 (aggiornato lo stesso giorno: plugin TPS Newsletter e Social). Da: chat UPAKK (portale, TPS Core, tema). A: chat **Newsletter e social**, che da ora è responsabile della newsletter.
Repository: `edomea/upakk` (pubblico). Regole: [AGENTS.md](../AGENTS.md), [TPS rules](tps/TPS-CORE-SHARED-DEVELOPMENT-RULES.md); registro in [DEVELOPMENT-LOG](DEVELOPMENT-LOG.md).

## 1. Stato in una riga
**05/12/2026** — plugin 0.2.0 (richiesta del titolare): sezione **Newsletter nella dashboard operativa** (email inviate e programmate, editor "Nuova email", iscritti), **invio automatico di ogni nuovo contenuto** 2 ore dopo la pubblicazione, **archivio pubblico** (`?action=archivio`, `?action=leggi`). Dettagli §5.
**03/12/2026**: online il plugin TPS Newsletter e Social 0.1.0 (`main` @ `1d371a5`), consenso versione `2026-12-03`; PROVA di invio riuscita. Plugin da attivare nel pannello (Plugin → Attiva).
In produzione su www.upakk.com dal 02/12/2026: iscrizione con doppio consenso in 3 lingue attive (it, en, pl), conferma, cancellazione con un clic, invio delle novità da workflow GitHub. Funzionante; mancano SPF/DKIM e la protezione antispam è pronta ma spenta finché non si inseriscono le chiavi Turnstile.

## 2. Dove sta ogni pezzo
| Pezzo | Percorso | Note |
|---|---|---|
| Modulo di iscrizione | `tps/themes/tps-base/components/NewsletterForm.astro` | **componente del tema TPS** (comune a tutti i progetti): `<NewsletterForm lang source compact? />` |
| Pagina newsletter | `tps/themes/tps-base/views/Newsletter.astro` | gestisce `?stato=confermata|cancellata|scaduto|errore` dai link delle email |
| Testi del sito | `src/i18n/locales/<lingua>.json` → sezione `newsletter` (titoli, consenso, stati) | `consent` deve contenere la parola di `privacy`: diventa il link all'informativa |
| **Plugin TPS Newsletter e Social** | `tps/plugins/tps-newsletter-social/` → online in `backend/plugins/tps-newsletter-social/` | dal 03/12/2026: logica della newsletter (`src/Newsletter.php`, `src/http.php`), connettore social (`src/Social.php`, `channels.json`), sezioni *Newsletter* e *Social* del pannello. README del plugin |
| Servizio (API PHP) | `public/api/newsletter.php` → online in `/api/newsletter.php` | **adattatore** uPakk (configurazione e testi delle email in `upakkNewsletterConfig()`, `NL_CONSENT_VERSION`) verso il plugin; unico PHP fuori da `backend/` (il deploy lo verifica) |
| Dati | `~/upakk-private/www/newsletter.sqlite` (staging: `~/upakk-private/staging/`) | fuori dalla cartella pubblica; mai nel repository |
| Chiave per invio/statistiche | `~/upakk-private/www/newsletter.key` (0600) | scritta dal workflow "Pubblica sito vetrina"; derivata da `CPANEL_TOKEN` (`sha256("upakk-newsletter|"+token)`) |
| Sale per impronta IP | `~/upakk-private/www/newsletter.salt` | creato al primo uso |
| Riepilogo delle novità | `scripts/newsletter-digest.mjs` | ricette, articoli Calabria e racconti pubblicati dopo la data |
| Data ultimo invio | `newsletter/ultimo-invio.json` | aggiornata e committata dal workflow dopo un invio reale (oggi: 2026-11-30) |
| Workflow di invio | `.github/workflows/newsletter.yml` ("Newsletter - invia le novità") | PROVA / INVIA; venerdì 08:23 UTC solo se la variabile `NEWSLETTER_AUTO` = `si` |
| Antispam | TPS Security (`tps/plugins/tps-security`), servizio `newsletter` | il modulo chiede la site key a `?action=antispam` e carica Turnstile solo quando si inizia a scrivere |
| Informativa | `src/i18n/locales/*.json` → `privacyVetrina` (sezione newsletter) | va aggiornata se cambiano dati raccolti, fornitore di invio o finalità |

## 3. API (`/api/newsletter.php`)
- `POST action=subscribe` — `email`, `consent=1`, `lang`, `source`, campo trappola `website`, `cf-turnstile-response` (se l'antispam è attivo). Salva "pending" e invia l'email di conferma. Risposte `state`: `inviata`, `email`, `consenso`, `troppe`, `antispam`, `errore`.
- `GET action=confirm&t=` → conferma, redirect a `/<lingua>/newsletter/?stato=confermata`.
- `GET|POST action=unsubscribe&t=` → cancellazione (anche one-click RFC 8058 da `List-Unsubscribe-Post`).
- `POST action=unsubscribe_request` — `email`, `lang`, `website`, `cf-turnstile-response`. Se l'indirizzo è iscritto parte l'email con il link di cancellazione; la risposta (`cancellazione`) è la stessa per chiunque. Resta attiva anche con il plugin spento.
- `POST action=send` (header `X-Newsletter-Token`) — JSON `{subject:{it,en,pl}, html:{…}, text?:{…}, offset?, test?, test_to?, test_lang?}`; blocchi da 40 (`NL_BATCH`), risponde `next_offset`.
- `GET action=health|stats` (header `X-Newsletter-Token`) — conteggi per stato e lingua, ultimo invio.
- `GET action=antispam` — site key Turnstile se il servizio è attivo, altrimenti `null`.

Tabelle SQLite: `subscribers` (email, lang, status pending/confirmed/unsubscribed, token, source, `consent_version`, `consent_at`, `consent_ip_hash`, date), `attempts` (limite tentativi per impronta IP), `sends` (storico invii, prove comprese).

## 4. Consenso (prova GDPR)
- Doppio opt-in; casella **non** spuntata; versione del testo `consent_version` in `upakkNewsletterConfig()` (oggi `2026-12-03`, testi di tutte le versioni in [`newsletter/registro-consensi.md`](../newsletter/registro-consensi.md)) registrata con data e impronta IP (sale locale, IP in chiaro mai salvato).
- 03/12/2026: corretto il testo mostrato ("Ho letto l'.informativa privacy." → "Ho letto l'informativa privacy.", stesso difetto in en/pl). Solo punteggiatura, significato invariato: **versione del consenso non cambiata**. Se in futuro cambia il contenuto del consenso, aggiornare `NL_CONSENT_VERSION` e conservare il testo precedente nel registro.
- 03/12/2026 (decisione del titolare): il consenso indica "la newsletter di uPakk.com" al posto di "uPakk – Aloisio sas"; contenuto cambiato → nuova versione `2026-12-03`. Chi si è iscritto prima resta con la versione `2026-12-02`.
- Titolare del trattamento: uPakk – Aloisio sas (Trasys S.r.l. solo sviluppatore).

## 5. Invio: come si usa oggi
**Dal 05/12/2026 (plugin 0.2.0) — dashboard operativa → Newsletter** (permesso `newsletter.manage`: Amministratore Operativo, Marketing, Amministratore Tecnico):
- **Automatico**: ogni ora il cron del Core legge `sitemap.xml` e le pagine già online (ricette, calabria — percorsi compresi —, dispensa, blog; solo pagine `og:type=article` con dati Recipe/Article/BlogPosting). Ogni contenuto nuovo crea un'email con il modello "articolo" (foto, titolo, descrizione, pulsante, link con UTM) per lingua, programmata **2 ore dopo** (`auto.delay_hours`): nel frattempo si vede, si ferma o si invia subito. Al primo controllo i contenuti già online vengono solo registrati (nessuna email). Se la pagina sparisce durante l'attesa l'invio si ferma.
- **Manuale**: "+ Nuova email" (testo semplice: paragrafi, `## titolo`, `- elenco`, `**grassetto**`, `[link](https://…)`), salva → anteprima → prova a info@upakk.com → "Invia a tutti" (con conferma).
- **Coda**: `per_run` = 100 email per giro (cron orario + pulsante "Controlla … adesso"); ogni iscritto riceve ogni email una sola volta (tabella `deliveries`), nella sua lingua o in italiano.
- **Archivio**: nel pannello e pubblico (`/api/newsletter.php?action=archivio&l=it`, `?action=leggi&n=…`, noindex, senza link personali); ogni email ha "Leggi online" e "Archivio newsletter".
- Configurazione uPakk: `upakkNewsletterConfig()` in `public/api/newsletter.php` (pannello e cron la leggono includendo il file con `TPS_NEWSLETTER_CONFIG`).

**Riepilogo da GitHub (solo manuale, avvio del venerdì tolto il 05/12/2026)**:
1. Actions → "Newsletter - invia le novità" → `PROVA` (arriva solo a info@upakk.com in it, en, pl). Facoltativo `dal` = AAAA-MM-GG.
2. Se va bene, rilanciare con `INVIA`: blocchi da 40 con 30 s di pausa (limite email/ora del server condiviso).
3. Se non ci sono contenuti nuovi il workflow non invia nulla.
Invio con `mail()` di PHP da `info@upakk.com` (niente SMTP del Core, nessun fornitore esterno, costo zero).

## 6. Aperto / da fare (in ordine)
1. **SPF e DKIM per upakk.com** in cPanel (Email Deliverability): senza, le email rischiano lo spam. Lato titolare o con l'API cPanel.
2. **Antispam**: il titolare inserisce le chiavi Turnstile nel pannello TPS (Sicurezza) e attiva il servizio `newsletter`; poi provare un'iscrizione vera.
3. **Lingue es/fr** disattivate: i testi delle email (`NL_TEXT`) esistono solo per it/en/pl; prima di attivare es/fr aggiungerli e tradurre il digest.
4. **Invio automatico**: deciso dal titolare il 05/12/2026 — ogni nuovo contenuto, con 2 ore di attesa (plugin 0.2.0). La variabile `NEWSLETTER_AUTO` non serve più.
5. **Social**: il riepilogo può alimentare anche i post (`social` nei racconti, Studio campagne in `src/pages/studio/` e `src/social/`).
6. **Plugin "TPS Newsletter e Social" 0.1.0** (03/12/2026, chat Newsletter e social): fatto il primo passo, logica nel plugin comune `tps-newsletter-social` (removibile via FTP), pannello iscritti/invii/social, permessi `newsletter.manage`/`social.manage`. Da fare: attivarlo nel pannello di www.upakk.com (pagina Plugin → Attiva), SMTP cifrato del Core al posto di `mail()` (serve `mail()` nel runtime), permessi nel catalogo RBAC, invio dal pannello, pubblicazione social reale.

## 7. Regole da rispettare
- Prima di cambiare codice: dichiarare repository, branch, SHA, piano e impatti (§15); dopo, aggiornare DEVELOPMENT-LOG e HANDOVER.
- Nessun indirizzo, iscritto, chiave o backup nel repository (pubblico). La chiave di invio non si stampa mai nei log (`::add-mask::`).
- Modifiche al modulo o alla pagina newsletter = modifiche al **tema TPS**: devono passare "HTML identico" (o etichetta `cambia-html` se il cambio è voluto) e il workflow "Tema TPS"; aggiornare `CHANGELOG.md` del tema.
- Pubblicazione del portale con backup obbligatorio prima dell'aggiornamento; budget extra zero.
