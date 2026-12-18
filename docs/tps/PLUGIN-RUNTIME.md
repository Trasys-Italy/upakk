# TPS Plugin Runtime — progetto (twc-plugin-api-1)

Stato: **v1 implementata** il 02/12/2026 (`backend/plugin-runtime.php`, PR "TPS Plugin Runtime v1"). Differenze rispetto al progetto e limiti in fondo, sezione *Implementazione v1*.
Oggi il Plugin Manager (`backend/plugin-manager.php`) verifica la firma, installa i pacchetti in stato inattivo e li rimuove, ma **non esegue mai codice dei plugin**. Questo documento definisce come eseguirli.

## Decisioni

- **Backup resta nel Core** (decisione del titolare 02/12/2026, 17:12). È infrastruttura: deve proteggere anche gli aggiornamenti dei plugin e del Core stesso, quindi non può dipendere da un plugin. La chiave di ripristino, le impostazioni (`backup.enc`) e il formato degli archivi non cambiano.
- Primo plugin eseguito: **TPS Content Editor**. Poi SEO Manager.
- Onestà sul modello di sicurezza: i plugin PHP girano con gli stessi privilegi del Core (PHP non offre una sandbox affidabile). La sicurezza viene da: **firma** del pacchetto, **gate del Developer Master** prima della firma, **capacità dichiarate** approvate dall'amministratore, **isolamento degli errori**, **quarantena automatica**. Nessun plugin di terzi non firmato.

## Ciclo di vita

```
pacchetto firmato ─► installato (disabled/) ─► attivato (packages/) ─► caricato a ogni richiesta del pannello
                                          ▲                │
                                          └── disattivato ◄┘  (o quarantena automatica dopo un crash)
```

- **Attivazione / disattivazione**: azioni del pannello con password + TOTP; la schermata mostra le capacità richieste dal manifest e l'amministratore le approva. Audit in `twc_security_audit`.
- **Integrità**: all'installazione si registra lo SHA-256 di ogni file in `.twc-state.json`; prima del caricamento il runtime ricontrolla i file (con cache per mtime/dimensione). File alterati → plugin non caricato, avviso nel pannello.
- **Quarantena automatica**: prima di includere l'entrypoint il runtime scrive un marcatore `loading-<id>`; se la richiesta muore (errore fatale), alla richiesta successiva trova il marcatore e disattiva il plugin (`quarantined`), mostrando l'avviso. Eccezioni ed errori catturabili (`Throwable`, `ParseError`) vengono isolati per plugin senza fermare il pannello.
- **Compatibilità**: manifest con `api: twc-plugin-api-1` e `requires_core: ">=0.2.0"`; versione non compatibile → non attivabile.

## Contratto (manifest `twc-plugin.json`)

```json
{
  "id": "tps-esempio",
  "name": "TPS Content Editor",
  "version": "0.1.0",
  "api": "twc-plugin-api-1",
  "requires_core": ">=0.2.0",
  "entrypoint": "src/plugin.php",
  "capabilities": ["db.own-tables", "panel.section", "panel.action", "cron", "http.outbound", "export.public"],
  "permissions": {"content.edit": "Modificare contenuti", "content.publish": "Pubblicare"}
}
```

L'entrypoint restituisce una funzione che riceve l'API del Core:

```php
<?php
return static function (TwcPluginApi $tps): void {
    $tps->section('content', 'Contenuti', 'content.edit', fn(TwcPluginView $v) => /* render */);
    $tps->action('content_save', 'content.edit', fn(TwcPluginRequest $r) => /* ... */, reauth: false);
    $tps->action('content_publish', 'content.publish', fn(TwcPluginRequest $r) => /* ... */, reauth: true);
    $tps->cron('daily', fn() => /* ... */);
    $tps->migrate(1, fn(PDO $db) => $db->exec('CREATE TABLE IF NOT EXISTS ' . $tps->table('content') . ' (...)'));
};
```

## API del Core verso i plugin (`TwcPluginApi`)

