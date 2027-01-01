# TPS Security — AntiSpam (v1.2.0)

Plugin comune TPS per la protezione anti-robot con **Cloudflare Turnstile in modalità Managed**.
Sorgente master: `edomea/upakk`, cartella `tps/plugins/tps-security/` — proprietà e controllo dello sviluppo: **uPakk (Developer Master)**.
Primo adottante esterno: **Fotovoltaico Pro** (invio SMTP delle proposte commerciali FCC senza login al backend).

## Cosa fa

| Requisito | Come è soddisfatto |
|---|---|
| Turnstile Managed | widget `cf-turnstile` senza `data-appearance=interaction-only`: Cloudflare decide se mostrare un controllo; nel widget Cloudflare va scelta la modalità **Managed** |
| Pannello nel backend TPS | riquadro *TPS Security — AntiSpam* in **Amministratore Tecnico → Sicurezza** (`src/admin-view.php`, azioni in `src/admin.php`); ogni modifica richiede password + codice TOTP |
| Site Key e Secret Key | inserite nel pannello; la Secret Key non viene mai mostrata né rimandata alla pagina |
| Secret cifrata nell'archivio privato | `tps-security.enc` (0600) nella cartella privata dell'installazione, cifrato XSalsa20-Poly1305 con la chiave d'installazione `app.key` (0600) |
| Stesse credenziali su più domini | elenco **domini autorizzati** (max 20): l'hostname restituito da Cloudflare deve essere in elenco; aggiungere gli stessi domini al widget su Cloudflare |
| Staging e produzione indipendenti | ogni ambiente ha cartella privata, `app.key`, configurazione e registro anti-riutilizzo propri; la configurazione di un ambiente è illeggibile dall'altro |
| Validazione server obbligatoria | ogni richiesta a un servizio attivo è verificata con `siteverify` (secret, token, IP, `idempotency_key`); il widget da solo non basta mai |
| Anti-riutilizzo dei token | l'impronta SHA-256 di ogni token viene registrata **prima** di interpellare Cloudflare (SQLite `tps-security-replay.sqlite`, transazione esclusiva, 6 minuti) → un token è accettato una sola volta anche con invii simultanei o processi diversi; `timeout-or-duplicate` di Cloudflare è trattato come riutilizzo |
| Controllo del modulo di provenienza | l'`action` del token deve coincidere con il servizio (un token del login non vale per l'SMTP) |
| API interna comune | classe `TpsSecurity` (sotto) usabile dal Core e da tutti i plugin |
| Servizi | `login`, `password_recovery`, `registration`, `contact`, `smtp`, `newsletter`, attivabili **singolarmente** |
| Nessun blocco per errore di configurazione | le protezioni si accendono solo dopo una verifica Turnstile riuscita con le chiavi e i domini che si stanno salvando; se non riesce, le protezioni già attive restano com'erano |
| Cloudflare irraggiungibile | `login` e `password_recovery`: consentiti e registrati (password + TOTP restano obbligatori); `registration`, `contact`, `smtp`, `newsletter`: bloccati |
| Nessuna credenziale nel repository | chiavi solo nel pannello → archivio privato cifrato; i test usano chiavi finte e le chiavi di prova pubbliche di Cloudflare |
| Nessun costo | Turnstile è gratuito; nessun servizio a pagamento |

## API

```php
require_once '<percorso>/tps-security/src/TpsSecurity.php';

$sec = TpsSecurity::fromCore(WEB_CORE_ENVIRONMENT);              // dentro un TPS Core
// oppure, fuori dal Core: TpsSecurity::forInstall('/home/acct/<progetto>-private/production', ['www.dominio.it']);

$sec->enabled('smtp');                   // bool: protezione attiva per il servizio
echo $sec->widget('smtp');               // HTML del widget (vuoto se il servizio non è protetto)
$sec->publicSiteKey('smtp');             // site key per widget caricati via JavaScript (null se non protetto)
$r = $sec->verify('smtp', $_POST['cf-turnstile-response'] ?? '', $_SERVER['REMOTE_ADDR'] ?? '');
if (!$r->allowed) { http_response_code(422); exit('Controllo anti-spam non superato'); }
// $r->reason: ok | disabled | missing | invalid | replay | hostname | action | unavailable
TpsSecurity::cspSources();               // origini da aggiungere alla CSP dove compare il widget
```

## Installazione (Core TPS)

