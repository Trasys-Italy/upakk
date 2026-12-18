# Punti di ritiro InPost

Decisioni del titolare (29/11/2026):
- si parte con **Italia e Polonia** (catalogo `ship_to`: IT, PL); gli altri paesi tornano quando ci saranno le convenzioni InPost;
- **Italia: negozi InPost Point e locker** (dal 30/11/2026, decisione Logistica approvata dal titolare) con **blocco estivo** dei locker; **Polonia: negozi (PaczkoPunkt) e locker (Paczkomat)**. I paesi con locker sono in `PUDO_LOCKER_COUNTRIES` (`backend/pudo/pudo-core.php`).

## Componenti

| Parte | File | Ruolo |
|---|---|---|
| Pagina pubblica | `src/views/Pickup.astro` (rotta `pickup`: `/punti-di-ritiro/`, `/pl/punkty-odbioru/`, …) | Mappa + "Come funziona il ritiro", link dalla home |
| Mappa | `src/components/PickupMap.astro` | Leaflet (npm) + OpenStreetMap. `mode="browse"` (pagina) o `mode="checkout"` (campi `pudo_id`, `pudo_cc`, `pudo_name`, `pudo_address` + evento `upakk:pudo-selected`) |
| API | `backend/pudo/api.php` | `action=points&cc=XX` (tutti i PUDO del paese), `action=nearest&cc=XX&q=…` o `&lat=…&lng=…` (i 5 più vicini, il primo è il più vicino) |
| Dati | `backend/pudo/sync.php` (solo CLI) | Scarica i punti InPost, scarta locker e punti non attivi, salva `pudo-XX.json` nella **directory privata** (`~/upakk-private/<env>/pudo/`), fuori dal webroot che il deploy sostituisce |
| Cron | workflow **"cPanel - cron punti di ritiro (staging)"** | Cron orario; lo script aggiorna solo se i dati hanno più di 20 ore |

## Criteri (uguali per pagina e checkout)

- Paesi = `ship_to` del catalogo (gli stessi del checkout).
- Punti di tipo `pop` (negozio, "P"); `parcel_locker` ("L") solo nei paesi di `PUDO_LOCKER_COUNTRIES`; esclusi i tipi sconosciuti e gli stati `NonOperating`, `Disabled`, `Removed`, `Overloaded`.
- Punto più vicino: geocodifica dell'indirizzo con Nominatim (OpenStreetMap, cache 90 giorni, massimo 1 richiesta/s), poi distanza in linea d'aria.
- Il punto salvato dal cliente nella pagina pubblica resta nel suo browser; al checkout vince il punto più vicino all'indirizzo, se presente.

## Paesi e fonti dati

Paesi = `ship_to` del catalogo: oggi **IT, PL**. Le fonti per ES, BE, NL, LU restano pronte per quando quei paesi torneranno nel catalogo.

| Paese | Fonte | Stato |
|---|---|---|
| IT | elenco pubblico `api-it-local-points.easypack24.net` | attivo |
| PL | elenco pubblico `api-pl-points.easypack24.net` | attivo |
| ES, BE, NL, LU (fuori catalogo per ora) | **InPost Global API** `api.inpost-group.com/location/v1/points` (OAuth2 client credentials, scope `api:points:read`) | si attiva con le credenziali |