| Metodo | Capacità | Note |
|---|---|---|
| `section(id, label, permission, render)` | `panel.section` | voce di menu nel pannello; il Core applica RBAC, CSRF, layout e CSP |
| `action(name, permission, handler, reauth)` | `panel.action` | POST gestito dal Core: CSRF sempre, password + TOTP se `reauth` |
| `table(name)` | `db.own-tables` | restituisce `twc_p_<id>_<name>`; i plugin usano solo tabelle col proprio prefisso (controllato dal gate, incluso nei backup del Core perché inizia con `twc_`) |
| `migrate(version, fn)` | `db.own-tables` | migrazioni numerate, eseguite una volta, prima di un backup automatico |
| `db()` | `db.own-tables` | PDO del Core |
| `settings()` | — | impostazioni cifrate con la chiave d'istanza (`plugins/data/<id>.enc`) |
| `cron(name, fn)` | `cron` | eseguito dal dispatcher unico `tools/cron.php` (una sola riga di cron per tutti i plugin) |
| `http()` | `http.outbound` | client HTTPS del Core (solo https, timeout, niente redirect) |
| `mail(to, subject, text)` | `mail` | SMTP del Core |
| `audit(event, outcome)` | — | registro di sicurezza del Core |
| `asset(path)` | — | URL di un file in `assets/` servito da `backend/plugin-asset.php` (estensioni ammesse, `nosniff`, cache con hash) |
| `export(name, fn)` | `export.public` | dati letti dalla build Astro tramite endpoint con token (es. contenuti pubblicati) |
| `hook(event, fn)` | — | eventi del Core: `before_update`, `after_publish`, `user_disabled` |

Permessi nuovi dichiarati dal plugin entrano nel catalogo RBAC del Core; il Core decide quali ruoli li ricevono (editor, autore, revisore…).

## Distribuzione dei plugin ufficiali

