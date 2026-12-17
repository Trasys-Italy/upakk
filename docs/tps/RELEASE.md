# TPS Release — pubblicazione in produzione dal pannello

Funzione comune del TPS Core (requisiti: [HANDOVER-TPS-FIRST-DEPLOY-2026-12-04.md](HANDOVER-TPS-FIRST-DEPLOY-2026-12-04.md), da Fotovoltaico Pro). Prima versione del 04/12/2026 nel master uPakk.

## Cosa fa
L'Amministratore Tecnico, dopo aver collaudato una versione sullo **staging**, la pubblica in produzione dal pannello tecnico dello staging, sezione **Staging**, scheda **Operazioni** (riquadro "Pubblicazione in produzione"; le impostazioni dei collegamenti, cioè indirizzo e chiave della produzione e token GitHub, sono nella scheda **Opzioni**, dal 05/12/2026), senza entrare in GitHub o cPanel.

- **Aggiornamento**: backup della produzione (TPS Backup), build, controlli (SEO, nessuna pagina persa, HTML), deploy via API cPanel, migrazioni del database (idempotenti, eseguite dal Core), verifica finale. Contenuti, media, revisioni, SEO, account e impostazioni di produzione restano com'erano: il deploy non tocca database, cartella privata, `/media/` e `.htaccess` della radice.
- **Prima installazione**: dal pannello quando la produzione non risponde con una versione (workflow `tps-install.yml`, vedi sotto). Il collegamento "Pubblica su www" si attiva da solo, senza incollare la chiave.
- **Contenuti**: non fanno parte della pubblicazione del software. Passano da "Pubblica su www" (migrazione Staging → Live, [EDITOR.md](EDITOR.md)).

## Come si usa
1. Una volta: crea su GitHub un token *fine-grained* (Settings → Developer settings → Fine-grained tokens) con **Repository access: Only select repositories** → il repository del sito, permessi **Actions: Read and write** e **Contents: Read-only**, scadenza a scelta. Incollalo nel pannello tecnico dello staging → Staging → **Opzioni** → *Collegamento con GitHub*. Si salva cifrato e non viene più mostrato.
2. Pubblica e collauda lo staging come sempre.
3. Pannello tecnico dello staging → **Staging** → **Operazioni** → *Pubblicazione in produzione*: si vedono versione in produzione, versione collaudata sullo staging e le modifiche fra le due. Spunta "Ho collaudato questa versione", inserisci password e codice Authenticator, premi **Pubblica aggiornamento in produzione**.
4. Lo stato si aggiorna nella pagina: Autorizzato → In compilazione → In pubblicazione → In verifica → **Pubblicato** (oppure Errore, con il passo non riuscito e il link al workflow).

## Regole di sicurezza
- Solo Amministratore Tecnico (permesso `updates.manage`), protezione CSRF, password + Authenticator per l'avvio, registro di sicurezza (`release_start_*`, `release_token_*`).
- Si pubblica solo il commit che è **l'ultimo del branch** e che **gira sullo staging** (`version.txt`): il pannello lo controlla prima, il workflow lo ricontrolla (`Controllo`). Se il branch va avanti fra il controllo e l'avvio, il workflow si ferma.
- Una pubblicazione alla volta (pannello e `concurrency` del workflow).
- Token GitHub con privilegi minimi, cifrato con la chiave d'istanza dello staging; il Core non conosce credenziali cPanel: stanno nei GitHub Secrets dell'ambiente protetto del progetto.
- Il Core dello staging non scrive mai sulla produzione: avvia il workflow e ne legge lo stato.

## Configurazione per progetto (`backend/site.php`)
```php
'release' => ['repository' => 'owner/repo', 'branch' => 'main', 'workflow' => 'tps-release.yml'],
'environments' => [
  'staging' => ['host' => 'staging.esempio.it', ...],
  'production' => ['host' => 'www.esempio.it', ...],
],
```
Il workflow comune `.github/workflows/tps-release.yml` legge da qui branch e domini; il job **Pubblicazione** chiama il workflow di deploy del progetto (`workflow_call`, input `conferma: PUBBLICA`). Per uPakk è `deploy-vetrina.yml`.

### Adozione in un progetto derivato (es. Fotovoltaico Pro)
1. Aggiornare il Core dal master (`backend/release/`, riquadro "Pubblicazione in produzione" in Staging > Operazioni, permesso `updates.manage`).
2. Aggiungere `release` in `backend/site.php`.
3. Copiare `.github/workflows/tps-release.yml` e far puntare il job `pubblicazione` al workflow di deploy del progetto; a quel workflow aggiungere il trigger `workflow_call` con l'input `conferma` e usare `inputs.conferma` nelle condizioni.
4. Il deploy deve scrivere `version.txt` con il commit, in staging e in produzione.
5. Creare il token e incollarlo nel pannello dello staging.

