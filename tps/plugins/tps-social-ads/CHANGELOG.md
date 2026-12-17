# Changelog — TPS Social & Ads

## 0.2.1 — 17/12/2026
- Beneficiario e pagante iniziali degli annunci presi da `backend/site.php` (`owner`, `legal_name`); se mancano, la sponsorizzata non si crea su Meta. Nessun dominio predefinito nel plugin.

## 0.2.0 — 08/12/2026
- **S1 — Post su Facebook e Instagram**: bozza (anche dall'Editor) → approvazione (`social.publish`) → pubblicazione subito o all'ora scelta; un lavoro per canale con chiave idempotente, ritentativi (fino a 5), cron orario; UTM automatici; link solo verso il sito; Instagram solo JPEG; modificare un post approvato lo riporta in bozza.
- **S4 — Sponsorizzate Meta**: da un post pubblicato su Facebook; bozza con budget giornaliero, durata, paesi (solo quelli ammessi: oggi Italia), età; creazione su Meta di campagna, gruppo, creatività e inserzione **in pausa**; budget e pubblico modificabili fino all'avvio (aggiornati anche su Meta); approvazione della spesa con password + Authenticator e tetti per ruolo (il tetto per campagna vale sul totale); stop immediato; spesa, impressioni e click da Meta (cron giornaliero e pulsante).
- **Verifica dei collegamenti** con Meta (Pagina, Instagram, account pubblicitario, WhatsApp); esito nel pannello.
- Regole: paesi ammessi e dati di trasparenza UE (beneficiario e pagante, Digital Services Act) modificabili con Authenticator.
- Capacità nuove: `cron`, `http.outbound`. Graph/Marketing API v26.0.

## 0.1.0 — 08/12/2026
- Prima versione (fase S0 di Trasys Radar): registro dei canali, collegamenti con token cifrati e password + Authenticator, regole di spesa per ruolo, registro, servizi `social.channels` e `social.spend.check`. Richiede il Runtime 1.3.
