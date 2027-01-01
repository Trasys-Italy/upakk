# AGENTS.md — regole comuni per tutte le chat e tutti i provider AI che lavorano su UPAKK

Riferimento versionato: [`docs/tps/TPS-CORE-SHARED-DEVELOPMENT-RULES.md`](docs/tps/TPS-CORE-SHARED-DEVELOPMENT-RULES.md) — **versione 1.4 del 18/12/2026** (le precedenti sono recuperabili dallo storico Git). Leggere prima di ogni intervento, insieme a [`docs/HANDOVER.md`](docs/HANDOVER.md) e [`docs/DEVELOPMENT-LOG.md`](docs/DEVELOPMENT-LOG.md).

## 0. uPakk è il Developer Master di TPS (decisione del titolare, 02/12/2026)

- `edomea/upakk` ha **priorità** nella roadmap dei componenti comuni e nella risoluzione dei conflitti tecnici. Fotovoltaico Pro, IperNatura e i futuri Template sono **Developer Contributor**.
- **Nessuna modifica condivisa** (TPS Core, plugin della libreria, contratti) proveniente da altri progetti entra nella sorgente comune senza **approvazione tecnica del Developer Master** (gate, regole §14). Esiti possibili: APPROVATO, RESPINTO, BLOCCATO/DA REVISIONARE, sempre legati allo SHA esatto del candidato. Nessuna approvazione presunta; senza evidenze o accessi = non approvato.
- La priorità **non autorizza regressioni** negli altri Template. Anche le modifiche nate in uPakk passano i controlli comuni.
- Il ruolo riguarda la governance dello sviluppo, non i dati né il runtime: **il sito uPakk non ospita servizi di approvazione** e non diventa dipendenza degli altri siti.
- **Sorgente ufficiale nel repository uPakk (decisione del titolare, 02/12/2026, prevale sul testo v1.1 §5 e §14 che la indicava indipendente da uPakk):** il TPS Core originale e i plugin ufficiali sono custoditi in `edomea/upakk`, in cartelle dedicate e separate dal Template (struttura proposta in [`docs/ROADMAP.md`](docs/ROADMAP.md), da approvare). Resta un'unica sorgente: gli altri Template ne ricevono solo release identificabili; dati, segreti e configurazioni del sito uPakk non entrano mai nelle cartelle del Core o dei plugin.
- **Tutti i siti TPS seguono obbligatoriamente il repository master (decisione del titolare, 18/12/2026):** `edomea/upakk` (ramo `main`) è il **repository master**. Ogni sito TPS nuovo o esistente (Trasys, Fotovoltaico Pro, IperNatura, i futuri) prende Core, plugin e tema base **solo** da qui. Le regole sono nel §14.3 di [`docs/tps/TPS-CORE-SHARED-DEVELOPMENT-RULES.md`](docs/tps/TPS-CORE-SHARED-DEVELOPMENT-RULES.md):
  - un sito nuovo parte da un commit di `edomea/upakk` indicato per SHA;
  - una modifica condivisa fatta in un altro sito (anche urgente) va **riportata nel master** con una PR nello stesso ciclo di lavoro, e il sito poi si riallinea al master;
  - i numeri di versione di Core e plugin si assegnano **solo nel master**;
  - una versione diversa da quella del master è una divergenza da chiudere, non un ramo da mantenere.
- Il **TPS Master Validator** (gate automatico) **non è ancora implementato né verificato**: non dichiararlo operativo. Piano in [`docs/ROADMAP.md`](docs/ROADMAP.md). Finché manca, le PR condivise restano bloccate in attesa di revisione esplicita.

## 0-bis. Solo il master editor modifica il repository master (decisione del titolare, 30/12/2026)

- Questo repository è il **master dei siti TPS** e lo modifica **solo il master editor**: Claude, nelle chat e nelle attività programmate del progetto UPAKK.
- **Gli altri provider** (Muse, altre AI, altre chat, collaboratori) **non aprono branch né PR**: lasciano una **segnalazione** (Issues → New issue → Segnalazione) con l'operazione da fare. Il master editor la esegue e chiede l'allineamento dei siti TPS.
- **L'allineamento dei siti TPS** al master lo fa il master editor: prima nel master, poi nel sito.
- Protezioni e limiti: [`docs/tps/MASTER-EDITOR.md`](docs/tps/MASTER-EDITOR.md) (controllo "Master editor" sulle PR, regola di `main`).
- All'inizio di ogni intervento il master editor legge le segnalazioni aperte.

## 0-ter. Ruoli e directory comune degli articoli

- Chi fa cosa (Antonio, Claude, Muse) e le regole comuni a tutti i siti TPS stanno in un solo documento: [`docs/tps/RUOLI-E-REGOLE.md`](docs/tps/RUOLI-E-REGOLE.md).
- Gli articoli di ogni sito stanno in **`/blog/<slug>/`**. Nessun'altra directory per gli articoli; gli indirizzi cambiati hanno un redirect 301 permanente.

## 1. Regole TPS (vincolanti)