## File
| Parte | File |
|---|---|
| Logica (token, GitHub, controllo, avvio, stato, storico) | `backend/release/release-core.php` (`TpsRelease`) |
| Pannello (sezione `updates`) | `backend/release/release-http.php`, `backend/index.php`, `backend/dashboard-view.php`, `backend/rbac-core.php` |
| Workflow comune | `.github/workflows/tps-release.yml` |
| Dati (staging) | `<privato>/release/github-token.enc`, `state.json`, `history.json` |
| Prove | `tests/release.php` |

## Prima installazione (workflow `tps-install.yml`)
Installa il sito su un dominio **vuoto** del proprio account cPanel. Passi: build di produzione con l'indirizzo del dominio, pacchetto comune (`scripts/release-package.sh`, lo stesso di "Pubblica sito vetrina"), branch `deploy-install-<dominio>`; sul server cartella privata `~/<private_dir>/production` (0700), database e utente `<prefisso>_<suffisso>` con privilegi minimi, `config.php` 0600 (PayPal con segnaposto), `.htaccess` del sito con **noindex**, Git Version Control + deploy, certificato AutoSSL; verifica di versione, pagine, pannello e cartelle protette. `app.key` la crea il Core all'attivazione.

- **Attivazione**: sul server c'è solo l'**impronta** SHA-256 del token (`activation.token` = `sha256:<hex>`, 24 ore): il token in chiaro non passa da GitHub. Il Core accetta sia il formato vecchio (token in chiaro) sia l'impronta (`tokenValid`, `activationDigest` in `backend/index.php`). Nessun account dello staging viene copiato.
- **Attivazione con file** (17/12/2026): in alternativa al token, `activation-key.txt` nella cartella principale del sito ([ATTIVAZIONE.md](ATTIVAZIONE.md)).
- **Sito diverso da uPakk**: il pacchetto con riferimenti residui a uPakk viene fermato (`scripts/check-site-identity.php`).
- **Rifiuti**: dominio che non è di questo account, cartella del dominio diversa da `~/<dominio>` o non vuota, database già esistente senza `config.php`, commit diverso dall'ultimo del branch.
- **Indicizzazione**: il noindex si toglie solo a verifica riuscita (installazione vera).
- **Prova** (`prova: true`, dominio `prova….<dominio del progetto>`): il sottodominio lo crea il workflow; `site.php` del pacchetto punta a dominio, cartella privata (`<private_dir>-prova`) e database (`…_prova`) propri, mai a quelli veri; `robots.txt` Disallow, niente sitemap, noindex sempre; la verifica attiva un Amministratore Tecnico di prova (token → Authenticator calcolato → Recovery) e controlla che il token non valga più.
- **Pulizia della prova** (`tps-install-pulizia.yml`, solo domini `prova…`): cancella repository Git di cPanel e la sua cartella, sottodominio, cartella del sito, database, utente MySQL, cartella privata, residui nel cestino e il branch di installazione, poi verifica che non resti nulla.

### Dal pannello (05/12/2026)
1. Pannello tecnico dello staging → Staging → Operazioni: se la produzione (`site.php` → `environments.production.host`) non è installata, il pulsante è **Installa sito in produzione** (conferma, password, Authenticator).
2. Lo staging genera il **token di attivazione** (cifrato in `<privato>/release/activation.enc`, mostrato per 24 ore) e una **nuova chiave** del collegamento Staging → Live, salvata con `pairing: pending`. A `tps-release.yml` (input `attivazione`, `collegamento`) e quindi a `tps-install.yml` vanno solo le impronte: SHA-256 del token, `TpsPromoteLink::pairingDigest(chiave)`.
3. L'installazione scrive `activation.token` (`sha256:…`, 24 ore) e `promote-pairing.token` (`sha256:…`, 0600, 7 giorni) nella cartella privata di produzione, più `app.key` propria.
4. A installazione riuscita il pannello dello staging presenta la chiave a www (`promote-api.php`, op `pair`, richiesta firmata con la stessa chiave): www la accetta solo se l'impronta coincide, la salva cifrata e cancella il file. Se www non risponde: pulsante **Attiva il collegamento con www**; resta sempre possibile incollare la chiave a mano.
5. L'Amministratore Tecnico apre `https://<produzione>/backend/`, incolla il token e crea il proprio accesso con un nuovo Authenticator.

## Prossimi passi
1. **Ripristino automatico dei file** se la verifica fallisce: copia della radice prima del deploy e ritorno alla copia (job `Ripristino`, stato "Ripristinato" già previsto dal pannello). Oggi c'è il backup completo prima di ogni aggiornamento (TPS Backup), da ripristinare a mano.
2. Adozione in Fotovoltaico Pro con il suo workflow di deploy.