1. Copiare `tps/plugins/tps-security/` nel backend come `backend/plugins/tps-security/` (in uPakk lo fanno i workflow *Deploy staging* e *Pubblica sito vetrina*; test e documentazione esclusi). Il file `.htaccess` del plugin impedisce l'accesso diretto dal web.
2. Includere il collegamento al Core (in uPakk: `backend/security/tps-security.php`), che:
   - carica la libreria;
   - imposta la CSP del pannello con `challenges.cloudflare.com` se le chiavi sono configurate e sempre nella pagina Sicurezza;
   - verifica i POST delle azioni pubbliche prima di elaborarle (`tpsSecurityGuardPost`): `login` → login; `reset_begin`, `master_begin`, `staff_recovery_verify` → recupero password; `token`, `activation_verify` → registrazione/attivazione;
   - inserisce il widget nei moduli corrispondenti (`tpsSecurityWidgetFor`).
3. Aggiungere l'azione `tps_security_save` all'elenco delle azioni del pannello con permesso `security.manage` e ri-autenticazione (password + TOTP), includere `src/admin-view.php` nella sezione Sicurezza e pubblicare `backend/tps-security-v1.js`.
4. Quando il TPS Plugin Runtime sarà disponibile, `src/plugin.php` registrerà sezione, azioni e servizio in automatico.

## Rimozione d'emergenza
Se il plugin crea problemi: cancellare o rinominare `backend/plugins/tps-security/` via FTP o dal File Manager di cPanel. Il pannello riparte senza protezione anti-spam; ripubblicando il sito il plugin viene ripristinato.

## Configurazione

1. [Cloudflare → **Turnstile**](https://dash.cloudflare.com/?to=/:account/turnstile) (link anche nel pannello) → *Add widget*: nome, **Widget mode: Managed**, hostname: tutti i domini che useranno le stesse chiavi (es. `www.upakk.com`, `staging.upakk.com` e il dominio di Fotovoltaico Pro).
2. Pannello → **Sicurezza → TPS Security — AntiSpam** → incollare Site Key e Secret Key, elencare gli stessi domini e spuntare i servizi da proteggere.
3. Attendere che il controllo Turnstile nel riquadro sia completo e salvare una volta sola (password + TOTP): le protezioni si attivano solo se Cloudflare conferma.
4. In `backend/site.php` elencare in `antispam_services` i servizi che hanno un modulo collegato: gli altri compaiono disattivati nel pannello.
5. Ripetere su ogni ambiente (staging e produzione sono indipendenti).

## Integrazione: Fotovoltaico Pro — invio delle proposte FCC via SMTP senza login

Il modulo pubblico che invia la proposta commerciale non richiede accesso al backend; il controllo anti-robot va fatto lato server prima di qualsiasi invio SMTP.

**Modulo (HTML):**
```php
<?php $sec = TpsSecurity::fromCore(WEB_CORE_ENVIRONMENT); ?>
<form method="post" action="/backend/fcc-proposta.php">
  ... campi della proposta ...
  <?= $sec->widget('smtp') ?>
  <button>Invia la proposta</button>
</form>
```
La pagina deve consentire `https://challenges.cloudflare.com` in `script-src`, `frame-src` e `connect-src`.

**Endpoint di invio (PHP), prima dell'SMTP:**
```php
$sec = TpsSecurity::fromCore(WEB_CORE_ENVIRONMENT);
$r = $sec->verify('smtp', (string)($_POST['cf-turnstile-response'] ?? ''), (string)($_SERVER['REMOTE_ADDR'] ?? ''));
if (!$r->allowed) {
    error_log('FCC: invio bloccato da TPS Security (' . $r->reason . ')');
    http_response_code(422);
    exit('Controllo anti-spam non superato: ricarica la pagina e riprova.');
}
// ... validazione dei campi, limite di invii per IP, invio SMTP della proposta ...
```
Poi: pannello di Fotovoltaico Pro → TPS Security → chiavi (stesso widget Cloudflare con il dominio di FVP aggiunto, oppure un widget proprio) → servizio **Invii email da moduli (SMTP)** → verifica e salva.

## Esempio in uPakk: newsletter del sito statico
`public/api/newsletter.php` usa `TpsSecurity::fromCore($env)` (servizio `newsletter`); il modulo Astro carica il widget solo quando il visitatore inizia a compilare, leggendo la site key da `?action=antispam`.

## File

| File | Ruolo |
|---|---|
| `twc-plugin.json` | manifest `twc-plugin-api-1` |
| `src/TpsSecurity.php` | libreria e API (`TpsSecurity`, `TpsSecurityResult`) |
| `src/admin.php` | azioni del pannello |
| `src/admin-view.php` | riquadro del pannello |
| `src/plugin.php` | ingresso per il futuro TPS Plugin Runtime |
| `tests/TpsSecurityTest.php` | test (Cloudflare simulato) |
| `CHANGELOG.md`, `TESTS.md` | versioni e test eseguiti |

File creati nella cartella privata dell'installazione: `tps-security.enc` (configurazione cifrata), `tps-security-replay.sqlite` (impronte dei token usati, 6 minuti).
