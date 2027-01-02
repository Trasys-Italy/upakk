# Editor del Core — fase 2: pagine generate dal Core

Stato: in corso dal 4 dicembre 2026 (regole TPS v1.2 §9). Decisione del titolare: pubblicazione dei contenuti senza GitHub, in pochi secondi. Il motore è del Core e vale per tutti i Template; si collauda prima sulle viste del tema base TPS (Pagine, Post, elenco del blog), poi sulle viste dei progetti (uPakk: Ricette, Dispensa, Articoli Calabria, elenchi, home).

## Principio
**Astro disegna, il Core riempie.** Il tema produce in build, oltre alle pagine, i **modelli** di ogni vista: la stessa pagina con segnaposto al posto dei dati. Il Core, al salvataggio, riempie il modello con i dati dell'archivio e scrive i file HTML statici. Il PHP non disegna nulla: tutto il markup viene da Astro. L'unica trasformazione fatta dal Core è il **Markdown** dei testi, e deve risultare identica ad Astro.

## Tappe
| # | Tappa | Stato |
|---|---|---|
| 1 | Markdown → HTML nel Core identico ad Astro (`backend/content/content-markdown.php`); prova su casi di prova e su tutti i testi dei contenuti, in CI | **fatto** (35 casi + 85 testi identici) |
| 2 | Modelli dal tema (`TPS_MODELS=1`): viste in "modo modello" con segnaposto e zone, resi **dalla rotta del progetto** (`modelPaths()` + `Model.astro`: Astro include gli stili di tutti i componenti importati dalla rotta, non solo di quelli usati); varianti solo dove cambia il markup fuori dalle zone (foto in testata, script del video, avviso di traduzione automatica, robots, lingue presenti); catalogo dei frammenti | **fatto** per Pagina e Post (progetto di partenza) |
| 3 | Mappa degli indirizzi esportata dal tema (`/_tps/modelli/index.json`: tipo × lingua → percorso, date, foto, origine dei media) | **fatto** per Pagina, Post, elenco del blog |
| 4 | Generatore nel Core (`backend/content/content-pages.php`): riempie il modello con l'escape di Astro per ogni punto, compone foto, blocchi e video dai frammenti (script del video dopo il primo uso). Scrittura sul sito (`backend/content/content-publish.php`, `TpsPagePublisher`): pagine del contenuto in ogni lingua, elenco del blog, sitemap (solo produzione), redirect 301 in un blocco del `.htaccess`, pagine tolte (bozza in produzione, traduzione assente, vecchio indirizzo); indirizzo già usato da un'altra pagina rifiutato | **fatto** per Pagina, Post, elenco del blog |
| 5 | Prova "HTML identico" (`tests/e2e/pages-identity.mjs`, in CI): contenuti di prova ricchi sul progetto di partenza, ogni Pagina e Post del Core confrontati byte per byte con Astro; poi il Core riscrive tutto il sito (pagine, elenco del blog, sitemap) e il sito deve tornare identico; cambio di indirizzo, bozze, blog vuoto, salvataggio dall'editor | **fatto**: 12 pagine e 37 file identici. Da estendere a uPakk |
| 6 | Interruttore per tipo e ambiente (`core_pages` in `content-schemas/types.json`): un tipo passa al Core solo con la prova verde; prima sullo staging, poi su www. I tipi passati non hanno più bisogno della pubblicazione via GitHub | **interruttore fatto**; uPakk tutto spento (la home mostra gli ultimi racconti e non è ancora un modello) |
| 7 | Anteprima vera nell'editor (pagina generata in una cartella privata) | da fare |

## Siti con viste proprie, home e contenuti veri (02/01/2027, segnalazione #204)
- **Perché**: la pubblicazione via GitHub parte da un workflow programmato, che GitHub avvia anche con ore di ritardo. Un articolo non deve dipendere da quel ritardo.
- **Elenco e home del progetto**: la rotta passa le viste al modello (`<Model {...Astro.props} Blog={Blog} Home={Home} />`); le viste accettano `model`/`path` e usano `modelPosts()` di `lib/model`. `blog.homePosts` in `src/tps.config.ts` accende la home, `blog.covers` indica le copertine degli articoli senza immagine nel testo.
- **Costrutti non coperti** (blocchi di codice, note, caselle, indirizzi nudi, HTML…): `TpsMarkdown::unsupported()` li riconosce e quella pagina la costruisce Astro via GitHub. Nell'attesa non compare in elenco, home e sitemap, così nessun collegamento porta a un 404.
- **Prova sui contenuti veri**: `php scripts/content-pages-check.php dist content-export.json` a ogni pubblicazione. Un contenuto reso in modo diverso resta ad Astro (`solo-astro.txt`); se sono diversi elenco, home o sitemap si pubblica senza modelli e tutto torna a passare da GitHub.
- **Riparazione**: con una richiesta di pubblicazione in attesa, il cron orario del Core riscrive le pagine dei tipi accesi.
- **Accendere un sito**: `core_pages` in `types.json`, `TPS_MODELS=1` nella build, `content-models.sh` nel pacchetto, la prova qui sopra prima del pacchetto, `content-run.php pages` dopo la copia dei file. Esempio: `Trasys-Italy/trasys`.

