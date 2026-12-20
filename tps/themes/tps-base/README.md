# Tema base TPS (`@edomea/tps-theme`) — v0.4.0

Tema Astro comune a tutti i siti TPS. Sorgente master: `edomea/upakk`, cartella `tps/themes/tps-base/`. Distribuzione: pacchetto con versione su GitHub Packages.

**Un nuovo progetto cambia solo stile e contenuti.** Pagine, SEO, lingue, menu, piè di pagina, newsletter, avviso cookie e sitemap sono nel tema; il progetto fornisce dati.

## Principio
Editor e plugin producono **dati**, il tema produce **pagine**. Nessun componente del tema interpreta HTML scritto nell'editor; i componenti usano solo i design token del progetto (vedi [TOKENS.md](TOKENS.md)). Così ogni tema TPS funziona con TPS Content Editor e con tutti i plugin, e cambiare tema non tocca il database.

## Nuovo progetto in 5 passi
1. Copiare `tps/themes/tps-starter/` (progetto di partenza, compilato in CI a ogni modifica del tema).
2. `.npmrc` del progetto: `@edomea:registry=https://npm.pkg.github.com` (GitHub Packages richiede un token con `read:packages`, anche per pacchetti pubblici: in CI basta il `GITHUB_TOKEN`).
3. **Stile**: `src/styles/tokens.css` (colori, caratteri, spaziature: si cambiano i valori, non i nomi) e `src/styles/theme.css` (eventuali caratteri propri). Logo, favicon e immagine di condivisione in `public/`.
4. **Identità e menu**: `src/site.ts` (titolare, indirizzo, email) e `src/tps.config.ts` (logo, voci di menu, link del piè di pagina).
5. **Contenuti**: testi delle pagine in `src/i18n/locales/<lingua>.json`, racconti in `src/content/blog/` (poi dal TPS Content Editor), foto in `src/data/foto.json`.

Nient'altro va toccato. Pagine particolari del progetto (es. ricette, negozio) si aggiungono in `src/views/` usando layout e componenti del tema.

## Cosa contiene
| Percorso | Contenuto |
|---|---|
| `integration.mjs` | integrazione Astro: collega il tema al progetto (`@project/...` → `src/` del progetto) |
| `config.ts` | `defineTheme()` e tipo della configurazione del progetto |
| `i18n/` | `createI18n()`: lingue attive, indirizzi localizzati (`/xx/`), dizionari con ripiego sulla lingua principale, date/valute/elenchi |
| `contract/` | contratto dei contenuti 1.0.0 per TPS Content Editor (mattoni comuni, blog, traduzioni, `tpsType()`) |
| `layouts/Base.astro` | `<head>` SEO (canonical, hreflang, Open Graph, JSON-LD Organization, robots per ambiente), intestazione con menu responsive e selettore lingua, piè di pagina, avviso cookie |
| `components/` | `Photo` (con crediti Wikimedia e segnaposto; anche foto caricate nell'editor), `Icon`, `NewsletterForm` (doppio consenso + TPS Security Turnstile), `Blocks` (testo, foto, galleria, video), `Video` (YouTube/Vimeo solo al clic), `Scripts` |
| `views/` | `Landing`, `Blog`, `Post`, `Page` (pagine libere del Content Editor), `Newsletter`, `Credits`, `TextPage` (privacy, condizioni…), `NotFound` |
| `lib/` | `content` (racconti tradotti), `photos` (manifesto foto), `seo` (robots.txt, sitemap multilingua), `content-source` (`tpsSource()`: contenuti da Markdown o dall'export del TPS Content Editor, scelti con `TPS_CONTENT_SOURCE`) |
| `styles/global.css` | stili di base e classi comuni `up-*` (pulsanti, badge, pannelli, griglie); importa `src/styles/theme.css` del progetto |

## Cosa il progetto deve fornire
| File | Esporta |
|---|---|
| `src/tps.config.ts` | `export default defineTheme({...})` |
| `src/i18n/config.ts` | `export const i18n = createI18n({...})` con almeno le pagine `home`, `privacy`, `newsletter` (e `blog`, `post`, `credits` se usate) |
| `src/i18n/locales/*.json` | sezioni `chrome` (menu, piè di pagina, cookie), `notFound` e quelle delle viste usate (`landing`, `blog`, `newsletter`, `credits`, `privacy`) — vedi il progetto di partenza |
| `src/styles/theme.css` | caratteri + `@import './tokens.css'` |
| `src/data/foto.json` | `{ "photos": { "<id>": { "alt": "..." } } }` |
| `public/` | `favicon.svg` quadrata, unico master: ico (16/32/48), `favicon-96.png`, `favicon-32.png` e apple-touch-icon 180 sono generati in build dal tema; logo, immagine di condivisione, script dell'avviso cookie indicato in `cookieScript` |
| `src/content.config.ts` | collezioni `blog` e `translations` dal contratto |

Il modulo newsletter invia a `/api/newsletter.php` (servizio newsletter TPS) e carica la chiave Turnstile da `?action=antispam`.

## Regola di sviluppo: "HTML identico"
Ogni modifica al tema deve lasciare identiche le pagine di uPakk, salvo cambi voluti (etichetta `cambia-html` sulla PR): `scripts/html-identity.mjs` confronta due build normalizzando solo gli identificatori di stile generati dal percorso dei file e i nomi con hash degli asset. Il workflow `tps-theme.yml` compila inoltre il progetto di partenza e verifica che il tema non dipenda da uPakk.

## Versioni e pubblicazione
SemVer. Aggiornare `version` e `CHANGELOG.md`, poi tag `tps-theme-vX.Y.Z`: il workflow pubblica su GitHub Packages. Un cambio che obbliga i progetti a modificare la propria configurazione è una versione maggiore.
