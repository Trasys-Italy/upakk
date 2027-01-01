# Bozze da approvare — area protetta /preview

Decisione del titolare (26/12/2026): le bozze preparate da Muse (guide, pagine) si
approvano in un'area protetta del sito, senza allegati email e senza comandi in email.
Aggiornamento del titolare (30/12/2026): le bozze stanno nella sezione Post
dell'editor, visibili all'utente editor; per le guide giornaliere vale
l'**auto-approvazione** (pubblicazione senza approvazione di nessuno, vedi sotto) e
la newsletter automatica a ogni guida pubblicata (plugin `tps-newsletter-social`,
campagne automatiche da sitemap: attivazione/configurazione per sito in propagazione,
es. Trasys prefisso `/blog/`). /preview resta per lettura/controllo editor e
Richiedi modifiche sulle bozze non auto-approvate.

## Interruttori del pannello (decisione del titolare, 30/12/2026)

Sezione **Bozze da approvare → Impostazioni** (amministratori ed editor con permesso di pubblicazione; ogni salvataggio va nell'audit):

| Interruttore | Default | Effetto |
|---|---|---|
| **Auto-approvazione** | attiva | Ogni bozza depositata da Muse si pubblica subito e compare nella sezione Post; il titolare riceve un avviso con l'indirizzo. Spenta, ogni bozza attende **Approva** in /preview, anche se il deposito contiene `auto_approve: true`: comanda sempre l'interruttore. |
| **Avviso diretto a Muse per i social** | spento | I social (Facebook, Instagram) li fa **Muse tramite l'iscrizione alla newsletter**: riceve la newsletter automatica di ogni nuovo post e lo distribuisce. Acceso, a ogni approvazione parte anche l'email diretta di distribuzione (rischio di doppioni). |

Valgono solo per le bozze depositate via API (Muse). I contenuti pubblicati dal master editor con le richieste all'editor (ricette, articoli, percorsi di uPakk) non passano da qui e non sono toccati.

## Flusso

1. **Muse deposita la bozza** via API (`POST /backend/review-api.php?route=draft`):
   contenuto `draft` autore `claude` nell'editor del Core, decisione `pending` registrata.
2. **Avviso email al titolare** (default `antonio.aloisio@trasys.it`, configurabile):
   solo avviso di deposito con **link diretto alla bozza in /preview**. Niente comandi
   di approvazione in email, niente allegati.
3. **Antonio apre /preview** (es. `https://www.trasys.it/preview`): senza sessione valida
   viene rimandato al login `/backend/` (stesse credenziali operative, password + TOTP;
   l'utente si gestisce nel backend operativo utenti). Entrano solo i ruoli **editor,
   editorial_manager, operational_admin, technical_admin**.
4. Legge la bozza (anteprima vera se disponibile + testo completo) e **in fondo alla
   pagina** trova i comandi:
   - **Approva** (con conferma): pubblicazione immediata sul web
     (`status=published` + ripubblicazione live) e notifica email a Muse
     (`trasys@muse.ai`, configurabile) con titolo, tipo, slug, URL pubblico,
     copertina, testo social, utente e timestamp: Muse distribuisce subito su
     Facebook, Instagram e newsletter, senza altri passaggi manuali.
   - **Richiedi modifiche**: nota obbligatoria salvata sulla bozza + email a Muse
     con la nota. La bozza resta non pubblicata.
5. **Distribuzione senza duplicati**: Muse rileva le approvazioni da distribuire con
   l'email immediata e, come rete di sicurezza, con polling di
   `GET /backend/review-api.php?route=decisions&status=approved&undistributed=1`;
   a distribuzione fatta chiama `POST ?route=ack` con i link dei post
   (`facebook_url`, `instagram_url`, `newsletter`): ack idempotente.

La stessa sezione esiste anche nel pannello operativo (`/backend/?section=review`),
dove si generano/revocano le chiavi API e si impostano gli indirizzi email.

## Sicurezza e indicizzazione

- /preview: `X-Robots-Tag: noindex, nofollow` + meta robots; non è una pagina Astro,
  quindi non entra nella sitemap. Bozze solo nel database dell'editor, mai in `dist/`.
- Sessione unica del pannello (cookie `Secure; HttpOnly; SameSite=Strict`, path `/`
  così vale anche su /preview), CSRF su ogni POST, audit `review_approve_<id>` /
  `review_changes_<id>`.
- API deposito/esiti: chiave dedicata separata da quella analytics, solo hash SHA-256
  in `<privato>/review-api.json` (0600), header `X-TPS-Review-Key` oppure
  `Authorization: Bearer`, mai in query string, rate limit 120/min e lockout dopo
  10 respinte in 10 minuti. Rotazione: massimo 2 chiavi valide.
- Guardie deposito: mai sovrascrivere un contenuto pubblicato o una bozza di un
  altro autore. Copertina via base64 (max 10 MB) con alt/autore/licenza obbligatori,
  registrata nei media dell'editor.
- Email best-effort via SMTP del pannello: se SMTP non è configurato il deposito
  riesce comunque e l'evento resta nei log; oggetto solo ASCII, corpo max 8 KB.

## API per Muse

Header: `X-TPS-Review-Key: <chiave>` (generata nel pannello, sezione Bozze da approvare).

Deposito bozza:

```http
POST /backend/review-api.php?route=draft
Content-Type: application/json

{
  "type": "blog",
  "slug": "stampante-offline-windows-11",
  "score": 91,
  "social": "Testo per i social",
  "data": {"title": "…", "description": "…", "published": "2026-12-27",
           "author": "Redazione Trasys", "social": "…"},
  "body": "Markdown…",
  "cover": {"id": "stampante-offline", "alt": "…", "author": "…",
            "license": "Pexels", "filename": "copertina.webp",
            "data_base64": "…"}
}
```

Risposta: `{ok, decision_id, status:"pending", review_url, notified}`.
Con `"auto_approve": true` nel payload la bozza si pubblica subito al deposito
(decisione `approved`, `decided_by=auto-approvazione`, notifica distribuzione a Muse):
risposta con `status:"approved"`, `auto_approved:true` e `public_url`.
Gli articoli (`blog`) escono sempre in `/blog/<slug>/` su ogni sito: un `public_path` diverso viene ignorato. Per gli altri tipi è facoltativo (default: `/<slug>/` per `pages`, `/<tipo>/<slug>/` altrimenti). Ruoli e regole: [RUOLI-E-REGOLE.md](RUOLI-E-REGOLE.md).

Esiti e ack:

```http
GET  /backend/review-api.php?route=decisions&status=approved&undistributed=1
POST /backend/review-api.php?route=ack   {"decision_id": 12, "facebook_url": "…", "instagram_url": "…"}
GET  /backend/review-api.php?route=status
```

## Copertina e controllo del testo (01/01/2027)

Negli articoli la copertina inviata con `cover` diventa la **prima immagine del testo**: sta in cima alla pagina e fa da foto nella card dell'elenco (`backend/content/content-body.php`). Nel `body` non va ripetuta.

- Se il testo cita un'immagine del sito che non esiste, la copertina prende il posto della prima. Se ne restano altre, o senza `cover`, il deposito risponde `422 testo da correggere`.
- I segnaposto come `[immagine: schermata…]` sono respinti con `422`.
- I collegamenti a una sezione spostata si correggono da soli: l'elenco è `moved_sections` in `backend/site.php`, es. `['guide' => 'blog']`.
- Una bozza si può inviare di nuovo con lo stesso `id` di copertina: il file nuovo riceve un id libero.

A ogni pubblicazione il comando `sync` corregge allo stesso modo gli articoli già online che hanno la foto in fondo e un'immagine inesistente nel testo. Ogni correzione è una revisione, annullabile dall'editor. Le bozze in attesa non vengono toccate. I segnaposto già pubblicati non si tolgono da soli.

## Limiti noti

- Doppia sorgente contenuti (Git `src/content/blog/` vs editor DB): il ponte
  sync/export esistente va collaudato sul flusso deposito → approvazione → build
  prima di usarlo per le guide giornaliere.
- Anteprima vera in /preview: link alla pagina di anteprima dell'editor (nuova
  scheda); in pagina resta sempre il testo completo con i comandi in fondo.