### Attivare Spagna, Belgio, Olanda e Lussemburgo
1. Ottenere client ID e chiave segreta della Global API da InPost (Integration Team o merchant.inpost-group.com), con il permesso `api:points:read`.
2. In GitHub > Settings > Environments > `cpanel-upakk` aggiungere i secret `INPOST_GLOBAL_ID` e `INPOST_GLOBAL_KEY` (variabile opzionale `INPOST_GLOBAL_API` = `stage` per l'ambiente di prova InPost).
3. Al deploy successivo (o con il workflow "cPanel - cron punti di ritiro") le credenziali finiscono in `~/upakk-private/staging/inpost-global.json` (0600) e il cron scarica i quattro paesi entro un'ora.
4. Controllare `~/upakk-private/staging/pudo-sync.log`: lo schema completo dei punti Global (nomi, indirizzo, orari) va confermato al primo download reale; il filtro `type=PUDO` ha un ripiego automatico se l'API non lo accetta.

## Da fare

- Con Italia e Olanda nel catalogo il checkout accetta ordini anche verso IT e NL, con la stessa spedizione inclusa.
- ~~Collegare `PickupMap` al checkout~~ fatto (30/11/2026): vedi "Checkout" sotto.
- ~~Aggiornare i testi "locker"~~ fatto nelle 5 lingue: negozi InPost Point ovunque, Paczkomat in Polonia.
- Volumi alti: valutare un servizio di geocodifica e di mappe a pagamento (policy d'uso di Nominatim e delle tile OSM).

## IndaBox (Italia)
- Punti IndaBox nella stessa mappa tramite il plugin `tps-shipping` (servizio `pickup.points`), spenti finché non si accendono in Logistica: vedi [README-indabox.md](../tps/plugins/tps-shipping/README-indabox.md).

## Etichette
- **Dal 03/12/2026: API InPost Global** dalla dashboard Logistica, vedi [README-inpost.md](../tps/plugins/tps-shipping/README-inpost.md). Le righe sotto sono i canali precedenti, restano come piano B.
- Italia → Italia: InPost Direct (S 4,99 / M 5,99 / L 6,99 €, IVA inclusa).
- Italia → Polonia: InPost Easy (inposteasy.com), consegna a Paczkomat o PaczkoPunkt: S 8,99 / M 9,99 / L 11,99 € IVA inclusa (prezzi rilevati il 29/11/2026). Il formato grande per l'estero è **39 × 38 × 64 cm**.

## Checkout (30/11/2026)

Secondo la guida InPost per il checkout internazionale (18/05/2026):
- blocco **Consegna con InPost** nella pagina del pacco: per ogni paese il nome del servizio (`InPost`, `InPost International`), il tipo di punto e i tempi accanto al prezzo (`backend/commerce/shipping.json`; `eta_days: null` = "in verifica");
- pulsante con il testo ufficiale InPost nella lingua del sito ("Selezionare un punto di ritiro", "Wybierz punkt odbioru", …) che apre `PickupMap` in una finestra: 100% dello schermo su mobile, 90% su desktop;
- senza punto scelto il modulo non parte (messaggio e riapertura della mappa); senza JavaScript resta il ripiego paese + codice;
- backend (`commerceValidateCheckout`): il paese è quello del punto (`pudo_cc`), il punto deve esistere tra quelli sincronizzati del paese (`commercePickupKnown`), nell'ordine si salva `CODICE | nome | indirizzo` cifrato; `commercePickupId()` restituisce il codice per le spedizioni InPost ([README-inpost.md](../tps/plugins/tps-shipping/README-inpost.md)).

## Blocco estivo dei locker (30/11/2026)

`backend/pudo/locker-season.php`, per paese (oggi solo `IT`, default in `PUDO_SEASON_DEFAULTS`):
- **Segui le date** (default): locker nascosti dal **01/05** (incluso) al **01/10** (escluso), ogni anno, a mezzanotte ora di Roma. Funziona anche con un periodo a cavallo d'anno.
- Forzature: **blocco sempre attivo** (solo negozi) / **blocco sempre spento**; restano finché non si torna su "segui le date".
- Effetto: l'API dei punti toglie i locker da mappa, elenco e "più vicino"; il checkout rifiuta un locker scelto quando il blocco è attivo. Gli ordini già confermati non cambiano. Cache dei punti per i paesi stagionali: 10 minuti.
- Dashboard operativa, sezioni **E-commerce** e **Logistica** (permessi `commerce.manage` o `logistics.manage`): stato attuale ("visibili / nascosti fino al …"), prossimo cambio, modalità e date. Ogni salvataggio va nel registro di sicurezza (`pudo_season_save`). File: `<privata>/pudo/locker-season.json` (0600).
- Backlog (Logistica §3): prodotti `teme_caldo` → solo negozi tutto l'anno, con l'anagrafica prodotti.