## Segnaposto (in uso)
- `⟦t:campo⟧` testo (il Core applica l'escape HTML), `⟦a:campo⟧` valore di attributo, `⟦h:campo⟧` HTML già pronto (corpo Markdown, blocchi, JSON-LD).
- Parti facoltative: `<!--tps:if campo-->…<!--tps:/if-->`; ripetizioni: `<!--tps:each lista-->…<!--tps:/each-->`.
- Componenti con più forme (foto con credito Wikimedia, foto propria, segnaposto; YouTube, Vimeo, video caricato): il modello contiene un **catalogo di frammenti**, uno per forma, prodotti da Astro con i loro attributi di stile; il Core sceglie il frammento e lo riempie.
- Stili: Astro include quelli di tutti i componenti importati dalla rotta, quindi i modelli escono dalla rotta del progetto. Script dei componenti (es. video): Astro li scrive una volta, dopo il primo uso; il Core fa lo stesso.
- Varianti della pagina solo per ciò che cambia fuori dalle zone: il Core sceglie la variante che corrisponde al contenuto.

## Scrittura sul sito (tappa 4)
- **Quando**: al salvataggio nell'editor (tipi accesi nell'ambiente), alla scadenza di un contenuto programmato (cron del Core) e dopo ogni deploy (`content-run.php pages`, riallinea il sito appena copiato e il blocco dei redirect). Se la scrittura fallisce, il salvataggio resta e si chiede la pubblicazione via GitHub.
- **Dove**: nell'ambiente in cui si edita (staging o produzione). I modelli stanno in `backend/content-models/` (protetti, `Require all denied`), portati dal deploy con `scripts/content-models.sh` insieme a `paths.txt`, l'elenco delle pagine costruite da Astro.
- **Interruttore** in `content-schemas/types.json`: `"core_pages": {"staging": ["pages", "blog"], "production": []}`. Senza modelli o con i tipi spenti il Core non scrive nulla.
- **File**: scrittura atomica (file temporaneo + rinomina); una cartella si toglie solo se resta vuota. Mai percorsi in `/backend/`, `/_tps/`, `/media/`.
- **Sitemap** (solo produzione): il Core toglie e rimette le righe del contenuto con le regole del tema (racconti pubblicati in tutte le lingue, elenco del blog se c'è almeno un racconto, pagine libere non in bozza e non `noindex` nelle lingue in cui esistono). Il progetto di partenza ora elenca anche le pagine libere, come uPakk.
- **Redirect**: blocco `# BEGIN TPS redirect … # END TPS redirect` nel `.htaccess` del sito (`RedirectMatch 301`, una riga per lingua, solo verso pagine esistenti); il resto del file non si tocca, copia in `.htaccess.tps-bak`. Il cambio di indirizzo è di nuovo disponibile per i tipi accesi (`TpsContentStore::$renameTypes`).
- **Indirizzi occupati**: un contenuto nuovo o rinominato non può prendere l'indirizzo di una pagina del sito (`paths.txt`), dell'elenco del blog o di un altro contenuto: l'editor lo rifiuta prima di salvare.
- **Elenco del blog**: modello `blog/<lingua>/vuoto-{0|1}`, zona `posts` con i frammenti `blog:item:draft-{0|1}`.

## Regole
- Nessuna pagina indicizzata può sparire; un cambio di indirizzo vale solo quando il Core applica il redirect 301. Il **cambio di indirizzo** vale solo per i tipi le cui pagine le scrive il Core nell'ambiente (lì il redirect è nel `.htaccess`); per gli altri resta sospeso (editor e richieste di Claude).
- Un tipo di contenuto resta sulla pubblicazione via GitHub finché la sua prova "HTML identico" non è verde.
- Nessuna spesa in più: tutto gira sull'hosting attuale (PHP), Node solo su GitHub per i modelli quando cambia la grafica.
