# TPS — Fonti SEO e Analytics: registrazioni e chiavi

Guida comune a tutti i progetti TPS per collegare al plugin **TPS SEO Manager** (`tps/plugins/tps-seo-manager`) le fonti di dati su traffico, posizionamento e velocità. È nata su uPakk (www.upakk.com) il 05/12/2026 e si replica uguale sugli altri siti.

**Principio:** un sito bello che non porta traffico non serve. SEO e Analytics si collegano **il primo giorno di produzione**, non dopo.

---

## 0. Regole comuni (valgono per ogni fonte)

Nel pannello tecnico (**SEO Manager**) ogni fonte è un riquadro a scomparsa, con lo stato accanto al nome (**✓ collegato**, **! non collegato**, **✕ errore**). Dentro ci sono istruzioni, chiave, impostazioni e pulsanti della fonte. Alla voce **"Ultimo tentativo"** resta l'esito dell'ultima operazione, con il motivo se non è riuscita: è il primo posto da guardare.


1. **Account del titolare del progetto.** Tutte le registrazioni si fanno con l'account Google o Microsoft del cliente o titolare, mai con account personali di chi sviluppa. Per uPakk: `aloisiostore.it@gmail.com`.
2. **Un progetto Google Cloud per cliente**, riusato per tutte le API Google: Search Console, PageSpeed e, se c'è, il backup su Drive. Per uPakk: `tps-backup-516516` ("TPS Backup").
3. **Permessi minimi.**
   - Account di servizio senza ruoli Cloud, utente **Limitato** (sola lettura) in Search Console.
   - Chiavi API **limitate alla sola API** che servono.
4. **I segreti non entrano mai nel repository**: niente chiavi JSON, chiavi API o token. L'unica eccezione è la chiave **IndexNow**, che per protocollo è pubblica.
5. **I segreti si incollano solo nel pannello tecnico** (SEO Manager), con password e codice Authenticator. Il plugin li cifra (libsodium, chiave derivata da `app.key` del Core) nella cartella privata, fuori dal sito: `~/<progetto>-private/production/plugin-data/tps-seo-manager/*.enc`.
6. **Il file della chiave scaricato si cancella** dal computer appena incollato. Se una chiave finisce in posti sbagliati (chat, email, repository) si **revoca e se ne crea una nuova**.
7. **Staging o produzione?** Le chiavi si inseriscono **solo in produzione**, sul dominio pubblico:
   - lo staging è noindex e non ha dati di ricerca;
   - le chiavi non passano dallo staging alla produzione.

   Prima del lancio si possono già fare le registrazioni (punti 1–4 qui sotto) e verificare il dominio con il DNS.
8. **Costi:** tutte le fonti di questa guida sono **gratuite**, tranne OpenSEO (punto 8), che consuma crediti a pagamento e ha un tetto deciso dal titolare.

---

## 1. Log del server (traffico) — nessuna registrazione

- **Cosa dà:** visitatori, pagine viste, provenienza (motori, social, AI, newsletter, altri siti), dispositivi, lingue, crawler di motori e AI, pagine 404.
- **Requisiti:** hosting cPanel con log di accesso leggibili dall'account (`~/access-logs/<dominio>-ssl_log`). Il plugin trova il file da solo.
  - Per un dominio aggiuntivo il nome è `<dominio>.<dominio principale>-ssl_log`.
  - Verifica con il workflow `cPanel - log di accesso (sola lettura)`.
- **Privacy:** niente cookie, niente banner, nessuno script nelle pagine.
  - IP e user agent non vengono salvati: resta solo un'impronta con un sale del giorno, che si cancella dopo due giorni.
  - Le visite di chi apre il pannello quel giorno vengono escluse.
- **Cron:** riga oraria del Core (`backend/tools/cron.php`), installata dal workflow `cPanel - portale → setup`.

## 2. Google Search Console (posizioni, ricerche, indicizzazione) — gratis

1. https://search.google.com/search-console → **Aggiungi proprietà → Dominio** (`esempio.it`).
   - Verifica con il record **TXT** nel DNS. Si può fare prima del lancio.
   - Invia la sitemap `https://www.esempio.it/sitemap.xml`.
2. https://console.cloud.google.com → scegli o crea il progetto del cliente → **API e servizi → Libreria → "Google Search Console API" → Abilita**.
3. **IAM e amministrazione → Account di servizio → Crea**:
   - nome `<progetto>-seo`, **nessun ruolo**;
   - poi **Chiavi → Aggiungi chiave → JSON**: si scarica un file.

   Se Google non trova l'account appena creato, aspetta uno o due minuti.
