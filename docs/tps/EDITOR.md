# Editor dei contenuti del TPS Core

Versione: fase 1, 4 dicembre 2026 (fase 2 in corso: [EDITOR-FASE2.md](EDITOR-FASE2.md)) (regole TPS v1.2 §9). Sostituisce il plugin TPS Content Editor 1.0 e la sua guida.

L'editor fa parte del Core: si apre dal pannello operativo con le voci **Post**, **Pagine** e **Media**. È costruito su **Decap CMS** (open source, licenza MIT), servito dal nostro dominio. Non serve un account GitHub: si entra con utente, password e codice Authenticator del pannello.

## Per chi scrive

### Aprire e scegliere un contenuto
- **Post** apre l'elenco delle raccolte: per uPakk *Racconti*, *Articoli Calabria*, *Dispensa*, *Ricette*. **Pagine** apre le pagine libere. **Media** apre la libreria di foto e video.
- Il pulsante **← Pannello**, in basso a sinistra, torna alla dashboard.
- **+ <Raccolta>** crea un contenuto nuovo. L'indirizzo della pagina si ricava dal titolo.

### Scrivere
- A sinistra c'è l'**italiano** (lingua originale), a destra un'altra lingua (EN, PL: si cambia dal menu *Scrivendo in …*).
- **Anteprima nel sito** (pulsante con l'occhio, a destra): mostra la pagina vera del sito, con testata, menu, stili e piè di pagina, riempita con quello che stai scrivendo, anche prima di salvare. Si aggiorna mentre scrivi; i pulsanti IT/EN/PL cambiano lingua, *Apri in una scheda* la mostra a tutta pagina. Si disegna su una pagina già pubblicata dello stesso tipo (la stessa, se esiste); i dettagli che dipendono da altri contenuti (ricette correlate, collegamenti alla dispensa) restano quelli della pagina di partenza.
- I campi segnati *Obbligatorio in italiano* vanno compilati nella colonna italiana. Nelle traduzioni si compilano quando si traduce.
- **Testo**: Markdown con grassetto, corsivo, collegamenti, titoli, citazioni ed elenchi. Niente HTML: il Core lo rifiuta.
- **Blocchi della pagina** (Racconti, Articoli Calabria, Pagine): testo, foto, galleria, YouTube, Vimeo, video caricato. Si aggiungono con **+** e si spostano trascinandoli. Per YouTube e Vimeo basta incollare l'indirizzo del video.
- **Foto**: *Scegli una foto* o *Sostituisci* apre l'elenco con le anteprime e la ricerca. *Carica una foto tua* chiede una breve descrizione (testo alternativo, per chi non vede l'immagine e per Google) e la conferma dei diritti.

