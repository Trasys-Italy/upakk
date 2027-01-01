# Ruoli e regole comuni dei siti TPS

**Versione:** 1.0 del 01/01/2027 · **In vigore** dall'unione nel master approvata dal titolare.
**Vale per:** tutti i siti TPS e chiunque ci lavori (Claude, Muse, altre AI, collaboratori). È l'unico documento sui ruoli: gli altri rimandano qui.

## 1. Chi fa cosa

| Ambito | Responsabile | Gli altri |
|---|---|---|
| Decisioni, approvazioni, chiavi, accessi e spese | **Antonio (titolare)** | propongono |
| Piattaforma: Core, plugin, tema, pubblicazioni, correzioni | **Claude (master editor)** | lasciano una segnalazione ([MASTER-EDITOR.md](MASTER-EDITOR.md)) |
| Grafica: stile, layout, modelli di pagina, logo nei siti | **Claude**, dal tema del master | Muse propone con una segnalazione |
| Articoli in `/blog/`: testo, copertina, testo social | **Muse**, con l'API delle bozze | Claude non scrive articoli in `/blog/`, salvo richiesta del titolare |
| Social e distribuzione degli articoli | **Muse**, tramite l'iscrizione alla newsletter | — |
| Sezioni proprie di un sito (uPakk: ricette, Calabria, dispensa) e loro traduzioni | **Claude**, con le richieste all'editor | Muse propone argomenti |
| Pagine istituzionali, prezzi, testi legali | **Claude** prepara, **Antonio** approva | — |
| SEO tecnica, redirect, sitemap, misurazioni | **Claude** | Muse legge i dati con l'API analytics |

**Un ambito, un responsabile.** Nel dubbio non si interviene: si chiede al titolare.

## 2. La directory comune `/blog/`

1. Gli articoli di ogni sito TPS stanno in **`/blog/<slug>/`**, con l'elenco in `/blog/`. Nelle altre lingue: `/en/blog/<slug>/`, `/pl/blog/<slug>/`.
2. L'etichetta nel menu è libera («Magazine e guide», «Racconti»): cambia il nome, non l'indirizzo.
3. «Guide», «Notizie» e simili sono argomenti, non altre directory. Non si creano `/guide/`, `/news/`, `/magazine/`.
4. Le sezioni con contenuti strutturati restano dove sono (uPakk: `/ricette/`, `/calabria/`, `/dispensa/`): sono già indicizzate e hanno dati propri.
5. Un indirizzo pubblicato non si cambia. Se è indispensabile serve un redirect **301 permanente**, che non si toglie più.
6. Un sito che sposta la sezione aggiorna nello stesso intervento: rotte, redirect, collegamenti interni e newsletter (`auto.prefixes` e `auto.moved`, altrimenti gli iscritti ricevono di nuovo tutti gli articoli vecchi).

## 3. Come nasce un articolo

1. **Muse** controlla che l'argomento non sia già trattato e deposita la bozza con l'API ([BOZZE-DA-APPROVARE.md](BOZZE-DA-APPROVARE.md)), tipo `blog`.
2. **Antonio** la legge in `/preview` e preme Approva o Richiedi modifiche. Con l'**auto-approvazione** accesa la bozza va online subito, senza questo passaggio: l'interruttore è del titolare e si consiglia spento finché il flusso non è collaudato su quel sito.
3. Il sito si pubblica, la newsletter parte dopo 2 ore e Muse distribuisce sui social.
4. Sui siti in più lingue **Claude** aggiunge le traduzioni: l'API delle bozze accetta solo l'italiano.

## 4. Regole per tutti

- Fatti verificati su fonti lette davvero. Niente persone, citazioni, recensioni o dati inventati.
- Foto con licenza verificata, autore e testo alternativo. La copertina si carica insieme alla bozza (campo `cover`): un percorso a un file che non esiste sul sito va online come immagine rotta.
- Un argomento, una pagina: niente doppioni.
- Muse non modifica i repository e non tocca contenuti pubblicati o bozze altrui. Claude non modifica una bozza di Muse in attesa di approvazione.
- Ogni modifica comune nasce nel master e poi arriva ai siti, mai il contrario.
- Nessun segreto nei repository, nelle segnalazioni o nelle chat.
- Se due regole si contraddicono vale la decisione più recente del titolare, e questo documento si aggiorna.

## 5. Stato dei siti

| Sito | Articoli | Note |
|---|---|---|
| uPakk | `/blog/` in ogni lingua | prima EN `/stories/` e PL `/historie/`, mai pubblicati su www |
| Trasys | `/blog/` | prima `/guide/`: redirect 301 permanenti |
| Fotovoltaico Pro | da adottare | con la migrazione al Core del master |
| IperNatura e nuovi siti | `/blog/` dalla nascita | già nel progetto di partenza `tps-starter` |
