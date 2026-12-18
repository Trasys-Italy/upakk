# TPS Shipping (`tps-shipping`)

Plugin unico delle spedizioni (decisione del titolare, 18/12/2026). Contiene due parti:
- **InPost**: spedizioni create con la Global API dalla dashboard Logistica, etichette PDF, impostazioni e permessi InPost. Dettagli: [README-inpost.md](README-inpost.md).
- **IndaBox**: punti di ritiro nella mappa del checkout (solo Italia), condizioni IndaBox, segnalazione dell'ordine e stato del ritiro. Dettagli: [README-indabox.md](README-indabox.md).

Richiede il **Runtime 1.8** del Core ([PLUGIN-RUNTIME.md](../../../docs/tps/PLUGIN-RUNTIME.md)).

## Capacità

| Capacità | Uso |
|---|---|
| `panel.operational` | tre riquadri nella sezione **Logistica** (`opPanel`): Spedizioni, Impostazioni InPost, Impostazioni IndaBox; azioni `p_ship_*` e `p_ibx_*` |
| `db.own-tables` | `twc_p_tps_shipping_inpost` (spedizioni), `twc_p_tps_shipping_indabox` (segnalazioni) |
| `service` | `pickup.points`: punti IndaBox per `backend/pudo/api.php` e verifica del punto per `backend/shop/api.php` |
| `http.outbound` | Global API di InPost, API merchant di IndaBox |
| `commerce.read` | ordini pagati letti tramite il Core, già decifrati, in sola lettura |
| `credentials.read` | `inpost-global.json` e `indabox.json`, scritti dal deploy nella cartella privata |

## Sicurezza

- Azioni riservate ai permessi del Core `logistics.manage` o `commerce.manage`, con CSRF del Core.
- Con l'interruttore "Password e codice Authenticator obbligatori" acceso, che è il default nella fase di test:
  - creare una spedizione (`p_ship_create`) e segnalare a IndaBox (`p_ibx_submit`) chiede la **riconferma del Core**, cioè password + codice Authenticator. Il codice è valido una volta sola e i tentativi sono limitati;
  - le varianti `_free` funzionano solo con l'interruttore spento.
- Salvare le impostazioni InPost o IndaBox chiede **sempre** la riconferma.
- Impostazioni, etichette e cache stanno nella cartella dati del plugin (`plugin-data/tps-shipping/`, 0700/0600).
- Le credenziali restano dove le scrive il deploy e il plugin non le copia.

## Attivazione

1. Pubblicazione dello staging: il plugin arriva in `backend/plugins/tps-shipping/`.
2. Pannello tecnico → **Plugin** → *Attiva* `tps-shipping`. Il Core chiede password + Authenticator, fa il backup e crea le tabelle.
3. Pannello operativo → **Logistica**: compaiono i riquadri del plugin. Si salvano le impostazioni InPost (mittente) e IndaBox (acceso, sandbox).

Con il plugin spento:
- la mappa mostra solo i punti InPost del Core;
- la Logistica mostra solo le parti del Core, cioè il blocco estivo dei locker.

## Test

- `tests/InpostTest.php`, `tests/IndaboxTest.php` e `tests/PanelTest.php`: suite PHP, con finti server InPost e IndaBox.
- Nella cartella `tests/` del repository, in CI con MySQL: `shipping-mysql.php`, `indabox-mysql.php` e `shipping-plugin-mysql.php`. Quest'ultimo copre runtime, attivazione, riquadri, mappa pubblica e checkout.
