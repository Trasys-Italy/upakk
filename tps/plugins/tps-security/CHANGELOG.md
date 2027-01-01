# Changelog — TPS Security

## 1.0.2 — 2027-01-01
- Pannello, «1. Chiavi e domini»: link alla pagina Turnstile di Cloudflare, dove si creano le chiavi, e alla guida ufficiale. Nessuna modifica alla verifica.

## 1.0.1 — 2026-12-02
- Manifest: `managed_by_core: true`. Con il TPS Plugin Runtime v1 il plugin resta collegato direttamente al Core (guardie su login, recupero password, attivazione; pannello in Sicurezza) e compare nella pagina Plugin come "Integrato nel Core". Nessuna modifica al codice.

## 1.0.0 — 2026-12-02
Prima versione del plugin comune, sviluppata da uPakk (Developer Master) su richiesta del titolare per Fotovoltaico Pro e uPakk.
- Cloudflare Turnstile in modalità Managed; API interna `TpsSecurity` / `TpsSecurityResult`.
- Servizi attivabili singolarmente: login, recupero password, registrazione/attivazione, form di contatto, invii SMTP da moduli, newsletter.
- Secret Key cifrata con la chiave d'installazione nell'archivio privato; ambienti staging/produzione indipendenti.
- Validazione server obbligatoria (siteverify con IP e idempotency key); controllo hostname su elenco di domini autorizzati (stesse chiavi su più domini); controllo action per servizio.
- Anti-riutilizzo: impronta del token registrata prima della verifica (SQLite, 6 minuti); `timeout-or-duplicate` trattato come riutilizzo.
- Attivazione delle protezioni solo dopo una verifica riuscita nel pannello; chiavi nuove = protezioni spente.
- Cloudflare irraggiungibile: login e recupero password consentiti e registrati, altri servizi bloccati.
- Pannello (Amministratore Tecnico → Sicurezza) con password + TOTP per ogni modifica.
- Sostituisce il modulo provvisorio `backend/security/antispam.php` introdotto in uPakk con la PR #28 (mai configurato: nessuna migrazione dati).
