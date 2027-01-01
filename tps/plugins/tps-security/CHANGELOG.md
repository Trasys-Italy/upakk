# Changelog — TPS Security

## 1.2.0 — 2027-01-01
- `antispam_services` in `backend/site.php` elenca i moduli collegati in quel sito. Nel pannello gli altri servizi non si possono accendere: prima risultavano «protetti» anche senza un modulo che facesse il controllo. Senza elenco non cambia nulla.

## 1.1.0 — 2027-01-01
- Pannello: chiavi, domini e servizi in un solo modulo, con un solo salvataggio e una sola conferma password + Authenticator. Il controllo Turnstile compare appena si scrive la Site Key (`backend/tps-security-v1.js`, nel Core).
- `TpsSecurity::save()`: le protezioni nuove si accendono solo se Cloudflare conferma le chiavi e i domini inviati. Se non conferma, le protezioni già attive restano com'erano; se non ce n'erano, si salvano chiavi e domini a protezioni spente.
- Cambiare i domini con protezioni attive richiede ora la verifica: prima si poteva togliere per errore il dominio del pannello.
- Azione unica `tps_security_save`, al posto di `tps_security_keys`, `tps_security_activate` e `tps_security_disable` (per spegnere tutto si tolgono le spunte). Configurazione già salvata invariata.
- Link alla pagina Turnstile di Cloudflare e alla guida ufficiale.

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
