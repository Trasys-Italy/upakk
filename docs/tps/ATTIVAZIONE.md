# Attivazione del backend e nuovi siti TPS

Procedura decisa dal titolare il 17/12/2026. Vale per tutti i siti TPS.

## 1. Attivare il backend con `activation-key.txt`
Prima servono i file del sito, il database e la cartella privata con `config.php` ([configurazione.md](../configurazione.md)); con la prima installazione dal pannello ([RELEASE.md](RELEASE.md)) li prepara il workflow.

1. Scegli una chiave di **16 caratteri**, lettere e numeri, con almeno 8 caratteri diversi. Maiuscole e minuscole contano. Meglio casuale e mai usata altrove.
2. Crea un file di testo `activation-key.txt` che contiene **solo** la chiave.
3. Quando i file del sito sono già online, caricalo via FTP o dal File Manager di cPanel nella **cartella principale del sito** (quella che contiene `backend/`).
4. Apri `https://<sito>/backend/` e inserisci la stessa chiave.
5. Crea l'Amministratore Tecnico: nome utente, email, password, Authenticator. Scarica le chiavi di recupero.

Da sapere:
- Alla prima apertura di `/backend/` il Core **cancella il file** e ne tiene solo l'impronta nella cartella privata. È normale non trovarlo più.
- Il file va aperto entro **24 ore** dal caricamento; da quel momento la chiave vale altre 24 ore e una sola volta. Un file scaduto o con una chiave sbagliata viene cancellato: caricane uno nuovo.
- La cartella principale è pubblica: il `.htaccess` del sito impedisce di leggere il file dal web. Per questo va caricato **dopo** i file del sito.
- Se l'Amministratore Tecnico esiste già, il file viene cancellato e non ha effetto: per un accesso perso si usano le chiavi di recupero.
- Il file non va mai nel repository (`.gitignore`). I deploy non lo cancellano.
- Il token mostrato dal pannello dello staging dopo "Installa sito in produzione" resta valido in alternativa; un `activation-key.txt` caricato dopo lo sostituisce.

Codice: `backend/activation-key.php`, `backend/index.php`. Prove: `tests/activation-key.php`, `tests/activation-mysql.php`.

## 2. Nuovo sito: togliere i riferimenti a uPakk
Core e plugin comuni non contengono più nome, domini o titolare di uPakk nei testi: li leggono da `backend/site.php`. Restano da sostituire le parti proprie del sito:

| Cosa | Dove |
|---|---|
| Identità: `project`, `brand`, `legal_name`, `slug`, `owner`, `domain`, `session_prefix`, `private_dir`, `release.repository`, host e `db_name_pattern` | `backend/site.php` |
| Nome, titolare, email, indirizzo | `src/site.ts`, `astro.config.mjs`, `package.json` |
| Newsletter: mittente, testi, logo, cartella dei dati | `public/api/newsletter.php` |
| Logo, icone, immagine social, manifest | `brand/`, `public/brand/`, `public/og-*.png`, `public/favicon*`, `public/site.webmanifest` |
| File di verifica di servizi esterni | `public/*.txt` |
| Contenuti, foto, traduzioni, autore predefinito | `src/content/`, `src/i18n/`, `src/content.config.ts`, `content-requests/`, `catalog/` |
| Domini, cartelle private e ambiente dei secret | `.github/workflows/`, `scripts/` |

Per partire puliti usa il tema `tps/themes/tps-starter`, non le pagine di uPakk.

Elenco dei file da rivedere: `git grep -il upakk`.

**Controllo automatico**: `scripts/release-package.sh` esegue `scripts/check-site-identity.php --pacchetto`. Se il sito non è uPakk e nel pacchetto resta un riferimento (testi, nomi dei file, prefisso di sessione, database), **l'installazione si ferma** ed elenca i punti. La CI controlla anche che Core e plugin comuni restino puliti. Eccezioni: i commenti PHP e due identificativi tecnici mai mostrati del plugin newsletter.

**Limite**: i moduli e-commerce (`backend/commerce`, `shop`, `pudo`, `catalog`) contengono ancora testi di uPakk. Non entrano nel pacchetto di produzione; vanno ripuliti prima di usarli su un altro sito.