- Sorgente: `tps/plugins/<id>/` nel repository (decisione del titolare: Core e plugin custoditi in edomea/upakk).
- Workflow **"TPS - rilascio plugin"**: test del plugin, test di compatibilità col Core, pacchetto zip, firma Ed25519 con chiave privata conservata come segreto GitHub (mai nel repository), pubblicazione come artefatto/release.
- Installazione sul portale: dal pannello (caricamento zip + firma) oppure dal workflow di pubblicazione, che copia i pacchetti firmati nella cartella privata e li fa verificare al Plugin Manager. In entrambi i casi la firma è verificata con `plugins-signing-public.key`.
- Prima di ogni attivazione, aggiornamento o migrazione di un plugin: **backup automatico del Core** (se configurato e fallisce, l'operazione si ferma).

## Piano di implementazione

1. `backend/plugin-runtime.php`: caricamento dei plugin attivi, integrità, marcatori di crash, isolamento errori, registro di sezioni/azioni/cron/hook.
2. Plugin Manager: hash per file all'installazione, attivazione/disattivazione/quarantena, migrazioni.
3. Pannello: elenco con stato, capacità, attiva/disattiva (password + TOTP), avvisi di quarantena; voci di menu dei plugin.
4. `tools/cron.php` dispatcher + riga cron unica (workflow del portale).
5. `plugin-asset.php`.
6. Workflow di rilascio firmato + chiave di firma (segreto GitHub da creare; chiave pubblica nella cartella privata).
7. Plugin di prova `tps-hello` (sezione, azione, tabella, cron) per i test di integrazione; poi TPS Content Editor.
8. Test: caricamento, firma alterata, file alterato dopo l'installazione, crash → quarantena, eccezione isolata, permessi RBAC, CSRF/reauth, migrazioni idempotenti, cron.


## Implementazione v1 (02/12/2026)

**File**: `backend/plugin-runtime.php` (classi `TwcRuntime`, `TwcPluginApi`), `backend/tools/cron.php` (cron unico), `scripts/plugin-files-manifest.py` (impronte), integrazione in `backend/index.php` e `backend/dashboard-view.php`, test `tests/plugin-runtime.php`, plugin di prova in `tests/fixtures/plugins/` (mai pubblicati).

**Cartella dei plugin e rimozione d'emergenza** (regola del titolare, 02/12/2026)
- **Tutti i plugin risiedono nella cartella del sito `backend/plugins/<id>/`**: sia quelli del repository master sia i pacchetti firmati caricati dal pannello (verificati nella cartella privata e poi spostati lì). La cartella è protetta da `.htaccess` (nessun accesso dal web).
- **Se un plugin all'installazione o in seguito crea problemi e blocca il pannello, si rimuove via FTP o dal File Manager di cPanel**: cancellare la cartella `backend/plugins/<id>/` (oppure rinominarla, es. `<id>.off`). Alla richiesta successiva il runtime non lo trova o lo considera non valido e non lo carica; gli altri plugin e il Core continuano a funzionare. Il sito pubblico (pagine statiche) non dipende dai plugin.
- TPS Security, collegato direttamente al Core: se la sua cartella viene rimossa il pannello funziona senza protezione anti-spam.
- Le pubblicazioni aggiornano solo i plugin del repository (una riga di copia per plugin) e non toccano i plugin installati dal pannello; un plugin del repository cancellato a mano viene ripristinato alla pubblicazione successiva.

**Provenienze**
- *Repository master*: `tps/plugins/<id>/` → pubblicati dai workflow in `backend/plugins/<id>/` (senza test e documentazione) con `.twc-files.json`. Il runtime confronta i file con l'elenco a ogni caricamento: qualsiasi modifica sul server → stato "File alterati", plugin non caricato.
- *Pacchetto firmato*: caricato dal pannello (Plugin Manager, firma verificata nella cartella privata) → spostato in `backend/plugins/<id>/` → impronte registrate all'attivazione.

**Ciclo di vita**: disattivo → *Attiva* (approvazione delle capacità, password + TOTP, backup del Core se configurato, migrazioni) → attivo. *Disattiva*, *Aggiorna database* (nuove migrazioni dopo un aggiornamento: finché non si esegue il plugin non viene caricato), *Togli dalla quarantena* (torna disattivo). Stato in `<privato>/plugin-runtime.json` (0600).

**Sessione di gestione plugin** — decisione del titolare, 03/12/2026 (`backend/plugin-session.php`): aprendo la sezione Plugin si chiedono password + TOTP **una volta** (`plugin_unlock`, con limite dei tentativi e codice non riutilizzabile). Dentro, attivazione, interruttori, aggiornamento del database, quarantena e pacchetti funzionano senza ripetere le credenziali. La sessione si chiude dopo **15 minuti senza attività** nella sezione, oltre che con logout o scadenza del pannello. Restano: backup prima di attivare/aggiornare, approvazione delle capacità alla prima attivazione, CSRF. Le azioni dei plugin con `reauth` (es. cancellare un iscritto) chiedono ancora le credenziali.

**Interruttore (debug)** — richiesta del titolare, 02/12/2026: nella pagina Plugin ogni plugin ha un interruttore Acceso/Spento. Ogni clic accende o spegne (CSRF sempre) dentro la **sessione di gestione plugin**. Riaccendere non richiede una nuova approvazione ma ricontrolla i file e le migrazioni; la **prima** attivazione resta con approvazione delle capacità e backup. Per i plugin gestiti dal Core (TPS Security) l'interruttore **sospende/riprende** il loro effetto.

**Isolamento**: eccezioni durante caricamento, sezioni e azioni isolate per plugin; errore all'avvio → quarantena; errore fatale non intercettabile (memoria, ecc.) → quarantena a fine richiesta (`register_shutdown_function`). Un plugin non può ridefinire le azioni del Core (`TWC_CORE_ACTIONS`): rifiutato all'attivazione, in quarantena se succede al caricamento.

**API v1** (`TwcPluginApi`): `section`, `action` (con `reauth`), `cron` (`hourly`/`daily`), `service`, `migrate`, `hook` (registrazione), `table`, `db`, `dataDir`. Ogni metodo richiede la capacità dichiarata nel manifest. Capacità riconosciute: `panel.section`, `panel.action`, `cron`, `db.own-tables`, `http.outbound`, `mail`, `service`, `export.public`, `security.antispam`, `images.variants` (il Core usa le varianti responsive delle foto create dal plugin: [IMMAGINI.md](IMMAGINI.md)).

**Permessi**: un plugin usa i permessi del catalogo RBAC del Core (es. `plugins.manage`); un permesso sconosciuto al catalogo vale solo per l'Amministratore Tecnico.

**Pannello**: pagina *Plugin* → tabella "Plugin eseguiti dal Core" con stato e azioni; le sezioni dei plugin attivi compaiono nel menu sotto *Plugin attivi*.

**Cron**: una riga di cron di cPanel ogni ora (`tools/cron.php`), installata dal workflow *cPanel - portale* → `setup`.

**Plugin gestiti dal Core**: manifest con `managed_by_core: true` (es. TPS Security 1.0.1): mostrati come "Integrato nel Core", non attivabili dal runtime.

### Runtime 1.1 (03/12/2026)
- Capacità `panel.operational`: `opSection($sezione, $etichetta, render)` per la sezione del pannello **operativo** `seo` (al posto del segnaposto del Core). Dalla v1.2 delle regole TPS (04/12/2026) `posts`, `pages` e `media` sono dell'editor del Core ([EDITOR.md](EDITOR.md)) e un plugin non può fornirle; `opAction('p_<nome>', [permessi], handler)` con CSRF del Core e almeno uno dei permessi del ruolo. `render(array $query, array $utente)`, `handler(array $post, array $files, array $utente)` → `['notice' => ..., 'query' => ...]`. `$utente` = id, username, role, csrf, `can(permesso)`.
- Il Core apre **Post** con qualsiasi permesso editoriale (`posts.manage|publish|review|draft|own.draft`) e **Media** con `media.manage|media.upload` (`operationalSectionAllowed()` in `rbac-core.php`).
- File statici: `backend/?plugin_asset=<id>/<file>.js|css` da `backend/plugins/<id>/assets/`, solo plugin acceso e, per i plugin del repository, file identico all'impronta pubblicata. Rispetta la CSP del pannello (`script-src 'self'`).
- Il runtime del pannello operativo applica gli stessi controlli del pannello tecnico (integrità, quarantena, migrazioni).

### Runtime 1.2 (05/12/2026)
- `opSection('analytics', …)`: anche la sezione operativa **Analytics** (permesso `analytics.view`) può essere fornita da un plugin. Primo uso: `tps-seo-manager`.

### Runtime 1.3 (08/12/2026, Trasys Radar)
- `opSection('social' | 'crm', …)`: sezioni operative **Social e Ads** (permessi `social.compose|publish`, `ads.draft|spend.approve`, `social.connect`, `inbox.reply`) e **CRM** (`crm.view|manage|leads`). Primi usi: `tps-social-ads`, `tps-crm`.
- `opAction($nome, $permessi, $handler, reauth: true)`: il Core chiede **password + codice Authenticator** dell'utente collegato (campi `current_password` e `otp` del modulo) prima di eseguire l'azione; codice non riutilizzabile (`last_step`), tentativi limitati. In caso di errore: nessuna esecuzione, avviso "Autenticazione errata", evento di audit.
- Capacità **`secrets`**: `$tps->secretKey('scopo')` restituisce una chiave di 32 byte derivata con HKDF-SHA256 dalla chiave d'istanza (`app.key` della cartella privata), diversa per plugin e scopo. Niente file di chiavi in più; stessa chiave dopo un ripristino del Core. Usata per i dati personali del CRM e per i token dei social.
- `$tps->lookup('servizio')`: il servizio di un altro plugin attivo (la factory viene chiamata una volta per richiesta) o `null`. Ogni plugin deve funzionare anche se l'altro è spento.

### Runtime 1.4 (10/12/2026)
- Capacità **`staff.read`**: `$tps->staff(['permesso', …])` restituisce gli utenti **attivi** dello staff del Core (id, username, ruolo, etichetta del ruolo), filtrati per permesso; niente email né dati di accesso. Anagrafica unica: operatori e agenti si censiscono solo in Utenti del Core. Primo uso: `tps-crm` 0.2.
- Nuovo ruolo del Core **Agente** (`sales_agent`): solo `crm.leads` (lavora i lead e gli appuntamenti assegnati).

### Runtime 1.5 (10/12/2026)
- Un'azione operativa può restituire `['download' => ['name' => 'file.csv', 'type' => 'text/csv; charset=utf-8', 'body' => …]]` (anche `application/pdf`): il Core invia il file come allegato (`no-store`, `nosniff`, massimo 20 MB, nome controllato). Primo uso: export del CRM (con password + Authenticator).

**Non ancora** (prossimi passi): `settings()` cifrate, `http()`/`mail()`/`audit()`/`asset()`/`export()`, esecuzione degli `hook`, workflow di rilascio firmato dei pacchetti (richiede una chiave di firma come segreto GitHub).

### Scrivere un plugin (sintesi)
```
tps/plugins/<id>/twc-plugin.json   {"id","name","version","api":"twc-plugin-api-1","requires_core":">=0.1.0","entrypoint":"src/plugin.php","capabilities":[...]}
tps/plugins/<id>/src/plugin.php    return static function (TwcPluginApi $tps): void { ... };
tps/plugins/<id>/.htaccess         Require all denied
tps/plugins/<id>/tests/*.php       eseguiti dalla CI (scripts/test-php.sh)
```
Esempio completo: `tests/fixtures/plugins/tps-hello`.

## Runtime 1.6 (10/12/2026) — email dai plugin

- Capacità **`mail`**: `$tps->mail(string $to, string $subject, string $text)` invia un'email di solo testo con l'**SMTP del Core** (pannello tecnico → SMTP). Oggetto ridotto ad ASCII (max 160), testo max 8000 caratteri, al massimo 50 email per richiesta e per plugin. Eccezione se l'SMTP non è configurato o l'invio non riesce: il plugin decide se ritentare (esempio: coda `outbox` di `tps-crm` 0.4).
- Le funzioni crittografiche di base (`validPrivate`, `keyRead`, `seal`, `unseal`) sono passate da `backend/index.php` a `backend/core-crypto.php`, caricato anche da `backend/tools/cron.php`: l'SMTP cifrato funziona anche nei lavori programmati.
- Nei test: `$runtime->mailer = fn($to, $subject, $text) => …` sostituisce l'invio.

## Runtime 1.7 (17/12/2026) — email all'Amministratore tecnico

- Capacità **`mail`**: `$tps->mailAdmin(string $subject, string $text)` invia un'email di solo testo all'**Amministratore tecnico**. Il Core legge l'indirizzo da `twc_admin` e il plugin non lo vede mai. Limiti ed eccezioni sono quelli di `mail()`; se l'indirizzo manca si ha un'eccezione.
- Primo uso: audit giornaliero di `tps-seo-manager` 0.6.0.
- Nei test: `$runtime->adminEmailFor = fn() => 'tecnico@example.test'`.

## Runtime 1.8 (18/12/2026) — riquadri nella Logistica, ordini, credenziali, punti di ritiro

- **`opPanel($sezione, $etichetta, render)`** (capacità `panel.operational`): riquadri di un plugin **sotto** quelli del Core in una sezione operativa del Core. Oggi è ammessa solo `logistics` (`TWC_RUNTIME_OP_PANEL_SECTIONS`).
  - La visibilità della sezione resta del Core.
  - Le azioni dei riquadri sono `opAction()`, con `section=logistics` nel modulo per tornare alla Logistica.
  - Gli errori sono isolati per riquadro.
  - Primo uso: `tps-shipping`.
- Capacità **`commerce.read`**: `$tps->commerceOrders(int $limit = 200)` restituisce gli ordini dello shop letti dal Core, già decifrati, in sola lettura, con `pack_size` dal catalogo. Il plugin non scrive mai nelle tabelle dello shop.
- Capacità **`credentials.read`**: `$tps->credentials('inpost-global' | 'indabox')` legge i file di credenziali che il deploy scrive nella cartella privata (`TWC_RUNTIME_CREDENTIALS`). Gli altri nomi sono rifiutati.
- **Runtime pubblico** (`backend/plugin-public.php`): plugin attivi senza database per le API pubbliche. Il servizio **`pickup.points`** restituisce `active`, `near`, `owns` e `check`:
  - `backend/pudo/api.php` aggiunge i punti con tipo `I` e il flag `partner`;
  - `backend/shop/api.php` fa verificare al plugin il punto scelto.

  Senza plugin, o con un errore del plugin, mappa e checkout funzionano con i soli punti InPost del Core.
- Test: `tests/shipping-plugin-mysql.php`.

