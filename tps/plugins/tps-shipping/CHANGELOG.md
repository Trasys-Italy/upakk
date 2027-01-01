# Changelog — tps-shipping

## 0.1.1 — 01/01/2027
- Nome del sito e identificativi presi da `backend/site.php`. Su uPakk non cambia nulla: stesso User-Agent e stessi ID anti-doppione.

## 0.1.0 — 18/12/2026
- Primo rilascio come plugin.
- Il codice arriva da `backend/shipping/` (InPost, 03/12/2026) e da `backend/indabox/` (IndaBox, 17/12/2026), finora moduli del Core.
- Novità rispetto ai moduli del Core:
  - riquadri nella Logistica con `opPanel`;
  - creazione e segnalazione con la riconferma del Core (password + Authenticator);
  - tabelle `twc_p_tps_shipping_*`;
  - impostazioni nella cartella dati del plugin;
  - punti IndaBox tramite il servizio `pickup.points`.
