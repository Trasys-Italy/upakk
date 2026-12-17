# Changelog — TPS CRM

## 0.4.1 — 17/12/2026
- Esempio neutro nel campo dell'indirizzo delle notifiche.

## 0.4.0 — 10/12/2026
- Nuova scheda **Opzioni** → **Notifiche email** (crm.manage; l'indirizzo si cambia con password + Authenticator): un'email per ogni lead acquisito da qualsiasi canale (sito, social, Lead Ads, WhatsApp, cold call, agenti, inserimento a mano, servizio `crm.lead.upsert`), per ogni nuova richiesta su un lead aperto e per ogni cambio di fase (anche automatico), con autore e link alla scheda. Eventi attivabili singolarmente; import CSV = un solo riepilogo.
- Indirizzo unico per ora (scelta del titolare); la coda registra il destinatario di ogni email, pronta per inviare in futuro a chi è di competenza.
- Coda `outbox` (solo riferimenti, testo composto all'invio): invio subito dopo l'operazione, poi cron orario; 5 tentativi, stato ed errori nelle Opzioni, "Ritenta", email di prova. Nelle email non vanno email e telefono del contatto.
- Migrazione 4. Richiede il Runtime 1.6 (capacità `mail`, SMTP del Core).

## 0.3.0 — 10/12/2026
Ispirato alle funzioni di pipeline di Krayin CRM (primo blocco scelto dal titolare; preventivi, moduli web e automazioni rimandati).
- **Lead fermi**: giorni massimi per fase (modificabili in Impostazioni); oltre il limite il lead è in rosso in elenco, scheda e bacheca, con contatore in testa; ogni giorno un compito all'agente (o al responsabile), una volta per fase.
- **Valore, chiusura prevista e probabilità per fase** → **previsione pesata** (valore in trattativa, pesato, vinto) in testa al CRM e per colonna in bacheca; l'agente vede solo i suoi numeri.
- **Bacheca**: una colonna per fase, schede trascinabili (`assets/board.js`, nessuna libreria esterna) e "Sposta" senza JavaScript.
- **Etichette** (al massimo 20 per lead, normalizzate) con filtro.
- **Import CSV** (crm.manage): intestazioni italiane o inglesi, `;` o `,`, BOM, fino a 2000 righe / 2 MB, fonte ed etichette predefinite, agente; unione con aziende e contatti esistenti; nessun consenso presunto; esito con righe scartate; registro.
- **Export CSV** (crm.export): password + Authenticator, motivo obbligatorio, registro delle consultazioni, protezione dalle formule nei fogli di calcolo, file scaricato con il Runtime 1.5.
- Stili del pannello in `assets/crm.css`: la CSP del pannello (`style-src 'self'`) ignorava gli attributi `style` usati fin dalla 0.1 (schede, filtri, evidenziazioni).
- Migrazione 3 (`value_cents`, `expected_close`, `stage_changed_at`, `stale_notified` sui lead; tabella `tags`).

## 0.2.0 — 10/12/2026
- **Aziende e referenti**: ragione sociale, P.IVA, settore, recapiti, indirizzo, note interne cifrate; più referenti per azienda con ruolo e referente principale; deduplica per P.IVA o nome + città, e dei referenti senza recapiti per nome.
- **Fonti** configurabili: web, Facebook, Instagram, Meta Lead Ads, TikTok, Click-to-WhatsApp, messaggi, **cold call**, **agente**, segnalazione, fiera, telefonata, negozio… più fonti proprie; dettaglio della fonte.
- **Fasi** configurabili (Acquisito, Agente assegnato, Contattato, Appuntamento fissato, Qualificato, Offerta inviata, Cliente, Perso) con fasi proprie; avanzamento automatico all'assegnazione dell'agente e all'appuntamento.
- **Agente assegnato** e **responsabile interno** scelti dall'anagrafica unica dello staff del Core (Runtime 1.4, nuovo ruolo **Agente**): gli agenti vedono solo i propri lead e appuntamenti.
- **Appuntamenti** (in sede, presso il cliente, telefono, video) con esito; scheda Appuntamenti.
- **Impostazioni di inserimento** (fasi, fonti, settori) e pagina Operatori e agenti.
- Migrazione 2 (`companies`, `appointments`, colonne nuove su contatti e lead, impostazioni in TEXT su MySQL).

## 0.1.0 — 08/12/2026
- Prima versione (fase C1 di Trasys Radar): contatti cifrati e deduplicati, consensi con storico, lead idempotenti, pipeline, cronologia, compiti, visibilità per ruolo, cancellazione su richiesta, conservazione automatica, registro delle consultazioni.
- Servizi `crm.lead.upsert`, `crm.consent.check`, `crm.stats`. Richiede il Runtime 1.3 (capacità `secrets`, reauth nelle azioni operative, sezione `crm`).
