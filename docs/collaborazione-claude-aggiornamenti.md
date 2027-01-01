# Collaborazione Muse — aggiornamenti effettuati

Registro delle modifiche eseguite da Muse sui siti derivati dal core,
da valutare per il recepimento nel master. Le versioni di Core e plugin
si assegnano solo nel master.

## 20/12/2026 — Allineamento tps-seo-manager Trasys/FVP al core 0.6.1

- Trasys (`Trasys-Italy/trasys`, PR #24, merge `9a3446c`): plugin
  0.5.8 → 0.6.1; variante audit locale con toggle/destinatario da pannello
  sostituita dall'audit core (01:00 Europe/Rome, `$tps->mailAdmin()`,
  senza toggle); aggiunto `mailAdmin()` Runtime 1.7; riga cron cPanel
  `--seo-audit` rimappata sul lavoro cron `audit`.
- Fotovoltaico Pro (`Trasys-it/fotovoltaico-pro`, PR #109, merge
  `da51ecc` sul branch operativo): plugin 0.5.3 → 0.6.1, audit email
  applicato ex novo; runtime portato a `mail()` 1.6 + `mailAdmin()` 1.7,
  `smtp-core.php`/`core-crypto.php`/`seo-oauth-return.php` allineati.
- Overlay locali preservati su entrambi (da valutare per il master,
  schede D1–D4 in `docs/divergenze-core-master.md` del repo Trasys):
  API di lettura Analytics/SEO con chiave dal pannello e copia CSP-safe,
  adozione file chiave IndexNow, default lingue salute `it`, nome sito
  in UI, guardia dominio rapporti importati (FVP), lock lettura log
  (Trasys), `ensure3` a ogni avvio (marker schema-3 locale precedente).
- Nessuna email di prova inviata da Muse: prima email delle 01:00 e
  pannello autenticato verificati dal titolare.