4. Search Console → proprietà → **Impostazioni → Utenti e autorizzazioni → Aggiungi utente**:
   - email dell'account di servizio (`…@<progetto>.iam.gserviceaccount.com`);
   - autorizzazione **Limitata**.
5. Pannello tecnico di produzione → **SEO Manager → Collega Google Search Console**:
   - incolla il contenuto del JSON e la proprietà (`sc-domain:esempio.it`);
   - inserisci password e codice Authenticator;
   - premi **Verifica e collega**.

   Poi **Scarica Search Console**. Il primo giro scarica fino a 16 mesi. Cancella il file JSON dal computer.

### 2.b Piano B: OAuth 2.0 con un account Google (dalla 0.6.1)

Da usare **solo se** l'account di servizio non funziona. Caso visto su Trasys il 18/12/2026: Google ha accettato la chiave, ma Search Console rifiutava di aggiungere l'utente con «indirizzo email non trovato». È una probabile anomalia di Google sui nuovi account di servizio, non confermata ufficialmente. L'account di servizio resta il metodo consigliato e continua a funzionare (uPakk lo usa).

1. **Google Cloud** (stesso progetto) → *API e servizi*: Search Console API abilitata.
2. **Schermata di consenso OAuth**:
   - tipo esterno, nome dell'app, email di assistenza;
   - ambito **solo** `https://www.googleapis.com/auth/webmasters.readonly`, cioè sola lettura;
   - poi **«Pubblica app» → In produzione**. Con l'app in modalità **Test** Google risponde **403** e il token scade dopo 7 giorni: è l'errore incontrato su Trasys dopo il primo collegamento.
   - Se Google chiede una verifica dell'app, segui la sua procedura. Su Trasys la pubblicazione in Produzione è bastata a risolvere il 403.
3. **Credenziali → Crea credenziali → ID client OAuth → Applicazione web**:
   - in *URI di reindirizzamento autorizzati* metti esattamente l'indirizzo mostrato nel pannello: `https://www.<dominio>/backend/seo-oauth-return.php`;
   - scarica il JSON del client.
4. **Pannello tecnico → SEO Manager → Google Search Console → «OAuth 2.0 — account Google già autorizzato»**:
   - incolla il JSON del client e conferma con password e Authenticator;
   - premi **«Autorizza con Google»** entro 10 minuti e accedi con l'account Google che **vede già la proprietà** in Search Console;
   - torna con **«Completa collegamento»** nella stessa sessione del pannello tecnico.
5. **Sicurezza**:
   - il plugin usa PKCE e uno `state` monouso;
   - controlla che l'account abbia accesso alla proprietà;
   - conserva il refresh token **cifrato** e rinnova da solo l'accesso.
   - Il JSON del client non va mai in chat né nel repository.
   - Per revocare: «Scollega OAuth dal sito» nel pannello e, nell'account Google, *Sicurezza → App di terze parti*.
6. Se ci sono sia OAuth sia l'account di servizio, il plugin usa **OAuth**.

## 3. PageSpeed Insights (velocità, Core Web Vitals) — gratis

1. Google Cloud, **stesso progetto** → **Libreria → "PageSpeed Insights API" → Abilita**.
2. **Credenziali → Crea credenziali → Chiave API**:
   - nome `<progetto>-pagespeed`;
   - **Limitazioni dell'API: solo PageSpeed Insights API**.
3. Copia la chiave: **Credenziali →** riga della chiave **→ Mostra chiave → copia**.
4. Pannello tecnico → **SEO Manager →** riquadro **PageSpeed Insights**: incolla la chiave, poi password e codice Authenticator. Il plugin misura subito la home per verificarla: ci vogliono 15–30 secondi.
   - Premi il pulsante **una volta sola** e aspetta. Un secondo clic riusa lo stesso codice Authenticator, che è già stato consumato: l'azione viene rifiutata ("Autenticazione errata"), anche se il primo invio è andato a buon fine. Controlla lo stato nel riquadro.
5. Misure da **mobile e da desktop**: home, sezioni e pagine più viste, **una volta a settimana** (impostabile, 1–20 pagine).
   - Quota gratuita: 25.000 richieste al giorno.

## 4. Bing Webmaster Tools (Bing, ChatGPT Search, Copilot, DuckDuckGo, Ecosia, Yahoo) — gratis