### Stato e pubblicazione
- Il campo **Stato** decide cosa va online: *Bozza* (visibile solo nell'anteprima dello staging), *Pubblicato*, *Programmato* con data e ora italiane in **Pubblica il**.
- **Salva → Salva ora** salva il contenuto; **Salva e crea nuovo** salva e apre un contenuto vuoto. "Duplica" non c'è. Il sito si aggiorna da solo entro pochi minuti (fase 1: build del sito; dalla fase 2 la pagina la scrive il Core in pochi secondi).
- Se due persone modificano lo stesso contenuto, il secondo salvataggio viene rifiutato: ricarica la pagina. Decap tiene una copia locale delle modifiche non salvate e la propone alla riapertura.
- Se un dato non va bene, in alto compare *Salvataggio della voce non riuscito* con il motivo (per esempio «title: al massimo 70 caratteri»). Non si salva nulla finché non lo correggi.

### Staging e Live: lavorare sullo staging, poi pubblicare su www
Lo staging ha un database suo. A ogni pubblicazione dello staging il Core vi copia i contenuti di www (`content-run.php seed --env=staging`), **tranne** quelli modificati o eliminati sullo staging e non ancora pubblicati su www, che restano come li hai lasciati.

Si può lavorare in due modi:
- **Live**: editor del pannello di www. Il contenuto va online al salvataggio (o con la pubblicazione, per i tipi non ancora gestiti dal Core).
- **Staging**: editor del pannello dello staging. Quando i contenuti sono pronti: pannello dello staging → **Pubblica su www** (Amministratore Operativo) o **Staging** (Amministratore Tecnico). L'elenco mostra solo ciò che è nuovo, modificato o eliminato sullo staging e non ancora pubblicato, anche una sola traduzione. Scegli i contenuti (o "Pubblica tutti") e premi: www li riceve subito, con le foto e i video che usano. **Nessuna conferma su www.**
- Un contenuto modificato **anche su www** dopo l'ultima copia nello staging non viene sovrascritto: il messaggio lo elenca. Per pubblicarlo comunque, spunta "Sovrascrivi" e ripeti.

**Collegamento (una volta sola, Amministratore Tecnico):**
1. pannello tecnico dello **staging** → Staging → *Collegamento con la produzione*: scrivi l'indirizzo del sito di produzione (anche un dominio diverso, per esempio `https://www.miosito.it`) e premi *Salva e genera la chiave*. La chiave (inizia con `tpsk1_`) si vede **una sola volta**: copiala;
2. pannello tecnico di **www** → Staging → incolla la chiave e premi *Attiva il collegamento*;
3. sullo staging, *Prova il collegamento*.

Per cambiare chiave: sullo staging spunta "Genera una nuova chiave", salva e incolla la nuova su www (la vecchia smette di funzionare). *Togli il collegamento* lo interrompe da entrambe le parti.

Sicurezza: lo staging non si collega mai al database di produzione, parla solo con l'API di www (`/backend/promote-api.php`). Ogni richiesta è firmata con la chiave (HMAC-SHA256) e ha ora e numero unico: una richiesta copiata, ripetuta o vecchia di più di 5 minuti viene rifiutata, e dopo 10 rifiuti l'indirizzo resta fuori per 10 minuti. La chiave è conservata cifrata in ciascun ambiente. I file arrivano a pezzi e si verificano con SHA-256 prima di scrivere qualsiasi dato. Su www i contenuti risultano scritti da `staging.<utente>`; il pannello di www mostra gli ultimi arrivi. Il selettore **Staging | Live** in testata (solo pannello tecnico) apre il pannello dell'altro ambiente.
Limite attuale: sul sito dello staging le foto caricate sullo staging non si vedono finché non sono pubblicate su www, perché lo staging mostra le foto prese da www (l'anteprima dell'editor invece le mostra).

### Indirizzo e eliminazione
- **Indirizzo della pagina**: per un contenuto nuovo si ricava dal titolo. Cambiarlo su un contenuto esistente crea un redirect 301 dal vecchio indirizzo: per i tipi scritti dal Core lo scrive il Core, per ricette, dispensa e articoli Calabria lo scrive la pubblicazione del sito (`build_redirects` in `types.json`). Per gli altri tipi è sospeso. Se l'indirizzo non contiene nessuna parola del titolo, il salvataggio lo segnala (SEO).
- **Indirizzo in questa lingua** (articoli Calabria e dispensa, `translated_slugs`): ogni traduzione ha il suo indirizzo, per esempio `/en/calabria/moving-to-calabria/` invece dello slug italiano. Se lo lasci vuoto si ricava dal nome del prodotto o dal titolo tradotto senza il sottotitolo; poi resta fisso anche se cambi il titolo. Cambiarlo crea un redirect 301 dal vecchio. Due pagine della stessa lingua non possono avere lo stesso indirizzo. Le ricette tengono lo slug italiano (nomi propri). Le traduzioni già pubblicate senza indirizzo proprio si sistemano con il workflow **cPanel - indirizzi tradotti** (prima l'elenco, poi "applica: si").
- **Redirect della build**: la pubblicazione scrive i 301 in fondo al `.htaccess` (blocco "TPS redirect (build)") e corregge i collegamenti interni scritti a mano verso gli indirizzi vecchi; il controllo "nessuna pagina sparita" ammette le pagine spostate con un 301.
- **Sezioni spostate** (`moved_sections` in `backend/site.php`, es. `['guide' => 'blog']`): dopo ogni pubblicazione il Core aggiunge allo stesso blocco un 301 generale per l'elenco e per ogni articolo, presente e futuro, in ogni lingua. Nessun elenco da mantenere; un redirect del singolo indirizzo ha la precedenza. Togliere la voce toglie i redirect.
- **Pagine scritte dal Core** (tipi accesi in `core_pages`): al salvataggio la pagina è già aggiornata sul sito dell'ambiente in cui stai lavorando, senza attendere la pubblicazione. Dettagli in [EDITOR-FASE2.md](EDITOR-FASE2.md).
- **Elimina** (in alto, solo Amministratore operativo; per le pagine libere chi gestisce le pagine): toglie il contenuto con le sue traduzioni. Se era online, la pagina sparisce dal sito, dalla sitemap e dalla ricerca con la pubblicazione (subito, per i tipi scritti dal Core); Google la toglie dai risultati. Lo storico delle versioni resta. Per nascondere una pagina senza eliminarla, mettila in *Bozza*.
- **Doppione**: quando premi *Elimina*, l'editor chiede l'indirizzo della pagina che resta (per esempio `fileja-alla-nduja`, va bene anche l'indirizzo intero copiato dal browser). Tutti gli indirizzi della pagina eliminata, in ogni lingua, portano lì con un redirect 301. Lascia vuoto per eliminare e basta; *Annulla* non elimina.

### Traduzioni
- Una traduzione salvata da una persona diventa *rivista* e *non automatica*: sul sito sparisce l'avviso di traduzione automatica.
- Una lingua lasciata vuota resta *mancante*. Se cambi l'italiano e non la traduzione, la traduzione resta com'era e risulta *da aggiornare*.
- Nelle ricette tradotte si traducono nome e quantità degli ingredienti; il collegamento alla dispensa resta quello italiano.

### Media
- Foto JPG, PNG o WebP fino a 10 MB: il Core le riduce a 2400 pixel e toglie i dati nascosti (posizione GPS, modello del telefono). Video MP4 o WebM fino a 200 MB, se il server lo consente; per i video lunghi meglio YouTube o Vimeo.
- Un file usato in un contenuto non si può eliminare. Solo chi gestisce i media elimina i file.
- I file stanno in `https://<sito>/media/anno/mese/` e sono compresi nel backup.

### Ruoli (catalogo del Core)
| Ruolo | Può |
|---|---|
| Amministratore operativo | tutto, comprese le pagine e gli script aggiuntivi |
| Responsabile editoriale | scrive, traduce, pubblica gli articoli; gestisce i media |
| Editor | scrive e traduce bozze, carica foto e video |
| Autore | scrive e traduce solo le proprie bozze |

### Script aggiuntivi (solo amministratori)
Per widget, mappe, moduli esterni o pixel di campagna. Solo indirizzi **https**; il codice non può contenere `</script>`; uno script che scrive cookie o traccia i visitatori richiede consenso e aggiornamento dell'informativa privacy prima della pubblicazione. Gli altri ruoli non li vedono e salvando non li cambiano.

## Per chi sviluppa

### Dove sta
| Parte | Percorso |
|---|---|
| Archivio, schemi, comandi | `backend/content/content-store.php`, `content-schema.php`, `content-cli.php`, `content-core.php` |
| File caricati | `backend/content/content-media.php` |
| API dell'editor e configurazione di Decap | `backend/content/content-editor.php` (classe `TpsContentEditor`) |
| Pagina e API HTTP | `backend/content/editor-http.php`; agganci in `backend/operational-auth.php` (sezioni `posts`, `pages`, `media`, `?editor_api=1`) |
| Interfaccia | `backend/editor/tps-editor.js` (backend `tps`, widget `tps-photo`, etichette), `tps-editor.css`, `tps-editor-boot.js` |
| Decap CMS | `backend/editor/vendor/`, copiato in build da `scripts/build-editor.sh` (versione fissata, non nel repository) |
| Foto del sito per il selettore | `backend/content-schemas/photos.json`, scritto in build da `scripts/editor-photos.mjs` |
| Anteprima nel sito | `backend/content/content-preview.php` (`TpsPreview`), indice `backend/content-schemas/pages-index.json` scritto in build da `scripts/editor-pages.mjs`; segni `data-tps-*` nelle viste |
| Migrazione Staging → Live | `backend/content/content-promote.php` (dati), `content-promote-api.php` (chiave, firma, ricezione, invio), `promote-http.php` (pannello), `backend/promote-api.php` (API di www) |
| Test | `tests/content-store.php`, `content-cli.php`, `content-editor.php`, `content-mysql.php`, `tests/e2e/editor.mjs` (browser, CSP vera) |

### Come funziona
- Decap parla con il Core tramite `POST ./?editor_api=1` (JSON, token CSRF nell'header `X-TPS-CSRF`, sessione del pannello operativo). Operazioni: `me`, `config`, `entries`, `entry`, `save`, `delete`, `preview`, `media`, `photos`, `upload`, `media_delete`, `history`.
- **Anteprima**: `preview` riceve il modulo (anche non salvato) e la lingua; `TpsPreview` prende una pagina pubblicata dello stesso tipo (indice `pages-index.json`), sostituisce le parti segnate dalle viste (`data-tps-content`, `data-tps-f` con `data-tps-fmt`, `data-tps-if`, `data-tps-md`, `data-tps-list`, `data-tps-photo`, `data-tps-blocks`, `data-tps-preview="hide"`) e scrive l'HTML nella cartella privata (uno per utente). Il pannello lo serve da `./?editor_preview=<nome>` (sessione, stessa origine, `noindex`). Un progetto che vuole l'anteprima segna così le sue viste.
- **Eliminazione**: `delete` (solo `posts.manage`/`pages.manage`); tabella `removed`: il ponte dai Markdown non ripesca il contenuto, l'export lo elenca (`removed`, fuori dal checksum) e la pubblicazione lo toglie anche dai Markdown della build di riferimento (`scripts/content-removed.mjs`).
- Ogni contenuto è un file virtuale `<tipo>/<slug>.json` con tutte le lingue (i18n `single_file`): `{"it": {campi, body, _stato, _pubblica_il, _slug, _rev}, "en": {...}, "pl": {...}}`. Una lingua mancante è un oggetto vuoto.
- La configurazione di Decap (raccolte, campi, widget, lingue) si genera dagli schemi del progetto (`backend/content-schemas/`) e dai permessi dell'utente: aggiungere un campo allo schema del tema lo porta nell'editor senza toccare il Core.
- Il Core valida tutto con lo schema (stesso contratto della build Astro) prima di salvare; ogni salvataggio è una revisione firmata e annullabile.
- CSP della pagina dell'editor: `script-src 'self'` (niente `unsafe-eval`; Decap salta la sola validazione della configurazione, fatta in CI), `style-src 'self' 'unsafe-inline'` per gli stili di Decap.
- Tabelle: prefisso storico `twc_p_tps_content_editor_` (era quello del plugin), ora del Core. Nessun dato spostato.
- Richiesta di pubblicazione: `<privato>/content/publish-request.json`, letta da `.github/workflows/contenuti-pubblica.yml` (fase 1).
- Cron orario del Core (`backend/tools/cron.php`): pubblica i contenuti programmati.

### Adottarlo in un altro Template (Fotovoltaico Pro)
1. Copiare `backend/content/`, `backend/editor/` (senza `vendor/`), gli agganci di `operational-auth.php` e `plugin-runtime.php`, `backend/tools/content-run.php` e `cron.php`.
2. Generare gli schemi del proprio tema in `backend/content-schemas/` (`node scripts/content-schemas.mjs`) e scrivere `types.json` (tipi, lingue, etichette).
3. In pubblicazione: `sh scripts/build-editor.sh <release>/backend/editor/vendor` e `node scripts/editor-photos.mjs --out <release>/backend/content-schemas/photos.json`.
4. Eseguire `tests/content-*.php` e `tests/e2e/editor.mjs`.
