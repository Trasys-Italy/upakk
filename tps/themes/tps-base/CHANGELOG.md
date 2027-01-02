# Changelog — Tema base TPS

## 0.6.5 — 2027-01-02
**Elenco del blog e home del progetto scritti dal Core** (segnalazione #204: articoli online al momento dell'approvazione, senza attendere GitHub). Un progetto con viste proprie le passa al modello (`<Model {...Astro.props} Blog={Blog} Home={Home} />`); `blog.homePosts` in `src/tps.config.ts` aggiunge i modelli della home con gli ultimi articoli, `blog.covers` le copertine degli articoli senza immagine nel testo. Nuovi `coverOf()` (`lib/content`) e `modelPosts()` (`lib/model`) per le card con copertina. Articoli con la stessa data: ordine fisso per indirizzo (prima dipendeva dall'ordine di lettura dei file). Nessun altro cambio nell'HTML delle pagine esistenti.

## 0.6.4 — 2027-01-01
**Riquadro newsletter in fondo a ogni articolo di `/blog/`** (segnalazione #199). Nuovo `components/NewsletterBox`, inserito da `views/Post` dopo il testo: vale per tutti gli articoli, anche per quelli generati dal Core. Fa parte della pagina, non è un popup. Testi facoltativi del progetto `newsletter.article` (title, text), altrimenti `boxTitle` e `boxText`. Non compare con il plugin spento né a chi ha confermato l'iscrizione da quel browser (`localStorage` `tps_newsletter`, senza indirizzo: il progetto lo dichiara nell'informativa). `NewsletterForm` segnala ogni iscrizione inviata con l'evento `tps:newsletter` (solo il punto del sito). Cambia l'HTML delle pagine con il modulo e degli articoli.

## 0.6.3 — 2027-01-01
**Cancellazione dalla newsletter nello stesso riquadro dell'iscrizione.** `NewsletterForm` mostra «Cancellati quando vuoi» e un pulsante che passa il modulo alla cancellazione: stesso campo email e stessa verifica anti-spam, invia `action=unsubscribe_request` (plugin `tps-newsletter-social` ≥ 0.3.0). Compare solo se il progetto ha i testi `newsletter.unsubscribe` (note, open, back, submit, text) e `newsletter.states.cancellazione`. Cambia l'HTML delle pagine con il modulo.

## 0.6.2 — 2026-12-21
**Favicon conforme a Google generata dal master SVG.** Il layout dichiarava `favicon.ico` 48x48 ma il file nei progetti conteneva solo 32x32, la SVG non è supportata da Google per la favicon in Search e mancava una PNG >48x48: Search Console mostrava l'icona generica. Ora `Base.astro` dichiara ico multi-dimensione (16/32/48), `favicon-96.png` 96x96, 32x32, SVG per i browser e apple-touch-icon 180x180 con `sizes`; l'integrazione genera i file binari a fine build da `public/favicon.svg` (`lib/favicon.mjs`, sharp di Astro), senza versionarli. I progetti devono avere `public/favicon.svg` quadrata come unico master.

## 0.6.1 — 2026-12-07
**Correzione: iscrizione alla newsletter impossibile dal modulo** (dal 0.1.0). `NewsletterForm` inviava a `f.action`, che con il campo nascosto `name="action"` restituisce il campo e non l'indirizzo: la richiesta andava a `/<pagina>/[object HTMLInputElement]` (404) e il modulo mostrava "Qualcosa non ha funzionato". Ora `f.getAttribute('action')`. Cambia lo script del modulo (HTML delle pagine con il modulo).

## 0.6.0 — 2026-12-07
**Motore comune delle correlazioni sito ↔ shop** (regola del titolare: vale per tutti i siti TPS, ECOMMERCE-ROADMAP §1). Nuova cartella `commerce/` (export `@edomea/tps-theme/commerce/*`):
- `commerce/mentions.mjs`: riconoscimento dei nomi nei testi (`createMatcher`, `termVariants`, `normalize`, `extractRefs`, `plainFromMarkdown`), il più lungo vince, apostrofi tipografici uniformati.
- `commerce/shop-links.mjs`: integrazione Astro che, dopo la build, collega allo shop la prima menzione di ogni prodotto o ingrediente nei testi redazionali (`[data-tps-md]`, `[data-tps-blocks]`), nella lingua della pagina, senza riserializzare l'HTML. Il sito fornisce il registro `/tps-shop-links.json`; senza registro non fa nulla.
Spostati da uPakk (`src/lib/mentions.mjs`, `integrations/shop-links.mjs`) senza cambi di comportamento.

## In lavorazione (fase 2 dell'editor del Core) — 2026-12-04
**Indirizzi tradotti**: `createI18n` espone `setLocalSlugs(map)` e `localSlug()`; `href` usa lo slug della lingua registrato dal progetto ("lang|chiave|slug" → slug), altrimenti lo slug italiano come prima. `lib/content-source.ts`: `exportRedirects()` (redirect 301 dell'export del Core). Senza registrazioni l'HTML non cambia.

**Anteprima nel sito dell'editor del Core** (backend/content/content-preview.php): segni `data-tps-*` nelle viste `Page` (radice, H1, foto in un contenitore, testo, blocchi) e `Post` (radice, titolo, testo e blocchi in due contenitori), prop `field` di `Photo` (`data-tps-photo`), avviso dei cookie con `data-tps-preview="hide"`. Stile della foto in testata della pagina libera anche dentro il contenitore. Cambia l'HTML di tutte le pagine (voluto); le pagine generate dal Core restano identiche ad Astro.

**Ricerca nel sito** (docs/tps/RICERCA.md): barra nella testata di `layouts/Base` (solo se il progetto ha la pagina `search`), `views/Search` con i risultati mentre si scrive, `lib/search.ts` con i testi in cinque lingue. Indice e ricerca nel TPS Core. Cambia l'HTML di tutte le pagine dei progetti che attivano la ricerca (voluto).

**Modelli di pagina per il generatore del TPS Core** ("Astro disegna, il Core riempie", docs/tps/EDITOR-FASE2.md). Le build normali restano identiche byte per byte; i modelli escono solo con `TPS_MODELS=1`.
- `lib/model.ts`: segnaposto `__tps_nome__`, zone `<!--tps:zona-->`, date finte (`dateIn` restituisce il segnaposto), forme di foto finte (`photo()` riconosce `__tps_photo_<forma>__`).
- Viste `Page` e `Post` con `model`/`path`; componenti `Blocks`, `Photo` (`zone`), `Scripts` con le zone; `ZoneBody` al posto del testo Markdown.
- `models/paths.ts` (`modelPaths()`) e `models/Model.astro`: varianti di Pagina e Post e catalogo dei frammenti (foto, blocchi, video), resi **dalla rotta del progetto** per avere gli stessi stili delle pagine vere. `/_tps/modelli/index.json`: indirizzi per tipo e lingua, date, foto del sito, origine dei media.
- Progetto di partenza: rotta con `modelPaths()`. Prova: `tests/e2e/pages-identity.mjs` (pagine del Core identiche ad Astro).
- Elenco del blog: `views/Blog` con `model`/`path` (zona `posts`, frammenti `blog:item:draft-0/1`), modelli `blog/<lingua>/vuoto-0/1`; importato da `Model.astro` solo quando serve (un import statico cambiava l'ordine degli stili delle pagine normali).
- Progetto di partenza: sitemap con le pagine libere (non in bozza, non `noindex`, nelle lingue in cui esistono), come uPakk e come il Core.

## 0.5.1 — 2026-12-03
- `tpsSource`: una collezione assente dall'export (introdotta dalla stessa pubblicazione, prima che il server la conosca) si legge dai Markdown con un avviso, invece di fermare la build.

## 0.5.0 — 2026-12-03
Contratto dei contenuti **1.1.0** (solo campi nuovi facoltativi): pagine, blocchi multimediali e script per il TPS Content Editor 1.0.
- Contratto: `block` / `blocks` (text, photo, gallery, youtube, vimeo, video), `scripts` (src https o inline, head/body), `extras` (blocchi e script facoltativi per qualsiasi tipo), `pageSchema` (pagine libere), `translatedExtras` (h1 e blocchi tradotti). `blogSchema` accetta blocchi e script.
- Componenti `Blocks`, `Video` (YouTube/Vimeo caricati solo al clic, nessuna richiesta esterna prima; file `<video>`), `Scripts`; vista `Page`; `pagesFor()` con le lingue in cui la pagina esiste; slot `head` nel layout `Base`.
- Foto e video caricati nell'editor: `photo()` legge anche `media` dell'export; `mediaUrl()` con `PUBLIC_MEDIA_ORIGIN` per lo staging.
- Stili dei blocchi (`styles/blocks.css`) inseriti solo nelle pagine che li usano: tutte le altre pagine restano identiche (uPakk: vetrina 170 e staging 215 file identici).
- Progetto di partenza: collezione `pages`, rotta `/<slug>/`, pagina d'esempio con video.

## 0.4.0 — 2026-12-03
- `NewsletterForm` **silente**: il modulo nasce nascosto e compare solo se `/api/newsletter.php?action=status` risponde `{"enabled":true}`. Con il plugin TPS Newsletter e Social spento nel pannello, oppure in un sito senza newsletter, nessun modulo compare, senza ripubblicare. I riquadri che contengono il modulo si marcano `data-nl-box hidden` e compaiono insieme a lui (viste `Landing` e `Newsletter` del tema già aggiornate).
- Contratto per il Template: l'adattatore della newsletter risponde ad `action=status`.

## 0.3.0 — 2026-12-03
- Nuovo `lib/content-source`: `tpsSource(collezione, { keepMarkdown })` legge i contenuti dai Markdown (predefinito, loader `glob`) oppure, con `TPS_CONTENT_SOURCE=export`, dall'export `tps-content-export` v1 del TPS Content Editor (file in `TPS_CONTENT_EXPORT`). Stessa validazione e stessa resa del corpo Markdown: le pagine non cambiano.
- uPakk: blog, ricette, dispensa, Calabria e traduzioni usano `tpsSource`; build dai Markdown e build dall'export identiche (vetrina 170 file, staging 215 file).

## 0.2.1 — 2026-12-03
- `NewsletterForm`: il link all'informativa sostituisce la parola nel testo del consenso, senza punto in più ("Ho letto l'informativa privacy."; prima "l'.informativa"). Cambia l'HTML delle pagine con il modulo (voluto).

## 0.2.0 — 2026-12-03
Tema riutilizzabile: un nuovo progetto cambia solo stile e contenuti.
- Nome del pacchetto `@edomea/tps-theme` (lo scope coincide con il proprietario del repository, richiesto da GitHub Packages).
- Integrazione Astro (`integration.mjs`) con alias `@project/...` verso `src/` del progetto; configurazione `defineTheme()` (`config.ts`).
- Motore lingue `createI18n()` (`i18n/`): lingue attive, indirizzi localizzati, dizionari con ripiego, formattazione.
- Spostati nel tema da uPakk: layout `Base` (marchio, menu e piè di pagina ora da configurazione), `Photo`, `Icon`, `NewsletterForm`, `lib/photos`, stili di base; viste `Blog`, `Post`, `Newsletter`, `Credits`.
- Nuovi: viste `Landing`, `TextPage` (con slot `intro`), `NotFound`; `lib/content` (racconti tradotti), `lib/seo` (robots.txt, sitemap multilingua).
- `TOKENS.md`: design token documentati.
- Progetto di partenza `tps/themes/tps-starter` compilato in CI; workflow `tps-theme.yml` con pubblicazione su GitHub Packages da tag.
- uPakk: pagine identiche (prova "HTML identico", vetrina e staging).

## 0.1.0 — 2026-12-02
- Pacchetto creato nel repository master; contratto dei contenuti 1.0.0 (mattoni comuni, blog, traduzioni, `tpsType()`).
- uPakk usa il contratto in `src/content.config.ts` (nessuna differenza nelle pagine, verificato con la prova "HTML identico").