1. https://www.bing.com/webmasters → **Sign in** con l'account Google del titolare (va bene "Accedi con Google").
2. **Import from Google Search Console** → autorizza la sola lettura → seleziona il sito → **Import**. Non serve un'altra verifica.
3. **Sitemaps → Submit sitemap** → `https://www.esempio.it/sitemap.xml`.
4. Ingranaggio in alto a destra → **Settings → API access → API Key** (la prima volta **Generate API Key**) → copia.
5. Pannello tecnico → **SEO Manager →** riquadro **Bing Webmaster Tools**: incolla la chiave, poi password e codice Authenticator. Il plugin controlla che il sito sia nell'account.
   - **Attenzione al www.** Se in Search Console c'è una proprietà **di dominio** (`sc-domain:esempio.it`), Bing la importa come `https://esempio.it/`, **senza www**, anche se il sito canonico è `https://www.esempio.it/`. Il dominio comprende anche www, quindi va bene così.
   - Dalla versione 0.5.2 il plugin sceglie da solo il sito dell'account che differisce solo per il www e aggiorna il campo *Sito su Bing*. Con versioni precedenti l'errore è "Chiave Bing valida, ma il sito … non è nell'account. Siti: https://esempio.it/": scrivi in *Sito su Bing* esattamente l'indirizzo elencato, salva e ricollega.
   - Lo stato diventa **✓ collegato**. I dati di un sito appena aggiunto arrivano dopo alcuni giorni: fino ad allora "Scarica Bing" riporta "0 giorni", ed è normale.
6. Da consultare a mano: **AI Performance** (beta), con le citazioni del sito nelle risposte di Copilot e Bing.

## 5. IndexNow (avviso immediato delle pagine nuove o cambiate) — gratis, nessun account

1. Genera una chiave di 32 caratteri esadecimali, per esempio con `python3 -c "import secrets;print(secrets.token_hex(16))"`.
2. Nel repository del sito crea `public/<chiave>.txt`, che contiene **solo la chiave**. Viene pubblicato nella radice: `https://www.esempio.it/<chiave>.txt`.
   - È pubblica per protocollo: nessun segreto.
3. Pubblica il sito. Il plugin trova la chiave da solo (file `<32 esadecimali>.txt` che contiene il proprio nome) oppure la si imposta in *Impostazioni*.
4. Ogni notte il plugin confronta l'impronta del contenuto delle pagine della sitemap e invia a `api.indexnow.org` solo quelle nuove, cambiate o tolte. IndexNow raggiunge Bing, Yandex, Seznam e Naver; Google non usa IndexNow.
5. **Primo invio di un sito nuovo**: i motori rispondono spesso **HTTP 429 (TooManyRequests)** se arrivano tante pagine insieme da una chiave mai vista.
   - Dalla 0.5.2 il plugin invia al massimo 40 indirizzi per volta. Ciò che non è partito resta in coda per le notti seguenti; con il 429 non si perde nulla.
   - Non serve insistere a mano: la sitemap è già inviata a Bing, IndexNow serve per gli aggiornamenti.

## 6. Newsletter e social (pubblico e campagne) — nessuna registrazione

- Il plugin **TPS Newsletter e Social** espone il servizio `newsletter.stats`: iscritti per stato e lingua, ultimo invio. Analytics lo mostra da solo.
- **UTM obbligatori su ogni link verso il sito:**
  - **newsletter**: li aggiunge in automatico il plugin Newsletter (`utm_source=newsletter&utm_medium=email&utm_campaign=<data-oggetto>`);
  - **social**: le campagne del plugin Social hanno già `utm_source=<canale>` e `utm_campaign`;
  - **link a mano** (bio Instagram, WhatsApp, volantini con QR): `?utm_source=<dove>&utm_medium=<tipo>&utm_campaign=<nome>`.

  Analytics mostra ogni campagna come "sorgente · campagna".

## 7. Profilo Google Business (ricerche locali) — gratis, verifica del titolare

1. https://business.google.com → **Aggiungi attività**: nome, categoria e zona servita (o indirizzo, se c'è un punto vendita), telefono, sito con UTM `?utm_source=google&utm_medium=organic&utm_campaign=gbp`.
2. **Verifica:** la sceglie Google (videoclip, telefono o cartolina). La fa **il titolare**, di persona.
3. Le statistiche (visualizzazioni, chiamate, indicazioni stradali) si consultano nel profilo. L'API Business Profile richiede un'approvazione di Google a parte: nel plugin le visite arrivano tramite UTM.

## 8. OpenSEO (backlink, visibilità nelle AI) — a pagamento con crediti