- **Un solo TPS Core**: la copia in `backend/` (derivata da Fotovoltaico Pro, "Trasys Web Core") non si sviluppa come variante permanente. Le correzioni comuni risalgono alla sorgente ufficiale e tornano con una release identificabile.
- **Ciò che è riutilizzabile diventa plugin** secondo il contratto del Plugin Manager (`twc-plugin.json`, API `twc-plugin-api-1`); niente loader paralleli.
- Classificare ogni richiesta: Core / plugin esistente / nuovo plugin / personalizzazione locale. Le modifiche puramente locali (contenuti, frontend, configurazione UPAKK) non richiedono il gate Master.
- **Dati, utenti, credenziali, contenuti e backup di UPAKK restano di UPAKK.**
- **Plugin (regola del titolare, 02/12/2026)**: tutti i plugin TPS risiedono nella cartella del sito `backend/plugins/<id>/`. Un plugin che crea problemi o blocca il sito si rimuove cancellando o rinominando la sua cartella via FTP o dal File Manager di cPanel; Core e altri plugin devono continuare a funzionare. Dettagli: `docs/tps/PLUGIN-RUNTIME.md`.
- **Autorizzazione permanente del titolare (02/12/2026, 16:29)**: tutte le operazioni su GitHub sono autorizzate per tutte le chat UPAKK presenti e future (push, PR, merge, workflow, pubblicazione su www.upakk.com e staging). Restano obbligatori: test verdi prima del merge, backup prima degli aggiornamenti del portale, rendicontazione §15, nessuna spesa extra.
- **Nessun merge, rilascio o deploy di codice non autorizzato** (vedi autorizzazione permanente sopra); budget aggiuntivo zero; nessuna modifica a protezioni dei branch o permessi senza autorizzazione.
- **Test non eseguito = non verificato.** Non inventare risultati, commit, approvazioni o deploy.
- **Editor** (regole v1.2, 04/12/2026): l'editor dei contenuti fa parte del **TPS Core** (`backend/content/`, interfaccia Decap CMS in `backend/editor/`); il plugin `tps-content-editor` è ritirato. Astro disegna i modelli, il Core genera le pagine (fase 2). Fotovoltaico Pro adotta lo stesso editor. Non creare editor alternativi. Guida: [docs/tps/EDITOR.md](docs/tps/EDITOR.md).
- **Attivazione del backend e nuovi siti** (decisione del titolare, 17/12/2026): il backend si attiva con `activation-key.txt` (16 caratteri) nella cartella principale del sito e la stessa chiave in `/backend/`. Installando un nuovo sito si tolgono tutti i riferimenti a uPakk; Core e plugin leggono nome, domini e titolare solo da `backend/site.php`. Guida: [docs/tps/ATTIVAZIONE.md](docs/tps/ATTIVAZIONE.md).
- Nomi esistenti (TWC, `twc-*`, percorsi, namespace) **non si rinominano** automaticamente.

## 2. Continuità e rendicontazione (regole §15)

**Prima di ogni intervento**: leggere AGENTS.md, handover, development log, branch ufficiale, **ultimo commit remoto** e PR aperte pertinenti; partire dall'ultimo stato verificato, mai da una copia locale o dalla sola chat. Niente reset distruttivi o force-push. Se lo stato non è verificabile, dichiarare il blocco prima di scrivere.

**Prima di modificare il codice**, comunicare all'operatore: repository, branch, SHA di partenza; cosa e perché; soluzione, file e componenti; impatto su Core, plugin, uPakk e altri Template; rischi e verifiche previste.

**Dopo ogni intervento**: aggiungere una voce in [`docs/DEVELOPMENT-LOG.md`](docs/DEVELOPMENT-LOG.md) (append-only) e aggiornare [`docs/HANDOVER.md`](docs/HANDOVER.md): modifiche, motivazione, file, commit del codice verificato, test realmente eseguiti ed esiti, decisioni non esplicitamente autorizzate, stato di gate/merge/release/deploy, **prossimo punto di ripartenza**.

## 3. Regole di lavoro UPAKK

- Il codice va sempre nel repository `edomea/upakk` (branch + PR), mai consegnato come file in chat.
- Due siti dallo stesso codice: `staging.upakk.com` (tutto, deploy automatico da `main`) e `www.upakk.com` (vetrina di divulgazione, workflow **Pubblica sito vetrina** con conferma `PUBBLICA`). Dettagli: [`docs/divulgazione.md`](docs/divulgazione.md).
- Lingue attive: italiano (sorgente), inglese, polacco. Ogni pagina pubblicata deve avere EN e PL ([`docs/i18n.md`](docs/i18n.md)).
- Titolare del sito: **uPakk – Aloisio sas**, Via Togliatti 19, 88811 Cirò Marina (KR). Trasys S.r.l. solo come sviluppatore.

## 4. Pubblicazione autonoma dei contenuti (autorizzata dal titolare il 02/12/2026)

Claude pubblica **contenuti editoriali** su upakk.com in autonomia (merge della PR di contenuto + workflow Pubblica sito vetrina), fino a nuove istruzioni:

| Giorno | Contenuto | Dove |
|---|---|---|
| Mercoledì | Articolo sulle tradizioni calabresi | `src/content/calabria/`, `sezione: tradizioni` |
| Venerdì | Nuova ricetta secondo i criteri uPakk | `src/content/ricette/` |
| Domenica | Articolo su un luogo da visitare in Calabria | `src/content/calabria/`, `sezione: luoghi` |

**Pubblicazioni via GitHub (articoli, pagine, anagrafica prodotti): regole tassative in [`docs/tps/PUBBLICAZIONI.md`](docs/tps/PUBBLICAZIONI.md)** (decisione del titolare, 07/12/2026). Modalità manuale dagli editor solo in emergenza, da riportare nel repository lo stesso giorno.

Criteri e procedura: [`docs/contenuti-programmati.md`](docs/contenuti-programmati.md). È una **personalizzazione locale** (nessun gate Master): solo Markdown, traduzioni, voci foto. Codice, Core e plugin seguono le sezioni 0–2.
