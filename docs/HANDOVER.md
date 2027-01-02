# Handover UPAKK

Ultimo aggiornamento: 01/01/2027 (attivazione con activation-key.txt, in attesa di approvazione). Regole: [AGENTS.md](../AGENTS.md) e [TPS Core Shared Rules v1.2](tps/TPS-CORE-SHARED-DEVELOPMENT-RULES.md). Registro: [DEVELOPMENT-LOG](DEVELOPMENT-LOG.md). Priorità: [ROADMAP](ROADMAP.md).

## Parole chiave dal pannello tecnico: SEO Manager 0.8.2 — 02/01/2027
- **Problema (segnalazione #209)**: il modulo «Aggiungi parole chiave» c'era solo nel pannello operativo; la sezione SEO del pannello tecnico era in sola lettura dal 17/12/2026 (0.6.0). Non era stato rimosso.
- **Fatto (branch `claude/project-thread-fbv8xs`, unione approvata dal titolare il 02/01/2027)**: modulo anche nel pannello tecnico, conflitti segnalati; dopo l'azione di un plugin il Core torna alla scheda di partenza.
- **Prossimo punto di ripartenza**: unire questa PR, poi quella di `Trasys-Italy/trasys`, che attiva anche `track`; poi inserire le 34 parole della segnalazione.

## Redirect 301 delle sezioni spostate nel Core — 02/01/2027
- **Fatto (segnalazione #206, branch `claude/project-thread-ln9q5i`, da unire solo con l'ok del titolare)**: `TpsPagePublisher::movedRules()` scrive i 301 da `moved_sections` (`backend/site.php`) per ogni sito TPS. Su uPakk non c'è nessuna sezione spostata: nessun effetto.
- **Prossimo punto di ripartenza**: unire questa PR, poi quella di `Trasys-Italy/trasys` (pubblica www.trasys.it, contiene anche le segnalazioni #207 e #208).

## Articoli online subito, senza GitHub: tema 0.6.5 — 02/01/2027
- **Problema (segnalazione #204)**: `contenuti-pubblica.yml` è programmato ogni 10 minuti, ma GitHub lo avvia ogni 3-9 ore. Gli articoli approvati restavano 404 per ore.
- **Fatto (branch `claude/project-thread-8h8ru4`, da unire solo con l'ok del titolare)**: il Core scrive da solo articolo, elenco del blog, home con gli ultimi articoli e sitemap anche nei siti con viste proprie; prima di ogni pubblicazione `scripts/content-pages-check.php` confronta i contenuti veri con Astro. Acceso su Trasys (`core_pages`), spento su uPakk. Dettagli: [tps/EDITOR-FASE2.md](tps/EDITOR-FASE2.md).
- **Prossimo punto di ripartenza**: unire questa PR, poi quella di `Trasys-Italy/trasys` (pubblica www.trasys.it); il primo articolo di Muse deve rispondere 200 subito dopo l'approvazione. Ricette, Dispensa e Articoli Calabria di uPakk passano ancora da GitHub.

## Riquadro newsletter a fine articolo: tema 0.6.4, SEO Manager 0.8.1 — 01/01/2027
- **Fatto (segnalazione #199, PR #201, Trasys PR #50; branch `claude/project-thread-xnxq0q`, sopra `claude/project-thread-xj3vbk`, da unire solo con l'ok del titolare)**: riquadro in fondo a ogni articolo di `/blog/`, nascosto a chi ha già confermato da quel browser; evento GA4 `newsletter_signup` con il consenso.
- **Prossimo punto di ripartenza**: unire la PR #198, poi questa, poi quella di Trasys (pubblica www.trasys.it); verificare online un articolo e un'iscrizione vera con AntiSpam acceso.

## SEO Manager 0.8.0: GA4 in Panoramica e indicizzazione dalla sitemap — 01/01/2027
- **Richiesta del titolare** (segnalazione #197), da propagare a tutti i siti TPS.
- **Fatto (branch `claude/project-thread-xj3vbk`, da unire solo con l'ok del titolare)**: riquadri Google Analytics 4 in SEO → Panoramica; il controllo dell'indicizzazione legge la sitemap pubblicata e toglie subito gli indirizzi vecchi.
- **Prossimo punto di ripartenza**: unire questa PR, poi quella di `Trasys-Italy/trasys` (che pubblica www.trasys.it). Anche la misura della velocità sceglie le pagine dalla sitemap, non più dalle sezioni di uPakk.

## Newsletter 0.3.0: elenco iscritti, reinvio, cancellazione dal sito — 01/01/2027
- **Fatto (PR #196, Trasys PR #47; branch `claude/project-thread-eug3sl`, approvata dal titolare il 01/01/2027)**: plugin `tps-newsletter-social` 0.3.0 (elenco degli iscritti nel pannello tecnico, reinvio della conferma, cancellazione dalla riga, cancellazione dal sito con conferma via email) e tema 0.6.3 («Cancellati quando vuoi» nel riquadro). Il link di cancellazione era già in tutte le newsletter.
- **Prossimo punto di ripartenza**: unire questa PR, poi quella di `Trasys-Italy/trasys` (pubblica www.trasys.it); provare dal vivo una cancellazione con un indirizzo proprio. Le iscrizioni mai confermate si eliminano da sole dopo 30 giorni.

## TPS Security 1.1.0: un solo salvataggio, link a Cloudflare, registro chiuso — 01/01/2027
- **Fatto (branch `claude/project-thread-ft25je`, sopra `claude/project-thread-84bc0c`, da unire solo con l'ok del titolare)**: chiavi, domini e servizi AntiSpam in un solo modulo con una sola conferma; link a Cloudflare Turnstile; «Registro sicurezza» chiuso all'apertura. Le chiavi già salvate restano valide.
- **Prossimo punto di ripartenza**: unire questa PR (contiene anche Foto 0.2.0), poi quella di `Trasys-Italy/trasys`, che pubblica www.trasys.it; provare dal vivo un salvataggio con chiavi vere.

## TPS Security 1.2.0: solo moduli collegati — 01/01/2027
- **Fatto (branch `claude/project-thread-ft25je`, da unire solo con l'ok del titolare)**: `antispam_services` in `backend/site.php`; il pannello non lascia accendere servizi senza un modulo. Su uPakk restano login, recupero password, attivazione e newsletter.
- **Prossimo punto di ripartenza**: unire questa PR, poi quella di `Trasys-Italy/trasys` che collega il modulo contatti.

## Foto 0.2.0: correzione degli errori e SVG — 01/01/2027
- **Fatto (branch `claude/project-thread-84bc0c`, da unire solo con l'ok del titolare)**: correttore degli errori foto portato da Trasys nel master (chiude la scheda D4) e misure degli SVG dal `viewBox`. Correzione automatica spenta all'inizio su uPakk.
- **Prossimo punto di ripartenza**: unire la PR del master, poi quella di `Trasys-Italy/trasys` (pubblica www.trasys.it); dopo, Foto → «Controlla le pagine adesso». Fotovoltaico Pro prende il plugin quando passa al Core del master.

## Attivazione con activation-key.txt e nuovi siti — 01/01/2027
- **Fatto (branch `claude/project-thread-1tgm2g`, da unire solo con l'ok del titolare)**: rifatta la PR #148 sul master di oggi. Guida: [tps/ATTIVAZIONE.md](tps/ATTIVAZIONE.md). Chiuse senza unirle le PR #4, #5 e #7 (Lead Hunter: da rifare come plugin se servirà, rami conservati).
- **uPakk**: nessun effetto sull'accesso attuale, l'amministratore esiste già.
- **Prossimo punto di ripartenza**: ok del titolare; poi Trasys può prendere `activation-key.php` dal master al posto della sua variante (scheda D5). Non provata l'installazione reale di un altro sito su cPanel.

## Directory comune /blog/ e ruoli — 01/01/2027
- **Richiesta del titolare**: una directory comune per gli articoli, ruoli definiti e regole comuni, redirect per i motori di ricerca.
- **Fatto (branch `claude/project-thread-tawhbt`, da unire solo con l'ok del titolare)**: [tps/RUOLI-E-REGOLE.md](tps/RUOLI-E-REGOLE.md); bozze di tipo `blog` sempre in `/blog/<slug>/`; rotte EN/PL/ES/FR del blog in `/blog/` (anche in `tps-starter`); newsletter 0.2.2 con `moved`.
- **Prossimo punto di ripartenza**: unire la PR #187, poi la #42 di `Trasys-Italy/trasys` (che pubblica www.trasys.it). Solo dopo la pubblicazione di uPakk ha senso generare la chiave delle bozze su uPakk.

## Copertine degli articoli di Muse — 01/01/2027
- **Problema**: l'API delle bozze metteva la copertina in fondo all'articolo e accettava nel testo immagini inesistenti; su Trasys sei articoli risultano con la foto rotta.
- **Fatto (branch `claude/project-thread-tawhbt`, da unire solo con l'ok del titolare)**: `backend/content/content-body.php`, guida in [tps/BOZZE-DA-APPROVARE.md](tps/BOZZE-DA-APPROVARE.md). Nessun effetto sulle pagine di uPakk, che non ha articoli in `/blog/`.
- **Prossimo punto di ripartenza**: unire la PR del master, poi quella di `Trasys-Italy/trasys`, che pubblica e corregge i sei articoli.

## Google Analytics 4 nel SEO Manager 0.7.0 — 31/12/2026
- **Decisione del titolare**: aggiornare il master e poi tutti i siti TPS, a partire da Trasys (segnalazione #183).
- **Fatto (branch `claude/project-thread-1tgm2g`)**: collegamento GA4 in sola lettura, raccolta notturna, scheda Analytics → Google Analytics, rotta `ga4-summary`, misurazione sul sito in Basic Consent Mode (spenta all'inizio). Guida: [tps/SEO-PROVIDER-SETUP.md §9](tps/SEO-PROVIDER-SETUP.md).
- Il plugin contiene ora anche le differenze nate su Trasys: i siti copiano la cartella del master senza modifiche locali. Nomi e lingue vengono da `backend/site.php` (`brand`, `langs`).
- **uPakk**: misurazione spenta. Prima di attivarla va aggiornata l'informativa privacy (it, en, pl), che oggi dichiara che non ci sono cookie di analisi.
- **Da provare dal vivo**: nessun collegamento reale a Google è stato fatto; i test usano un Google simulato.
- **Prossimo punto di ripartenza**: allineamento di Trasys, collegamento della proprietà da parte del titolare, verifica di `ga4-summary` da parte di Muse; poi gli altri siti TPS.
- **Fotovoltaico Pro** (`main` @ `b31a6b1`, controllato il 31/12/2026): ha un Core precedente, senza Plugin Runtime, SEO Manager né API di lettura. GA4 arriva solo dopo la migrazione al Core del master e al tema TPS, lavoro a parte. **IperNatura**: nessun repository visibile dall'account.

## Master editor e segnalazioni — 30/12/2026
- **Decisione del titolare**: il repository master lo modifica solo il master editor (Claude, progetto UPAKK); gli altri provider lasciano segnalazioni (Issue "Segnalazione") e chiedono a lui l'allineamento dei siti TPS. Social: tutto a Muse, tramite l'iscrizione alla newsletter.
- **Fatto (branch `governance/master-editor`)**: regola in AGENTS.md §0-bis, `docs/tps/MASTER-EDITOR.md`, modulo `.github/ISSUE_TEMPLATE/segnalazione.yml`, controllo `.github/workflows/master-editor.yml`; dopo il merge, ruleset "Master editor" su `main` (PR + controllo verde, eccezione per GitHub Actions).
- **Da fare dal titolare**: togliere l'accesso in scrittura a `upakk` agli altri provider (app e token GitHub), lasciando app Claude e titolare.
- **Interruttori bozze (branch `feature/auto-approvazione-interruttore`)**: Auto-approvazione (default attiva, comanda sul payload) e Avviso diretto a Muse per i social (default spento: social via newsletter). Avviso al titolare a ogni pubblicazione automatica. Test `tests/content-review.php`.
- **Da fare dal titolare**: attivare il ruleset "Master editor" su `main` (da qui l'API delle regole è bloccata; passi in `docs/tps/MASTER-EDITOR.md`).
- **Prossimo punto di ripartenza**: propagazione a Trasys (post letti dall'editor con import delle guide esistenti e controllo HTML identico, procedura bozze, interruttori, newsletter automatica con Muse iscritto); Trasys: le "3 guide al giorno via Git" escono dalle cose da fare.

## Bozze da approvare: area protetta /preview — 26/12/2026
- **Decisioni del titolare**: bozze di Muse approvate in area protetta `/preview` (noindex), login operativo esistente (password + TOTP), ruoli editor/amministratore; comandi Approva / Richiedi modifiche in fondo alla pagina bozza; email al titolare solo avviso di deposito con link a /preview; Approva = pubblicazione immediata + distribuzione social immediata e automatizzata da Muse.
- **Fatto (branch `feature/bozze-da-approvare`, da `main` `30f203a6`)**: sezione pannello `?section=review`, `public/preview/index.php`, decisioni in tabella, API deposito/esiti/ack con chiave dedicata, notifiche email SMTP best-effort, test `tests/content-review.php`. Guida: [tps/BOZZE-DA-APPROVARE.md](tps/BOZZE-DA-APPROVARE.md).
- **Aggiornamento titolare 30/12/2026**: bozze nella sezione Post dell'editor visibili all'utente editor; auto-approvazione guide giornaliere (deposito API `auto_approve:true` pubblica subito, /preview per controllo/Richiedi modifiche); newsletter automatica a ogni guida pubblicata (campagne auto `tps-newsletter-social` da sitemap, da attivare/configurare su Trasys con prefisso `/guide/` in propagazione). Backend CI PR #175: causa in `PublishAdsTest.php` (orologio finto oltre fine mese), corretto nel test.
- **Prossimo punto di ripartenza**: CI verde e merge PR #175 nel master (autorizzato 28/12); poi propagazione a Trasys, chiave review nel pannello Trasys, deposito guide con auto-approvazione, attivazione newsletter automatica e collaudo pubblicazione→distribuzione verificando copertina e URL guida. Utente editor già creato dal titolare.

## API analytics: header personalizzato X-TPS-Analytics-Key — 25/12/2026
- **Diagnosi su Trasys**: chiave valida appena generata e copiata col pulsante respinta 401 sia da Muse sia da curl del titolare; log cPanel letti in sola lettura: nessun errore recente, nessun pannello BitNinja/WAF/ModSecurity, richieste a `/backend/analytics-api.php?route=status` presenti nel log accessi con risposte da 61 byte ed esecuzioni ea-php84 negli stessi minuti. L'header `Authorization` non arriva a PHP su quell'hosting nonostante il passthrough in `backend/.htaccess`.
- **Fatto (branch `fix/analytics-api-custom-header`, da `main` `2a86d5e3`)**: stessa chiave accettata anche in `X-TPS-Analytics-Key`, stesso hash e stessi limiti; `Bearer` invariato; header presenti entrambi devono coincidere, header malformato respinge. File: `backend/analytics-api-core.php`, `backend/analytics-api.php`, `tests/analytics-api.php`, `docs/tps/ANALYTICS-API.md`.
- **Prossimo punto di ripartenza**: PR nel master e CI verde, approvazione del titolare, merge; poi propagazione a Trasys con PR separata e ok prima del merge che pubblica, rotazione della chiave parzialmente esposta in chat il 25/12, nuovo connettore Muse con header personalizzato e verifica `status`/`keywords`/`gsc-summary`.

## SEO di base delle pagine e operazione `track` (chat Skills e SEO) — 21/12/2026
- **Fatto (branch `feature/seo-track-keywords`, PR da unire dopo CI verde)**: operazione `track` delle richieste all'editor → servizio `seo.keywords` del SEO Manager 0.6.3. Ogni pagina nuova porta le sue parole chiave nella dashboard SEO (sezione SEO → Parole chiave), autore `claude`.
- **Scheda D1 (branch `feature/analytics-api`)**: API di lettura Analytics/SEO nel master (SEO Manager 0.6.4), riquadro chiave nel pannello tecnico → SEO Manager. Dopo il deploy il titolare genera la chiave e la consegna all'agente in modo sicuro.
- **Prossimo punto di ripartenza**: merge + deploy; prima richiesta reale con `track` e controllo nella dashboard; poi scheda D1 (API di lettura Analytics/SEO, da Trasys) e recupero SEO delle pagine già pubblicate a lotti (`seo` + `track`). Skill `tps-seo-base` nel repository `Trasys-Italy/ai-skills`.

## Staging → produzione (10/12/2026)
- Dal pannello tecnico dello staging passano in produzione **solo le evoluzioni tecniche** (Core, tema, plugin) con **Sync in produzione** (Staging > Operazioni), che compare solo se lo staging ha una versione nuova. I contenuti non si sincronizzano più: si scrivono su www. Il token GitHub in Staging > Opzioni serve a far partire il workflow `tps-release.yml`.

## Trasys Radar: Social & Ads e CRM (chat Social e Advertising) — 08/12/2026
- **10/12/2026 — CRM 0.4** (Runtime 1.6): scheda **Opzioni** con notifiche email di ogni nuovo lead e cambio di fase a un indirizzo unico (per ora). Dopo il deploy: "Aggiorna database" del CRM (migrazione 4), indirizzo in CRM → Opzioni, "Invia un'email di prova" (serve l'SMTP del pannello tecnico).
- **10/12/2026 — CRM 0.3** (Runtime 1.5): lead fermi con avviso all'agente, valore e previsione pesata, Bacheca con trascinamento, etichette, Import / export CSV (export con password + Authenticator). Dopo il deploy: staging → Plugin → TPS CRM → "Aggiorna database" (migrazione 3); su www dopo **Sync in produzione**. Secondo blocco (preventivi, moduli web, automazioni) rimandato.
- **10/12/2026 — CRM 0.2**: aziende e referenti, fonti e fasi configurabili, agenti dal Core (nuovo ruolo **Agente**), appuntamenti, impostazioni di inserimento (Runtime 1.4). Su staging dopo il merge; su www con **Sync in produzione**, poi "Aggiorna database" del plugin CRM.
- Progetto, decisioni e fasi: [tps/SOCIAL-ADS-CRM.md](tps/SOCIAL-ADS-CRM.md). Lavagna del piano su claude.ai (Whiteboard "Trasys Radar — Social, Ads e TCRM").
- **Stato**: PR #128 unita (`8dc8ea1`), CI verde, deploy di staging riuscito; plugin spenti in attesa di attivazione del titolare. www non toccato.
- **Fatto**: Runtime 1.3 nel Core (sezioni `social` e `crm`, reauth nelle azioni operative, chiavi derivate `secrets`, `lookup` dei servizi); plugin **`tps-crm` 0.1.0** (C1) e **`tps-social-ads` 0.1.0** (S0), spenti finché non si attivano dal pannello tecnico → Plugin (prima il CRM).
- **Pubblicato su www** (08/12, run 48131532077, backup verificato): plugin spenti su www; sullo staging Social & Ads chiede "Aggiorna database".
- **0.2.0 (sera dell'08/12)**: S1 (post Facebook/Instagram) e S4 (sponsorizzate Meta, create in pausa, budget modificabile fino all'avvio, solo Italia) — codice provato con Meta simulato; primo test reale: [SOCIAL-ADS-CRM.md §6](tps/SOCIAL-ADS-CRM.md).
- **Prossimo punto di ripartenza**:
  1. titolare: verifica dell'azienda nel Meta Business Manager di Trasys, app Meta con App Review, utente di sistema, Pagina e Instagram del sito; numero WhatsApp; app TikTok con richiesta di audit;
  2. confermare il tetto di spesa del Marketing (oggi 100 €/mese, 50 €/campagna) e la conservazione dei lead (oggi 365 giorni);
  3. **S1**: pubblicazione Facebook + Instagram dal prodotto/pagina, coda, verifica dei token con le API, migrazione del dry-run da `tps-newsletter-social`;
  4. **C2**: iscrizioni alla newsletter e moduli del sito → lead del CRM (con consenso).

## TPS E-commerce (chat e-commerce) — 06/12/2026
Decisioni del titolare: niente Medusa né PrestaShop; TPS E-commerce in PHP sul Core, come futura parte online di **TMP** (derivato da EMP, AGPL). I Core non si uniscono; TMP vendor e multivendor non si fanno ora; dopo uPakk, progetto di migrazione di Edomea su TPS e TMP. Piano e regole sulla protezione dei dati dei clienti: [ECOMMERCE-ROADMAP.md](tps/ECOMMERCE-ROADMAP.md). Prossimo passo: **F0** (inventario dei dati, cassaforte di cifratura, registro degli accessi, modello `store_id` / `seller_id` / `channel`).

## Anagrafica via GitHub e linea guida delle pubblicazioni (chat e-commerce) — 07/12/2026
- **Regole tassative per chi pubblica articoli o prodotti via GitHub: [tps/PUBBLICAZIONI.md](tps/PUBBLICAZIONI.md).** Modalità manuale dagli editor solo in emergenza, da riportare nel repository lo stesso giorno.
- Prodotti e box sono file in `catalog/` (contratto prodotti TPS v1). La CI li valida; il deploy di staging costruisce le pagine e poi li carica nell'anagrafica («Anagrafica dai file del repository»). Costi, fornitori e lotti solo in dashboard.
- Oggi `catalog/` contiene **dati di prova** (46 prodotti, 14 box, uno per ricetta): visibili e acquistabili solo su staging, mai in produzione. Da sostituire con i prodotti veri man mano che arrivano le etichette.
- Motore dei collegamenti sito ↔ shop nel tema TPS 0.6.0 (`commerce/`); prezzi e disponibilità dal vivo.

## Correlazioni sito ↔ shop (chat e-commerce) — 06/12/2026
Ogni prodotto o box presente nel sito è collegato allo shop e viceversa, per variante (anello: variante → altre varianti → ricette e articoli → shop). Ogni ricetta in vendita genera il box **«Int' u Pakk – <ricetta>»**. Pagine `/shop/prodotti|box|ingredienti/`, riquadri «Nello shop», link nel testo su tutte le pagine (solo staging/sito completo). Collegamenti nell'anagrafica (*Collegamenti con il sito*). Dettagli: [shop-correlazioni.md](shop-correlazioni.md). Per la chat Contenuti/SEO: nominare un prodotto o un ingrediente in vendita basta a collegarlo, niente link manuali allo shop.

## E-commerce: editor degli articoli e loop sito ↔ shop per tutti i siti (06/12/2026)
Decisione del titolare in [ECOMMERCE-ROADMAP.md](tps/ECOMMERCE-ROADMAP.md) §1, «Catalogo e sito».

## Chat TPS Core — passaggio a una nuova chat (06/12/2026)
Stato, regole, mappa del Core e prossimo punto di ripartenza in [HANDOVER-CORE.md](HANDOVER-CORE.md).

## Editor nel TPS Core, fase 1 — 04/12/2026
- **Fatto**: archivio dei contenuti nel Core (`backend/content/`, stesse tabelle e stessi dati), editor **Decap CMS** nel pannello operativo (Post, Pagine, Media: `backend/editor/`, backend `tps`, selettore foto con caricamento), plugin `tps-content-editor` **eliminato** (anche dal server a ogni pubblicazione). Regole TPS **v1.2** (§3, §9). Guida: [tps/EDITOR.md](tps/EDITOR.md).
- Pubblicazione ancora con la build Astro: richiesta in `<privato>/content/publish-request.json` (il workflow legge anche il vecchio percorso del plugin). Richieste di Claude (`content-requests/`) e SEO Autopilot invariate, ora sul Core.
- **Fase 2 (in corso, [EDITOR-FASE2.md](tps/EDITOR-FASE2.md))**: il Core genera e **scrive** le pagine (Pagina, Post, elenco del blog, sitemap, redirect) dai modelli del tema, nell'ambiente in cui si edita; interruttore `core_pages` in `types.json` (uPakk: tutto spento). **TPS Release** (04/12/2026, [RELEASE.md](tps/RELEASE.md)): pubblicazione in produzione dal pannello tecnico dello staging (token GitHub, password + Authenticator, workflow `tps-release.yml`); prima installazione **dal pannello, sezione Staging** (05/12/2026): token di attivazione e chiave Staging → Live restano sullo staging, al server solo le impronte; collegamento "Pubblica su www" attivato da solo a installazione finita. Collaudata su prova.upakk.com e cancellata (`tps-install-pulizia.yml`). La voce "Pubblicazione" del pannello è confluita in Staging, divisa in due schede: **Operazioni** (Pubblica su www, pubblicazione del software) e **Opzioni** (indirizzo e chiave della produzione, token GitHub). Regola di composizione TPS v1.3: un Core, plugin comuni installabili su ogni Core, un tema Astro per sito, un e-commerce uguale per tutti. **Migrazione Staging → Live via API** (04/12/2026, [EDITOR.md](tps/EDITOR.md) §Staging e Live): indirizzo di www e chiave generati sullo staging, chiave incollata su www (solo Amministratore Tecnico), "Pubblica su www" con un clic senza conferme, richieste firmate, eliminazioni comprese, conflitti non sovrascritti salvo scelta; seed che conserva il lavoro dello staging; selettore Staging | Live nel pannello tecnico. **Editor**: eliminazione per gli amministratori, niente "Duplica", **anteprima nella pagina vera del sito** (`content-preview.php`). **Ricerca nel sito fatta** (04/12/2026, [RICERCA.md](tps/RICERCA.md)). **SEO Manager 0.6.0** (17/12/2026): scheda Analytics «Accessi totali (log)» e sezioni Analytics/SEO anche nel pannello tecnico; audit giornaliero via email all'Amministratore tecnico alle 01:00 (Runtime 1.7 `mailAdmin`). Pannello Plugin: colonna Azioni ridisegnata (06/12/2026, `plugin-switch-v2.css`), su www con la prossima release. Prossimo: le viste di uPakk. Fase 3: menu/piè di pagina/categorie, ritiro dei workflow dei contenuti. Fotovoltaico Pro può adottare l'editor seguendo EDITOR.md §«Adottarlo».

## TPS Content Editor (chat dedicata) — 03/12/2026 · superato dall'editor nel Core (04/12/2026)
Fase A completata in `feature/content-editor-fase-a`: plugin `tps/plugins/tps-content-editor` 0.1.0 (disattivo finché non lo si attiva), formato `tps-content-export` v1, tema 0.3.0 con `tpsSource()`. La CI prova che la build dall'export è identica a quella dai Markdown. Stato, decisioni e prossimo passo (Runtime 1.1) in [HANDOVER-CONTENT-EDITOR](HANDOVER-CONTENT-EDITOR.md).

## Plugin `tps-shipping` — InPost e IndaBox (chat Logistica) — 18/12/2026
- Le spedizioni sono un **plugin unico `tps-shipping`** (decisione del titolare, 18/12/2026), non più moduli del Core: [README](../tps/plugins/tps-shipping/README.md).
  - **InPost**: spedizioni da Global API ed etichette ([README-inpost](../tps/plugins/tps-shipping/README-inpost.md)).
  - **IndaBox**: punti al checkout, solo Italia, segnalazione e stato ([README-indabox](../tps/plugins/tps-shipping/README-indabox.md)).
- Core **Runtime 1.8**:
  - `opPanel` (riquadri dei plugin nella Logistica);
  - `commerce.read` (ordini tramite il Core);
  - `credentials.read` (`inpost-global.json`, `indabox.json`);
  - servizio `pickup.points` usato da `pudo/api.php` e `shop/api.php` tramite `backend/plugin-public.php`.
- **Fase di test**: creazione e segnalazione chiedono password + codice Authenticator (riconferma del Core) finché l'interruttore è acceso. L'account InPost è solo di produzione.
- Stato al 18/12/2026:
  - secret IndaBox presenti, account Merchant IndaBox in sandbox con 1000 crediti;
  - **secret `INPOST_GLOBAL_ID` / `INPOST_GLOBAL_KEY` vuoti** (lo dice il log del deploy);
  - il plugin va attivato dal Plugin Manager.
- Prossimi passi:
  1. attivare `tps-shipping`;
  2. Logistica → Impostazioni IndaBox: acceso + sandbox, poi "Prova collegamento IndaBox";
  3. ordine di prova con un punto IndaBox e segnalazione in sandbox;
  4. secret InPost e mittente, poi prima spedizione.
- Da decidere (titolare): corriere verso i punti IndaBox, prezzo della spedizione, limite di peso (15 o 20 kg). Poi tracking e webhook InPost, con il promemoria del giorno 2.

## TPS Image Optimizer (chat dedicata) — 06/12/2026
- Plugin `tps/plugins/tps-image-optimizer` 0.1.0 ([README](../tps/plugins/tps-image-optimizer/README.md)). Crea le varianti WebP 480/800/1200/1600, più AVIF se il server lo sa scrivere:
  - per le foto dell'editor (`/media/`);
  - per le foto dei prodotti dell'e-commerce.

  Le varianti stanno accanto all'originale, che non si tocca mai.
- **Quando lavora**:
  - subito dopo ogni caricamento;
  - ogni ora a lotti;
  - ogni notte: controllo delle regole Google sulle pagine.

  Pannello tecnico → **Foto**.
- **Contratto nel Core** `images.variants` ([docs/tps/IMMAGINI.md](tps/IMMAGINI.md)): export `srcset`/`avif`, forme `-ss`/`-ss-avif` dei frammenti foto del generatore, shop `&w=`. Con il plugin spento tutto resta come prima.
- **Tema**: `Photo.astro` con AVIF come primo `<source>`. Le pagine rigenerate dal Core ora hanno `<picture>` anche per le foto Wikimedia, uguali ad Astro.
- **Prossimo punto di ripartenza**:
  1. attivare il plugin su www (pannello tecnico → Plugin), poi **Foto** → "Ottimizza adesso";
  2. PageSpeed da mobile, prima e dopo, su una pagina con foto dell'editor; il giorno dopo, scheda SEO → Velocità;
  3. segnalazioni delle foto della build (tema): vanno corrette nella build, non dal plugin.

## TPS SEO Manager (chat "Contenuti e auto-SEO") — 05/12/2026
- Plugin `tps/plugins/tps-seo-manager` 0.1.0: sezioni **Analytics** e **SEO** del pannello operativo, **SEO Manager** del pannello tecnico ([README](../tps/plugins/tps-seo-manager/README.md)). Il traffico viene dal log di Apache del server: niente cookie, nessun dato personale. Posizionamento da Search Console con account di servizio; salute SEO dai file pubblicati.
- Il Core ora consente ai plugin di fornire anche la sezione operativa Analytics.
- 0.5.0: fonti Bing (+ChatGPT Search/Copilot), IndexNow, PageSpeed, newsletter/UTM, backlink OpenSEO mensili. Registrazioni e chiavi per tutti i progetti: [docs/tps/SEO-PROVIDER-SETUP.md](tps/SEO-PROVIDER-SETUP.md). Chiavi Bing e PageSpeed da incollare in SEO Manager (titolare).
- **Prossimo punto di ripartenza**:
  1. il titolare attiva il plugin (pannello tecnico → Plugin) e collega Search Console (SEO Manager);
  2. verificare il primo giro del cron (log ogni ora, lavori notturni) nel registro dei lavori;
  3. far leggere a SEO Autopilot le opportunità del plugin.

## SEO (chat "Contenuti e auto-SEO") — 03/12/2026
Claude è SEO manager di uPakk (decisione del titolare). Search Console `sc-domain:upakk.com` collegata a OpenSEO (progetto `4c14c25b-8332-4679-8e80-ca3d688f1715`), ancora senza dati. Attività programmata **"uPakk – SEO Autopilot settimanale"** il lunedì alle 14:17 (skill `upakk-seo-autopilot`: solo `seo`/`observe`/`rollback` tramite editor). Stato completo nel documento di progetto claude.ai "Stato SEO". PR #52: traduzioni EN/PL mancanti (7 articoli, 4 ricette) e guide `/calabria/piatti-tipici-calabresi/` e `/calabria/prodotti-tipici-calabresi/` in IT/EN/PL.

## Ruolo nell'ecosistema TPS

**uPakk è il Developer Master di TPS** (regole v1.1, §14): priorità sui componenti comuni e approvazione tecnica obbligatoria delle modifiche condivise degli altri Template. Il gate automatico (TPS Master Validator) **non è implementato**: oggi nessuna modifica condivisa può essere approvata in automatico.

- Ultimo codice verificato su `main`: `40be4f0` (PR #19, CI verde, pubblicato su www.upakk.com il 02/12/2026).
- PR aperte di altre chat da non sovrascrivere: #4/#5/#7 Lead Hunter, #6 Matomo. (#3 naming e #16 SEO guide chiuse il 03/12/2026 dalla chat SEO: superate.)
- **Sorgente ufficiale**: per decisione del titolare (02/12/2026) il TPS Core originale e i plugin ufficiali sono custoditi in `edomea/upakk`; struttura proposta in ROADMAP, nessun file ancora spostato.
- **Newsletter e social** (chat dedicata): plugin `tps/plugins/tps-newsletter-social` 0.2.0 (05/12/2026: dashboard operativa → Newsletter, invio automatico di ogni nuovo contenuto dopo 2 ore, archivio pubblico); stato e prossimi passi in [HANDOVER-NEWSLETTER](HANDOVER-NEWSLETTER.md).
- **Prossimo punto di ripartenza**: ROADMAP #1, inventario del Core in `backend/` contro `Trasys-it/fotovoltaico-pro` (serve accesso in lettura e autorizzazione del titolare).

## Allineamento con le regole v1.1 (conflitti segnalati)

| Regola v1.1 | Situazione precedente | Allineamento proposto |
|---|---|---|
| §6/§14: nessun merge senza autorizzazione; modifiche condivise solo col gate | Preferenza del 30/11: "piena autonomia su GitHub: push, merge, pubblicazione" | Resta valida per **modifiche locali** di UPAKK (contenuti, frontend, configurazione). Per Core e plugin condivisi vale il gate Master + autorizzazione. |
| §15: prima di modificare il codice spiegare repo, branch, SHA, piano, impatti | Le chat UPAKK lavoravano direttamente su branch + PR | Obbligatorio da ora per ogni modifica di codice; le attività programmate toccano solo contenuti. |
| §15: DEVELOPMENT-LOG append-only, ROADMAP | Non esistevano | Creati il 02/12/2026. |
| §14: il sito uPakk non ospita servizi di approvazione | — | Il validator andrà su GitHub (Actions/App), mai su upakk.com. |
| §5 e §14: sorgente del Core in un repository dedicato (`Trasys-it/tps-core`), "indipendente da uPakk" | — | **Superata dalla decisione del titolare**: Core e plugin ufficiali in `edomea/upakk`, cartella `tps/` separata dal Template. Da recepire in una v1.2 delle regole. |
| §7: plugin via Plugin Manager, niente loader paralleli | Newsletter come `public/api/newsletter.php` (fuori dal backend) | **Risolto il 03/12/2026**: logica nel plugin `tps-newsletter-social` (contratto `twc-plugin.json`); `public/api/newsletter.php` resta solo come adattatore pubblico del Template. |

## Stato

| Ambiente | URL | Come si aggiorna | Stato |
|---|---|---|---|
| Staging (tutto) | https://staging.upakk.com | automatico da `main` | attivo |
| Vetrina (divulgazione) | https://www.upakk.com | workflow "Pubblica sito vetrina" (`PUBBLICA`) | online dal 02/12/2026 |

upakk.com e upakk.it reindirizzano a www.upakk.com.

## Classificazione TPS preliminare (da verificare)

Classificazione fatta dai nomi dei file e dalla documentazione, **senza confronto riga per riga con il Core di Fotovoltaico Pro**: è il primo passo dell'inventario richiesto dalle regole TPS (§13), non un risultato verificato.

| Componente | Percorso | Classe proposta |
|---|---|---|
| Accessi, MFA, sessioni, RBAC, staff, recupero account | `backend/*auth*`, `rbac-core.php`, `staff-*.php`, `account-*.php`, `activation-*.php` | **TPS Core** (copia derivata da Fotovoltaico Pro) |
| Backup e ripristino | `backend/backup-*.php` | **TPS Core** |
| SMTP | `backend/smtp-core.php` (diagnosi: workflow `cPanel - diagnosi SMTP`, `backend/tools/smtp-check.php`) | **TPS Core** |
| Plugin Manager | `backend/plugin-manager.php` | **TPS Core** |
| Configurazione installazione | `backend/site.php`, `site-config.php` | Core (contratto) + valori locali UPAKK |
| Shop, carrello, ordini, PayPal | `backend/shop`, `backend/commerce` | candidati **TPS E-commerce / Payment Plugin** |
| Anagrafica prodotti, lotti, scadenze, ricette | `backend/catalog` | candidato **TPS Product Plugin** |
| Configuratore del pacco | `backend/commerce` (calcoli volume/peso) | candidato **TPS Product Configurator Plugin** |
| Punti di ritiro InPost | `backend/pudo` | candidato **TPS Shipping Plugin** |
| Newsletter e Social Studio | `tps/plugins/tps-newsletter-social`, `public/api/newsletter.php` (adattatore), `src/social` | plugin **TPS Newsletter e Social** 0.1.0 (03/12/2026) |
| Newsletter con doppio consenso | `public/api/newsletter.php`, `scripts/newsletter-digest.mjs` | personalizzazione locale oggi; candidato plugin (es. TPS Newsletter) da valutare con il Core (SMTP, RBAC) |
| Frontend Astro, contenuti, brand, ricette, portale Calabria | `src/` | **personalizzazione del Template** |

Attività residue TPS: confronto commit per commit con `Trasys-it/fotovoltaico-pro`, elenco delle differenze, proposta di migrazione non distruttiva. Nessuna modifica al Core fino ad allora.

## Contenuti

- Ricette: 13 (`src/content/ricette`), dispensa: 14 schede, portale Calabria: 7 articoli in 5 sezioni (tradizioni, luoghi, storia, calabresi nel mondo, vivere in Calabria).
- Claim di uPakk (dal 18/12/2026): "uPakk: La Calabria in un Pacco" (EN "Calabria in a Box", PL "Kalabria w paczce"), in apertura della home e nel footer.
- Calendario editoriale autorizzato: mercoledì tradizioni, venerdì ricetta, domenica luoghi ([procedura](contenuti-programmati.md)).
- **Foto (13/12/2026, PR #142, richiesta del titolare)**: 8 contenuti passati da foto di ripiego a foto Commons del soggetto (gerace-borgo-normanno, rossano-la-bizantina, storia-della-calabria, lingue-minoritarie-calabria, olio-evo, finocchietto, conserve-di-mare, zuppa-di-castagne-e-fagioli). Una voce nuova in `src/data/foto.json` cambia le pagine dei crediti foto: la PR deve avere l'etichetta `cambia-html` **prima** del push (un nuovo run della prova riusa le etichette dell'evento originale). Verifica di ogni foto: pagina Commons (nome, licenza, immagine senza persone riconoscibili né opere d'arte). Restano senza foto pertinente su Commons: struncatura-acciughe-olive, turdilli-calabresi, frese, zampogna-novena-di-natale (le foto disponibili ritraggono suonatori): servono foto proprie (`own: true`). Le foto dei siti di enti pubblici e associazioni non sono libere per default: si usano solo con una licenza dichiarata compatibile (CC0/PD/CC BY/CC BY-SA) o un permesso scritto.
- Rubrica "Percorsi e cucina" (sezione `percorsi`, 05/12/2026, PR #88): percorsi enogastronomici su richiesta del titolare, chef solo reali e con consenso. Prossimi possibili: Sila e Cosentino (serve una foto Commons verificata), Reggino, Alto Ionio.

### Contenuti pubblicati in automatico

| Data | Tipo | Slug | PR |
|---|---|---|---|
| 03/12/2026 | calabria (guida SEO) | piatti-tipici-calabresi | #52 |
| 03/12/2026 | calabria (guida SEO) | prodotti-tipici-calabresi | #52 |
| 04/12/2026 | ricette (venerdì) | turdilli-calabresi | #58 |
| 06/12/2026 | calabria (luoghi, domenica) | rossano-la-bizantina | #118 |
| 09/12/2026 | calabria (tradizioni, mercoledì) | zampogna-novena-di-natale | #132 |
| 11/12/2026 | ricette (venerdì) | struncatura-acciughe-olive | #138 |
| 13/12/2026 | calabria (luoghi, domenica) | gerace-borgo-normanno | #140 |
| 16/12/2026 | calabria (tradizioni, mercoledì) | strina-canto-di-capodanno | #145 |
| 18/12/2026 | ricette (venerdì) | pitta-mpigliata | #154 |
| 20/12/2026 | calabria (luoghi, domenica) | scolacium-parco-archeologico | #159 |
| 23/12/2026 | calabria (tradizioni, mercoledì) | vigilia-di-natale-in-calabria | #169 |
| 25/12/2026 | ricette (venerdì) | susumelle-calabresi | #171 |
| 27/12/2026 | calabria (luoghi, domenica) | serra-san-bruno-certosa | #176 |
| 30/12/2026 | calabria (tradizioni, mercoledì) | carnevale-di-castrovillari | #179 |
| 01/01/2027 | ricette (venerdì) | giurgiulena-calabrese | #186 |

## Newsletter

Doppio consenso, dati in `~/upakk-private/www/newsletter.sqlite`, invio con il workflow "Newsletter - invia le novità" (PROVA / INVIA; automatico il venerdì solo con la variabile `NEWSLETTER_AUTO=si`). Da attivare: SPF/DKIM per upakk.com in cPanel.

- 08/12/2026 — plugin `tps-newsletter-social` 0.2.1: logo uPakk nella testata di tutte le email (`logo` in `public/api/newsletter.php`, file `public/brand/upakk-logo-email.png`). Prossimo passo: controllare il logo nella prossima email ricevuta (Gmail/Outlook).

## Da fare (titolare)

- Partita IVA del titolare (variabile `PUBLIC_OWNER_VAT`) e ragione sociale esatta.
- Numero WhatsApp e link social (variabili `PUBLIC_WHATSAPP`, `PUBLIC_*_URL`).
- Secret `ANTHROPIC_API_KEY` per le traduzioni automatiche.
- Search Console per www.upakk.com.


## Stato al 02/12/2026 sera — portale www.upakk.com

- Online: sito di divulgazione + TPS Core in `/backend/` (ambiente production, e-commerce spento), versione `756b71b`.
- Archivio utenti di riferimento: **www.upakk.com**. Lo staging si allinea con il workflow `cPanel - portale` → `allinea-staging`. Non gestire utenti sullo staging.
- TPS Backup installato; da configurare dal titolare (chiave di ripristino, Google Drive). Cron quotidiano 02:17 attivo; backup automatico prima di ogni `Pubblica sito vetrina`.
- Autorizzazione permanente del titolare per tutte le operazioni GitHub (AGENTS.md §1).
- Prossimo: TPS Content Editor con trasferimento di ricette, dispensa e articoli nel database (piano in docs/tps/PIANO-CONTENT-EDITOR-E-SEO.md).

## TPS Security — AntiSpam 1.0.0 (02/12/2026)
- Plugin comune in `tps/plugins/tps-security/` (sorgente master, proprietà uPakk). Documentazione, installazione, integrazione FVP, changelog e test nella cartella del plugin.
- uPakk: protezioni disponibili per login, recupero password, attivazione account, newsletter; **spente** finché il titolare non inserisce le chiavi Turnstile e completa la verifica nel pannello (Sicurezza).
- Prossimo: collaudo reale con le chiavi; adozione in Fotovoltaico Pro (servizio `smtp` per le proposte FCC).

## TPS Plugin Runtime v1 (02/12/2026)
- Attivo nel pannello tecnico: pagina Plugin → "Plugin eseguiti dal Core". Nessun plugin attivabile oggi in produzione oltre a quelli futuri (TPS Security è integrato nel Core).
- Prossimo: v1.1 (sezioni nel pannello operativo, impostazioni cifrate, http/mail/audit) insieme al TPS Content Editor.

## Tema base TPS 0.2.0 (03/12/2026)

- Pacchetto `@edomea/tps-theme` in `tps/themes/tps-base/` (README, [TOKENS.md](../tps/themes/tps-base/TOKENS.md), CHANGELOG). Un nuovo sito copia `tps/themes/tps-starter/` e cambia solo `src/styles/`, `public/`, `src/site.ts`, `src/tps.config.ts`, `src/i18n/locales/`, `src/content/`.
- uPakk usa il tema: layout, `Photo`, `Icon`, `NewsletterForm`, viste Blog/Post/Newsletter/Credits/TextPage/404, robots e sitemap vengono dal pacchetto; configurazione in `src/tps.config.ts`, stile in `src/styles/theme.css` + `tokens.css`. Restano in uPakk le pagine proprie (ricette, dispensa, Calabria, home, negozio, pacchi, campagne).
- Regola: ogni modifica al tema passa la prova "HTML identico" su uPakk e il workflow `tps-theme.yml` (build del progetto di partenza, nessuna dipendenza da uPakk). Pubblicazione: tag `tps-theme-vX.Y.Z`.
- Corretto il 03/12/2026 (tema 0.2.1): testo del consenso newsletter senza punto in più.

## Newsletter: passata alla chat "Newsletter e social" (03/12/2026)
Responsabilità, stato e cose aperte in [HANDOVER-NEWSLETTER.md](HANDOVER-NEWSLETTER.md).

## TPS Content Editor: passato alla chat dedicata (03/12/2026)
Stato, decisioni, piano e domande aperte in [HANDOVER-CONTENT-EDITOR.md](HANDOVER-CONTENT-EDITOR.md).

## TPS Content Editor 1.0 (03/12/2026)
- Redazione nel **pannello operativo** (Post, Pagine, Media) per Amministratore operativo, Responsabile editoriale, Editor, Autore; guida (1.0, ritirata il 04/12/2026): sostituita da [tps/EDITOR.md](tps/EDITOR.md).
- Core: Runtime 1.1 (`opSection`, `opAction`, `?plugin_asset=`), `operationalSectionAllowed()`, backup con `<sito>/media`.
- Tema 0.5.0, contratto 1.1.0: pagine libere (`pages`), blocchi, script. uPakk: rotta `/<slug>/` per le pagine, blocchi in racconti e articoli Calabria.
- Pubblicazione: workflow **Contenuti - pubblicazione dal pannello** (ogni 10 minuti legge `publish-request.json`); i deploy escludono `/media/`; lo staging legge i media da www (`PUBLIC_MEDIA_ORIGIN`).

## Editor 2.0 e pubblicazione senza GitHub (03/12/2026 sera) · fase 1 fatta il 04/12/2026, vedi in alto
Il titolare ha bocciato il Content Editor 1.0 (poco intuitivo, nessuna anteprima, pubblicazione legata a GitHub). Decisioni, fatti verificati (nessun Node.js sull'hosting), architettura «Astro disegna il guscio, il Core genera le pagine» e piano in [HANDOVER-EDITOR-2.md](HANDOVER-EDITOR-2.md).