- Si usa **dalla sessione Claude**, non dal server: i risultati diventano rapporti JSON in `seo-reports/`, e il workflow `SEO - importa rapporti` li copia nella cartella privata del plugin (`imports/`).
- **Backlink:** `get_backlinks_overview` costa circa 50 crediti (più circa 30 per pagina di dettaglio). Una volta al mese, con un'attività programmata.
- **Visibilità nelle AI** (ChatGPT, Gemini, Perplexity, Claude, Google AI Overview): con 12 domande su 5 motori costa circa 3.500 crediti a controllo (circa 3,5 $ il 05/12/2026). **Solo su decisione del titolare**, con un tetto.
- Regola OpenSEO: chiedere conferma al titolare prima di lotti oltre 2.000 crediti.

---

## 9. Google Analytics 4 (sessioni, canali, contatti) — gratis (dalla 0.7.0)

Due cose separate: **lettura** dei dati nel pannello e **misurazione** sul sito.

Lettura:
1. Google Cloud Console, stesso progetto di Search Console → *API e servizi* → abilita **Google Analytics Data API**.
2. GA4 → *Amministrazione → Dettagli proprietà* → copia l'**ID proprietà** (solo numeri; non quello che inizia con `G-`).
3. Pannello tecnico → SEO Manager → **Google Analytics 4** → scrivi l'ID e scegli:
   - **OAuth**, con l'account Google che vede la proprietà. Se Search Console è già collegato via OAuth, lascia vuoto il JSON. L'URI di ritorno è lo stesso;
   - **account di servizio**: prima aggiungi la sua email in GA4 → *Gestione accessi alla proprietà*, ruolo **Visualizzatore**.
4. Password e Authenticator, poi **Scarica Google Analytics**.

Misurazione (facoltativa, spenta all'inizio):
1. Aggiorna l'informativa privacy: Google Analytics 4 solo con consenso, dati ricevuti da Google, durata, come ritirare il consenso.
2. GA4 → *Amministrazione → Stream di dati → Web* → copia l'**ID misurazione** (`G-…`).
3. SEO Manager → Google Analytics 4 → *Misurazione sul sito* → ID, «Attiva», conferma dell'informativa.
4. In GA4 → *Amministrazione → Eventi* segna come eventi chiave `generate_lead`, `click_phone`, `click_email`, `click_whatsapp`. L'iscrizione alla newsletter arriva come `newsletter_signup` (0.8.1): conta le richieste, prima della conferma via email.

Limiti gratuiti di Google: 200.000 token al giorno per proprietà; il plugin fa una chiamata a notte ([quote](https://developers.google.com/analytics/devguides/reporting/data/v1/quotas)).
Consenso: [Basic Consent Mode](https://developers.google.com/tag-platform/security/concepts/consent-mode), il tag non si carica prima della scelta.

## Lista di controllo per un nuovo progetto

| # | Fonte | Dove | Chi | Quando |
|---|---|---|---|---|
| 1 | Search Console (proprietà di dominio, DNS) | search.google.com/search-console | titolare o Claude con il suo browser | prima del lancio |
| 2 | Account di servizio + chiave JSON | console.cloud.google.com | Claude con il browser del titolare | prima del lancio |
| 3 | Chiave PageSpeed (limitata) | console.cloud.google.com | Claude con il browser del titolare | prima del lancio |
| 4 | Bing (import da GSC, sitemap, chiave API) | bing.com/webmasters | Claude con il browser del titolare | dopo la verifica GSC |
| 5 | File IndexNow `public/<chiave>.txt` | repository | Claude | prima del lancio |
| 6 | Plugin attivato in produzione | pannello tecnico → Plugin | titolare | giorno del lancio |
| 7 | Chiavi incollate in SEO Manager | pannello tecnico → SEO Manager | **titolare** (password + Authenticator) | giorno del lancio |
| 8 | "Aggiorna adesso" (log, salute, GSC, Bing, IndexNow, velocità) | SEO Manager | titolare | giorno del lancio |
| 9 | Parole chiave da seguire (una per pagina, con volume) | pannello operativo → SEO → Parole chiave | Claude | prima settimana |
| 10 | Profilo Google Business | business.google.com | titolare (verifica) | prima settimana |
| 11 | Backlink mensili (OpenSEO) | attività programmata | Claude | ogni mese |

Claude può fare con il browser del titolare tutte le registrazioni (punti 1–4). Non può fare: l'inserimento di password e codici Authenticator, l'incollare chiavi segrete nei campi, le verifiche di persona (Google Business).
