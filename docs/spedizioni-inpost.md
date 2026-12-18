# Spedizioni InPost (API Global)

Dal 03/12/2026 le spedizioni si creano con l'**API InPost Global** (contratto InPost Smart, Merchant Portal). Il robot InPost Direct previsto il 29/11 non è mai stato realizzato: questo modulo lo sostituisce.

Modulo locale uPakk, candidato futuro **TPS Shipping Plugin**:

| File | Ruolo |
|---|---|
| `backend/shipping/inpost-shipping.php` | Token OAuth, organizzazioni, creazione spedizione, etichetta, impostazioni, tabella `twc_shop_shipments` |
| `backend/shipping/shipping-actions.php` | Azioni della dashboard Logistica (`ship_create`, `ship_label`, `ship_settings_save`, `ship_test`) e codice Authenticator |
| `backend/shipping/shipping-view.php` | Pannelli "Spedizioni InPost" e "Impostazioni InPost" nella sezione **Logistica** |

## Credenziali

Sono le stesse dei punti di ritiro:
- secret GitHub `INPOST_GLOBAL_ID` (Client ID) e `INPOST_GLOBAL_KEY` (Client Secret) nell'ambiente `cpanel-upakk`;
- a ogni deploy di staging finiscono in `~/upakk-private/staging/inpost-global.json` (0600).

Mai nel repository, che è pubblico, e mai in chat. L'account InPost è **solo di produzione**: non esiste un ambiente di prova.

Sul Merchant Portal l'app (`upakk-ecommerce`, Client Credentials Flow) può avere tutti gli scope. Il sito chiede a InPost solo quelli accesi in **Impostazioni InPost → Permessi**. Al primo avvio sono accesi:
- punti;
- spedizioni (scrittura e lettura);
- tracking;
- organizzazioni.

## Flusso

1. L'ordine è pagato (PayPal) e compare in **Logistica → Spedizioni InPost**.
2. L'operatore controlla il modulo, che è precompilato dall'ordine:
   - destinatario: nome, cognome, email e cellulare. Il cellulare viene convertito in E.164 (+39 / +48);
   - codice del punto di ritiro;
   - taglia S/M/L, dedotta dal pacco;
   - peso, da inserire.
3. Inserisce il **codice Authenticator** (obbligatorio finché è acceso "Codice Authenticator obbligatorio") e preme **Crea spedizione**.
4. Il sito chiama `POST /shipping/v2/organizations/{id}/shipments` con `X-Deduplication-Id` fisso per ordine + pacco. Se il tentativo fallisce, si riprova senza creare doppioni.
5. Il tracking viene salvato e l'etichetta **PDF A4** (un quarto di pagina) viene scaricata subito in `~/upakk-private/<env>/shipping/labels/`. Il pulsante **Etichetta PDF** la scarica di nuovo, anche più tardi.

Regole:
- **una spedizione per pacco**, al massimo due pacchi per ordine;
- verso l'estero il vano C è alto 39 cm;
- la spedizione parte dall'Italia (`origin.countryCode = IT`). `shippingMethod` vale `PUDO` (porto i pacchi a un InPost Point) oppure `HUB` (ritiro in magazzino), da impostare nelle impostazioni;
- **paesi di destinazione**: solo Italia all'inizio. La Polonia si accende quando InPost conferma la tratta Italia → Polonia sul contratto;
- l'API non ha un modo per annullare un'etichetta: per annullarla si usa il modulo di assistenza business InPost (https://inpost.it/contattaci).

## Sicurezza

- Azioni riservate ai permessi `logistics.manage` o `commerce.manage`, con CSRF e sessione operativa come tutte le azioni del pannello.
- Codice Authenticator:
  - per ogni spedizione, finché la fase di test non è chiusa;
  - **sempre** per salvare le impostazioni, anche per spegnere l'obbligo;
  - il codice vale una volta sola (`last_step`) e i tentativi sono limitati dallo stesso limitatore del login.
- Ogni azione va nel registro di sicurezza: `ship_create`, `ship_label`, `ship_settings_save`, `ship_test`.
- "Prova collegamento" chiede un token e legge le organizzazioni, senza creare spedizioni. Se c'è una sola organizzazione, il suo ID viene salvato da solo.

## Test

- `tests/shipping.php` e `tests/shipping-view.php`: suite PHP.
- `tests/shipping-mysql.php`: CI con MySQL. Usa un finto server InPost (`tests/fixtures/inpost/`), quindi nessuna chiamata reale e nessun costo.

## Da fare

- Tracking e webhook (stati automatici, promemoria al cliente il giorno 2: la giacenza nel punto è di 3 giorni).
- Sync dei punti dalla Location API con `locationType` per il blocco estivo dei soli locker all'aperto (decisione del 03/12/2026).
- Chiedere a InPost:
  - il formato esatto di `pointId` (oggi si toglie l'eventuale prefisso `IT_`);
  - il valore di `shippingMethod` per il ritiro in magazzino;
  - la tratta IT→PL.

Per gli ordini con un punto **IndaBox** la Logistica mostra invece l'indirizzo del punto e la segnalazione a IndaBox: vedi [indabox.md](indabox.md).
