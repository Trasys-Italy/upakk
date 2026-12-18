# Punti di ritiro IndaBox

Dal 17/12/2026 l'e-commerce è pronto per offrire, **solo in Italia**, i punti di ritiro **IndaBox** (bar, edicole, negozi) accanto a quelli InPost.

È una parte del plugin **`tps-shipping`** (vedi [README.md](README.md)) e resta **spenta** finché:
- non arrivano ID merchant e API key;
- non viene acceso in **Logistica → Impostazioni IndaBox**.

Decisione del titolare (17/12/2026), con due motivi:
- IndaBox è la rete di riserva rispetto a InPost;
- funziona con tutti i corrieri e accetta anche i deperibili.

## Come funziona IndaBox

IndaBox **non trasporta** i pacchi: è una rete di punti di ritiro.
1. Il pacco si spedisce con un corriere all'**indirizzo del punto**, intestato al cliente.
2. Si "segnala" la spedizione a IndaBox (`submitOrder`).
3. IndaBox risponde con il **codice di ritiro** (U…) e avvisa il cliente.

API merchant v1.2:
- guida: https://www.indabox.it/API_IndaBox_12.pdf
- pagina: https://www.indabox.it/api-integration/
- **chiamate**: POST `<base>/<script>.php` con `id_merchant`, `msg` (JSON) e `token` = HMAC-SHA256 di `msg` con chiave `id_merchant` + `apikey`;
- **basi**:
  - sandbox: `https://www.indabox.it/sandbox/v1.2`
  - produzione: `https://www.indabox.it/api/v1.2`, attiva solo dopo il contratto firmato, da spedire a merchant@indabox.it.

Usate da uPakk:
- `getPointsLatLng`: punti vicini;
- `submitOrder`: segnalazione;
- `getShipmentStatusbyTid`: stato del ritiro, con i valori "in attesa", "arrivata" e "conclusa";
- `countPointsComune`: prova del collegamento.

## Dove sta il codice

| File | Ruolo |
|---|---|
| `src/indabox.php` (plugin) | Client firmato, impostazioni, cache delle ricerche (24 h per zona e raggio), punti già visti (90 giorni), segnalazioni (`twc_p_tps_shipping_indabox`), stato del ritiro |
| `backend/pudo/api.php` (Core) | tramite il servizio `pickup.points` del plugin, `nearest` aggiunge i punti IndaBox vicini (tipo `I`, codice `IBX-<pointid>`). `&kind=I` mostra solo IndaBox; "Negozi" include IndaBox; "Locker" li esclude. Se IndaBox non risponde, la mappa continua con InPost |
| `src/components/PickupMap.astro` | Segnaposto giallo, filtro "IndaBox", e al checkout la casella obbligatoria **"accetto le condizioni del servizio IndaBox"** (`indabox_terms`), richiesta dal contratto merchant |
| `backend/shop/api.php` (Core) | Chiede al plugin (`pickup.points` → `check`) di verificare il punto `IBX-`: accettato solo se IndaBox è acceso, il punto è stato visto in una ricerca recente e le condizioni IndaBox sono accettate |
| `src/panel.php` (plugin) | Logistica: per gli ordini con punto IndaBox mostra l'indirizzo a cui spedire, "Segnala a IndaBox" (password + codice Authenticator), codice e stato; pannello **Impostazioni IndaBox** |

## Credenziali

- Secret GitHub `INDABOX_MERCHANT_ID` e `INDABOX_API_KEY` nell'ambiente `cpanel-upakk`.
- A ogni deploy di staging finiscono in `~/upakk-private/staging/indabox.json` (0600).
- Mai nel repository né in chat.
- Se l'API key viene esposta, la rigenera un amministratore IndaBox.

## Accensione (titolare)

1. Account **Merchant** su indabox.it, richiesto il 17/12/2026 dal modulo di supporto: nel profilo compaiono ID merchant e API key.
2. Aggiungi i due secret e rilancia il deploy dello staging.
3. In **Logistica → Impostazioni IndaBox** lascia "Sandbox" e premi "Prova collegamento IndaBox".
4. Accendi "Mostra i punti IndaBox al checkout" e salva con il codice Authenticator. Poi prova un ordine di test con un punto IndaBox e la segnalazione in sandbox.
5. Dopo il contratto firmato con IndaBox: passa a "Produzione".

Le segnalazioni usano il riferimento `UPK-TEST-<ordine>` in sandbox e `UPK-<ordine>` in produzione, così le prove non bloccano l'ordine vero.

## Limiti e punti aperti

- IndaBox non accetta pacchi oltre **0,2 m³** o **500 €**. Sul peso la pagina dice 20 kg in un punto e 15 kg in un altro: il modulo usa **15 kg** finché IndaBox non conferma. La divisione dei pacchi pesanti non è ancora collegata a questo limite.
- **Corriere verso il punto**: da decidere. InPost consegna ai suoi punti, mentre la consegna a indirizzo ha tariffe diverse. Oggi la Logistica mostra l'indirizzo e la spedizione si crea a mano con il corriere scelto.
- **Prezzo della spedizione** verso IndaBox: per ora uguale a InPost.
- Ogni ricerca di punti nuova chiama IndaBox, ma la cache di 24 ore per zona limita le chiamate. Da chiarire con IndaBox se le ricerche consumano crediti.

## Test

- `tests/IndaboxTest.php` del plugin: firma, impostazioni, punti, cache, messaggio, errori.
- `tests/indabox-mysql.php` (CI): segnalazione, errore con nuovo tentativo, doppioni, stato, riferimento di produzione.
- `tests/shipping-plugin-mysql.php` (CI): mappa e checkout con il plugin acceso, spento, disattivato e con IndaBox non raggiungibile.
- Finto server IndaBox in `tests/fixtures/indabox/` del plugin.
