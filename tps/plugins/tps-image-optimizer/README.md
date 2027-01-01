# TPS Image Optimizer

Plugin comune TPS, per tutti i progetti. Crea le versioni leggere delle foto seguendo le regole di Google (PageSpeed/Lighthouse). Gli originali non si toccano mai.

Contratto con il Core: [docs/tps/IMMAGINI.md](../../../docs/tps/IMMAGINI.md), capacità `images.variants`.

## Cosa fa

| Dove | Cosa |
|---|---|
| `<sito>/media/**`, foto caricate nell'editor | crea le varianti `-480/800/1200/1600.webp` (e `.avif` se il server lo sa scrivere) accanto all'originale; le pagine le usano in `<picture>` |
| `<privato>/catalog/media/`, foto dei prodotti dell'e-commerce | come sopra; lo shop le chiede con `api.php?action=img&f=…&w=800` |
| resto del sito pubblicato (tema, `/foto/` Wikimedia, `/brand/`…) | **solo controllo** (peso, misure, varianti presenti): la build li sovrascrive a ogni pubblicazione, quindi le loro varianti si fanno in build |

Cartelle e file esclusi:
- mai lette: `/backend/`, `/_tps/`, file e cartelle nascosti;
- mai seguiti: i collegamenti simbolici.

### Quando lavora
- **Foto nuove**:
  - subito dopo il caricamento (editor o anagrafica prodotti), con il servizio `images.optimize` chiamato dal Core, al massimo 15 secondi;
  - ogni ora (cron del Core, minuto 7): un lotto di 120 secondi (impostabile) per quelle sfuggite. Riparte dal punto lasciato.
- **Ogni notte**: elenco delle foto della build e controllo delle **regole Google** sulle pagine pubblicate.
- **Dal pannello**: "Ottimizza adesso" lavora al massimo 20 secondi, perché il pannello tiene bloccata la sessione.

### Regole di creazione delle varianti
- Le varianti sono **solo più strette dell'originale**: una foto da 1000 px ha le varianti 480 e 800.
- Qualità: WebP 75, AVIF 50 (impostabili). Un PNG con trasparenza diventa WebP con canale alfa. I JPG con rotazione EXIF vengono ruotati.
- **Scrittura atomica**: file temporaneo nascosto nella stessa cartella, poi `rename`. Le varianti hanno gli stessi permessi dell'originale.
- **Rigenerazione** quando la variante manca, è vuota o è più vecchia dell'originale.
- **Varianti orfane** (originale cancellato): si cancellano, ma solo quelle con i nomi del Core (`<id>-<esadecimale>-<w>.webp`).
- **Memoria**: prima di aprire una foto si verifica `memory_limit`, circa 5 byte per pixel. Oltre 40 megapixel la foto non si apre.

### Regole Google controllate sulle pagine
Le pagine sono quelle della sitemap; i file sono quelli statici del sito, senza richieste web.

| Gravità | Segnalazione |
|---|---|
| Errore | `<source>` che punta a un file inesistente |
| Errore | foto inesistente |
| Errore | prima foto grande con `loading="lazy"` |
| Errore | file scaricato da un telefono oltre 200 KB (impostabile) |
| Avviso | foto senza `width`/`height` |
| Avviso | prima foto grande senza `fetchpriority="high"` |
| Avviso | foto servita più larga del doppio della misura mostrata |
| Avviso | JPG/PNG oltre 100 KB senza WebP/AVIF |
| Avviso | `alt` mancante |
| Info | foto lontane dalla parte visibile senza `lazy` |

Come vengono stimate:
- **Telefono**: come Lighthouse, 412 px di larghezza e densità 1,75.
- **Computer**: 1350 px.
- **Misura mostrata**: dal `sizes` della foto, altrimenti da `width`.

## Pannello tecnico: sezione "Foto"
Riquadri a scomparsa con lo stato accanto al nome:
1. **Stato del server**: GD, WebP e AVIF (prova vera di scrittura), memoria, tempo.
2. **Foto e risparmio**: totali per area, peso degli originali, peso tipico scaricato, "Ottimizza adesso".
3. **Le 20 foto più pesanti**.
4. **Regole Google nelle pagine**, con esempi, e "Controlla le pagine adesso".
5. **Impostazioni**: larghezze, qualità, AVIF sì/no, peso massimo, secondi per giro, host.
6. **Ultimi lavori**.

In ogni riquadro, "Ultimo tentativo" mostra l'esito dell'ultima azione, visibile per 24 ore.

## Correzione degli errori
- **«Correggi errore»** accanto a ogni segnalazione, oppure **correzione automatica** a ogni controllo (Impostazioni, spenta all'inizio).
- Cosa corregge: `alt`, `width`/`height` (SVG compresi, dal `viewBox`), priorità della prima foto grande, `lazy` per quelle lontane, variante WebP più leggera. Gli originali non si toccano.
- Cosa non corregge: i file mancanti, da ricaricare nell'editor.
- **Ogni pubblicazione del sito riscrive le pagine e annulla le correzioni**: con la correzione automatica accesa tornano al controllo notturno, oppure subito con «Controlla le pagine adesso».

## Servizi
- `images.optimize`: `fn(string $file): array`. Crea subito le varianti di una foto dell'editor o dell'e-commerce.
- `images.summary`: `fn(): array`. Restituisce i totali e l'esito del controllo delle pagine, per altri plugin (per esempio il SEO Manager).

## Dati
- **Tabelle**:
  - `twc_p_tps_image_optimizer_files`: indice delle foto, con peso, misure, varianti, stato;
  - `twc_p_tps_image_optimizer_runs`: registro degli ultimi 200 lavori.
- **Cartella privata** `plugin-data/tps-image-optimizer/`: `settings.json`, `audit.json`, `state.json`, `last-actions.json`, `fixes.json` (ultime 200 correzioni).

## Attivazione
1. Pannello tecnico → **Plugin** → *TPS Image Optimizer* → Attiva. Le capacità da approvare sono: sezione, azioni, cron, tabelle proprie, servizi, `images.variants`.
2. **Foto** → "Ottimizza adesso". Il resto lo fa il cron.
3. **Foto dell'editor**: le pagine già pubblicate prendono le varianti alla pubblicazione successiva del sito, perché l'export porta `srcset`.
4. **Shop**: subito, perché il catalogo elenca le varianti a ogni richiesta.

**Spegnere il plugin**:
- il Core smette di usare le varianti e il sito torna come prima;
- i file restano su disco.

## Test
- `tests/PluginTest.php`: runtime, varianti reali con GD, contratto del Core, servizio dopo il caricamento, orfane, scadenze, regole Google, pannello senza stili e script in linea.
- `tests/image-optimizer-mysql.php`: MySQL 8.4 in CI.
