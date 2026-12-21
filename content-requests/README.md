# Richieste all'editor del Core

Canale con cui **Claude** (redazione: articoli programmati, traduzioni) e **SEO Autopilot** (campi SEO, dati di visibilità) scrivono nell'editor senza toccare i Markdown.

1. Si aggiunge un file `content-requests/AAAAMMGG-HHMM-<descrizione>.json` su `main` (commit o PR).
2. Il workflow **Contenuti - richieste all'editor** lo applica sul server (cPanel, nessun indirizzo pubblico) in un'unica transazione: un errore = nessuna modifica, e il file resta per la correzione.
3. Se la richiesta riesce il file viene rimosso e l'esito resta nel registro `content-requests/registro.md`. Con `"publish": true` riparte la pubblicazione di staging e di www.upakk.com (backup compreso).

```json
{
  "author": "claude",
  "note": "Venerdì: nuova ricetta",
  "publish": true,
  "ops": [
    {"op": "save", "type": "ricette", "slug": "...", "data": {...}, "body": "markdown", "status": "published"},
    {"op": "translation", "type": "ricette", "slug": "...", "lang": "en", "data": {"title": "...", "description": "..."}, "body": "..."},
    {"op": "seo", "type": "ricette", "slug": "...", "lang": "en", "fields": {"title": "...", "description": "..."}},
    {"op": "observe", "type": "ricette", "slug": "...", "lang": "it", "kind": "ranking", "source": "openseo", "on": "2026-12-04", "metrics": {"query": "...", "position": 7.2}},
    {"op": "rename", "type": "ricette", "from": "...", "to": "..."},
    {"op": "rollback", "type": "ricette", "slug": "...", "revision": 3},
    {"op": "redirect", "type": "ricette", "from": "indirizzo-vecchio", "to": "pagina-che-resta"},
    {"op": "track", "type": "ricette", "slug": "...", "keywords": ["parola principale", "parola secondaria"], "target": "/ricette/.../"}
  ]
}
```

- `data` segue lo schema del tipo (`backend/content-schemas/<tipo>.schema.json`); corpo solo Markdown, niente HTML.
- Stati: `draft` (visibile solo sullo staging, anteprima), `published`, `scheduled` + `publish_at` (ora UTC; il cron del Core la pubblica, poi serve una pubblicazione del sito).
- Traduzioni: `kind`, `lang`, `source` e `source_hash` li completa l'editor con l'impronta corrente dell'originale. `machine` vale `true` di default, `reviewed` `false`.
- SEO Autopilot (`"author": "autopilot"`) può usare solo `seo`, `observe` e `rollback`.
- `rename` è **sospeso** (04/12/2026) per i tipi pubblicati via GitHub: il sito non applicherebbe il redirect 301 e la vecchia pagina sparirebbe. È disponibile solo per i tipi le cui pagine le scrive il Core (fase 2, `core_pages`); su uPakk oggi nessuno.
- Ogni operazione diventa una revisione firmata e annullabile (`rollback`).
- `track` (21/12/2026): parole chiave da seguire nella dashboard SEO (plugin TPS SEO Manager ≥ 0.6.3, sezione SEO → Parole chiave), collegate alla pagina `target` (percorso del sito, es. `/ricette/fileja-alla-nduja/`, `/en/recipes/…`). Da 1 a 50 parole, massimo 150 caratteri; minuscole e spazi le sistema il plugin. `type`/`slug` sono facoltativi e servono solo al riepilogo. Parola nuova: aggiunta; già seguita senza pagina: collegata a questa; già seguita per **un'altra** pagina: non cambiata e segnalata come conflitto nel riepilogo (due pagine che si contendono la stessa ricerca: va scelta una sola pagina). Stessa transazione delle altre operazioni. SEO Manager spento: operazione saltata e segnalata, il resto della richiesta si applica. Solo l'autore `claude`. Ogni pagina nuova porta la sua `track` (skill `tps-seo-base`).
- `redirect` (05/12/2026): 301 da un indirizzo che non è più un contenuto (eliminato, doppione, 404 segnalato dal SEO Manager) a un contenuto esistente. Senza `lang` vale per tutte le lingue che usano lo slug italiano; con `lang` solo per l'indirizzo tradotto di quella lingua. Rifiutato se l'indirizzo di partenza è un contenuto vivo. Solo l'autore `claude`.

## Pagine, blocchi e script (1.0.0)
- Tipo `pages` (pagine libere multilingua): `{"op": "save", "type": "pages", "slug": "chi-siamo", "data": {"title", "description", "h1"?, "published", "draft", "photo"?, "blocks": [...], "scripts"?: [...], "noindex"?}, "body": "..."}`.
- `blocks` (anche in `blog` e `calabria`, e tradotti nelle `translation`): `text {md}`, `photo {photo, caption?, wide?}`, `gallery {photos[2..24], caption?}`, `youtube {id, title, caption?, start?}`, `vimeo {id, title, caption?}`, `video {src: /media/... o https ...mp4|webm, title, caption?, poster?}`.
- `scripts`: `{kind: "src", src: "https://...", placement: "head"|"body", async?, defer?, module?}` o `{kind: "inline", code, placement, module?}`. Formato e regole: [guida dell'editor del Core](../docs/tps/EDITOR.md).
