# TPS Core — Shared Development & Integration Rules

**Progetto:** Trasys Project Studio (TPS)  
**Versione documento:** 1.4  
**Data:** 18 dicembre 2026 (v1.3: 5 dicembre 2026; v1.2: 4 dicembre 2026; v1.1: 2 dicembre 2026)  
**Destinatari:** tutti i provider AI, sviluppatori e manutentori dei progetti TPS  
**Validità:** direttive comuni di sviluppo; le decisioni implementative ancora aperte sono esplicitamente indicate.

## 1. Mandato condiviso

TPS Core deve diventare un unico prodotto software, sviluppato in maniera collaborativa da tutti i provider AI coinvolti nei progetti Trasys e adottato in maniera comune da tutti i Template compatibili.

Le seguenti regole sono vincolanti per le attività future:

- Un'unica sorgente ufficiale del codice TPS Core.
- **uPakk è il Developer Master**, con priorità nello sviluppo e approvazione tecnica autonoma obbligatoria delle modifiche condivise provenienti dagli altri progetti.
- Ogni intervento parte dall’ultimo stato verificato del codice e deve spiegare in dettaglio cosa viene fatto e perché.
- Tutti i plugin devono essere progettati e realizzati per integrarsi nel TPS Core.
- Ogni progetto contribuisce al miglioramento dei componenti comuni senza creare varianti permanenti del Core o dei plugin condivisi.
- Ogni installazione rimane autonoma, con database, utenti, credenziali, contenuti, configurazioni e backup propri.
- Le personalizzazioni del singolo progetto rimangono separate dal codice comune.
- Preservare il lavoro già svolto: consolidare, non ricostruire indiscriminatamente.

**Regola di composizione di ogni progetto TPS (v1.3, decisione del titolare, 5 dicembre 2026):**

1. **Un Core**: lo stesso TPS Core per tutti i progetti.
2. **Plugin comuni**: ogni plugin si deve poter installare su qualsiasi Core, anche se è nato per le esigenze di un altro progetto TPS. Niente plugin legati a un solo sito.
3. **Un tema Astro unico per ogni sito**: ogni sito ha il proprio tema Astro, sviluppato apposta. È l'unica parte propria del progetto, insieme a contenuti e configurazione.
4. **Un e-commerce uguale per tutti**: lo stesso e-commerce in ogni progetto; le differenze passano da configurazione e tema, non da varianti del codice.

## 2. Architettura di riferimento

```text
Trasys Project Studio (TPS)
  ├── uPakk — Developer Master: priorità e validazione tecnica
  ├── TPS Core — sorgente ufficiale, versioni e release
  ├── TPS Plugin Library — componenti riutilizzabili
  ├── TPS Plugin Registry — compatibilità e versioni
  └── Template indipendenti
       ├── Fotovoltaico Pro
       │    ├── TPS Core locale
       │    ├── Plugin compatibili
       │    ├── Frontend Astro
       │    └── Database e configurazione autonomi
       ├── UPAKK
       │    └── Stessa architettura, dati e configurazione propri
       └── IperNatura
            └── Stessa architettura, dati e configurazione propri
```

TPS Studio è la fabbrica e il centro di coordinamento dello sviluppo, non una dipendenza runtime obbligatoria dei siti installati. La condivisione riguarda il codice e le release, non i database dei clienti.

## 3. Responsabilità dei componenti

### TPS Core

Il Core è responsabile dei servizi tecnici condivisi: installazione, configurazione, autenticazione, MFA dell'Amministratore Tecnico secondo le policy vigenti, identità, sessioni, RBAC, gestione sicura dei segreti, Plugin Manager, audit, SMTP, backup e ripristino, staging, aggiornamenti e rollback.

Le funzionalità operative e specifiche di settore non devono essere incorporate nel Core se possono essere realizzate mediante plugin. Non duplicare autenticazione o servizi comuni nei plugin.

**Eccezione v1.2 — l'editor dei contenuti è del Core** (decisione del titolare, 4 dicembre 2026): «TPS senza editor non può esistere». Archivio dei contenuti, editor, media, traduzioni, revisioni e redirect fanno parte del Core (`backend/content/`, `backend/editor/`). Il plugin `tps-content-editor` è ritirato. Le sezioni Post, Pagine e Media del pannello operativo sono del Core; un plugin può fornire solo la sezione SEO.

### TPS Plugin

Ogni plugin è un componente versionato, riutilizzabile e integrabile con le interfacce ufficiali del Core. Non deve dipendere dal dominio, dal database o dalle credenziali di un progetto particolare.

### Template e frontend

Il Template assembla Core, plugin, configurazione, contenuti, design system e frontend. Astro è il frontend di riferimento per i progetti web attuali. Le personalizzazioni grafiche, i testi, i cataloghi e le regole commerciali specifiche rimangono nel rispettivo progetto.

## 4. Situazione di partenza e recupero del codice

| Progetto | Repository noto | Situazione da consolidare |
|---|---|---|
| Project Studio | `Trasys-it/twc-project-studio` | Manuale architetturale, registro Template, specifiche della fabbrica |
| Fotovoltaico Pro | `Trasys-it/fotovoltaico-pro` | Core e backend operativo integrati, Plugin Manager, prototipo editoriale, FCC |
| UPAKK | `edomea/upakk` | Core derivato da Fotovoltaico Pro e parametrizzato; shop, catalogo, configuratore e social |
| IperNatura | `Trasys-it/template-ipernatura` | Progetto Core-first, integrazione Astro e installer; wishlist dei plugin |
| VenVia Core | `Trasys-it/venvia-core` | Ecosistema gestionale da valutare per eventuali componenti tecnici condivisibili, senza assimilare automaticamente il dominio ERP al TPS Core |
| Template ufficiale precedente | `Trasys-it/twc-template` | Riferimento da inventariare |

I nomi precedenti TWC, VenVia Project Studio e gli identificativi tecnici esistenti possono ancora comparire nei repository. La nomenclatura di destinazione è TPS. Non rinominare o migrare automaticamente URL, repository, namespace, identificativi di sicurezza o configurazioni.

Prima di modificare il Core:

1. Identificare i commit effettivi utilizzati dai progetti.
2. Inventariare codice, dipendenze, schemi dati, configurazioni e differenze.
3. Confrontare le implementazioni, recuperando le soluzioni migliori senza perdere funzionalità o protezioni di sicurezza.
4. Separare le componenti tecniche comuni dalle funzioni di business e dalle personalizzazioni.
5. Definire la baseline comune e documentare le incompatibilità e le migrazioni necessarie.
6. Verificare backup, ripristino e conservazione delle identità prima di sostituire installazioni esistenti.

Non presumere che la presenza del codice nel repository equivalga a una funzionalità collaudata o installata.

## 5. Organizzazione GitHub e sorgente ufficiale

L'organizzazione di riferimento proposta è `Trasys-it`.

| Repository di destinazione proposto | Responsabilità |
|---|---|
| `tps-studio` | Coordinamento dei progetti e dei provider AI |
| `tps-core` | Unica sorgente ufficiale del Core |
| `tps-plugin-registry` | Registro release, dipendenze e compatibilità |
| `tps-plugin-<id>` | Sorgente indipendente del singolo plugin |

Questi nomi sono proposte da confermare e non attestano l'esistenza dei repository. Verificare prima se esiste già una sorgente ufficiale equivalente, evitando duplicati. Conservare repository e storico Git esistenti. Non trasferire, rinominare, cancellare o creare repository pubblici/privati senza le autorizzazioni appropriate.

I Template possono contenere copie distribuite dei componenti per esigenze di installazione, ma non devono trattarle come sorgenti indipendenti da sviluppare. Una correzione comune deve risalire al repository ufficiale e tornare nei Template mediante una release identificabile. Sono vietate modifiche permanenti alle copie locali non riconciliate con la sorgente ufficiale.

## 6. Workflow collaborativo per tutti i provider AI

Quando un provider individua una nuova necessità durante lo sviluppo di un Template:

1. Classificare la richiesta: Core, plugin esistente, nuovo plugin o personalizzazione locale.
2. Consultare lo stato Git e la documentazione della sorgente ufficiale prima di intervenire.
3. Per una funzionalità comune, aprire un branch dedicato nel repository del componente ufficiale, non sviluppare una variante del Core nel Template.
4. Implementare la modifica con test, documentazione, migrazioni e compatibilità dichiarata.
5. Aprire una Pull Request e sottoporla al gate obbligatorio del Developer Master uPakk e ai controlli richiesti dal progetto.
6. Collaudare su staging e verificare la riusabilità su almeno un secondo Template compatibile prima della promozione nella libreria condivisa.
7. Preparare una release versionata, firmata e documentata secondo il contratto Core.
8. I Template interessati adottano la nuova release mediante il processo di aggiornamento approvato dall'Amministratore Tecnico locale.

Se il repository ufficiale non è disponibile o il contratto comune non è ancora definito, documentare la necessità e conservare la modifica in un branch di lavoro isolato, senza presentarla come standard definitivo. Segnalare il blocco all'operatore.

### Coordinamento multi-provider

- GitHub costituisce il riferimento comune per il codice, le specifiche, lo stato e lo storico delle modifiche.
- Ogni provider deve leggere le direttive condivise e gli handover prima di intervenire.
- Non sovrascrivere il lavoro di altri provider; verificare il branch e il commit di partenza e rilevare conflitti prima delle scritture.
- Non modificare la stessa componente contemporaneamente senza coordinamento.
- Registrare decisioni, file modificati, commit, test effettivamente eseguiti, rischi e attività residue.
- Nessun merge, rilascio o deploy del codice non autorizzato.
- Budget aggiuntivo predefinito pari a zero; richiedere autorizzazione prima di operazioni a pagamento. Non presumere che un abbonamento AI includa il consumo API.

## 7. Contratto comune dei plugin

Tutti i plugin devono rispettare il contratto di integrazione del TPS Core, da verificare e consolidare sul codice effettivo.

Requisiti minimi:

- ID univoco, nome ufficiale, versione semantica, API supportata, compatibilità Core, dipendenze ed entrypoint.
- Manifest conforme al Plugin Manager ufficiale.
- Dichiarazione delle capacità e dei permessi richiesti; verifiche RBAC e proprietà dei dati lato server.
- Installazione, attivazione, disattivazione, aggiornamento e disinstallazione governati dal Core.
- Pacchetto verificabile tramite checksum e firma digitale; codice installato in area privata secondo il contratto di sicurezza.
- Migrazioni versionate, ripetibili in sicurezza e non distruttive per default.
- Configurazione per installazione, separata dal codice; nessun segreto o dato reale nei pacchetti condivisi.
- Riutilizzo dei servizi Core mediante interfacce documentate.
- Test unitari e di integrazione, changelog, documentazione e rollback.
- Disattivazione e disinstallazione non devono cancellare automaticamente i dati dell'utente.

### Compatibilità con il sistema esistente

Il Plugin Manager verificato in Fotovoltaico Pro riconosce attualmente `twc-plugin.json`, API `twc-plugin-api-1`, entrypoint PHP sotto `src/` e capacità dichiarate. Verifica pacchetti firmati e li installa in stato inattivo. L'attivazione e l'esecuzione effettiva dei plugin devono ancora essere completate e collaudate.

Non aggirare il Plugin Manager tramite un loader parallelo. Non dichiarare operative API, hook, dipendenze o interfacce ancora da implementare. L'evoluzione dello standard deve preservare la compatibilità oppure fornire una migrazione esplicita.

## 8. Inventario iniziale dei plugin candidati

I nomi, ad eccezione di TPS Editor Plugin, sono proposte organizzative. Le righe seguenti identificano funzionalità presenti o pianificate, non release già certificate.

| Componente | Origine | Stato indicativo |
|---|---|---|
| TPS Backend Plugin | Fotovoltaico Pro / UPAKK | Backend operativo presente, estrazione da completare |
| **TPS Editor Plugin** | Fotovoltaico Pro | Prototipo pagine; architettura plugin e Astro da implementare |
| TPS E-commerce Plugin | UPAKK | MVP shop, carrello e ordini |
| TPS Product Plugin | UPAKK | Anagrafica, ricette, lotti e scadenze |
| TPS Product Configurator Plugin | UPAKK | Composizione, volume, peso e capienza |
| TPS Payment Plugin | UPAKK | Integrazione PayPal presente nel codice |
| TPS Social Plugin | UPAKK | Studio campagne e connettore dry-run; pubblicazione API non operativa |
| TPS Shipping Plugin | UPAKK | Punti di ritiro e logica di spedizione parziali |
| TPS FCC Plugin | Fotovoltaico Pro | Simulatore commerciale FCC 0.3.20 sul branch dedicato |
| TPS SEO Plugin | IperNatura / altri | Pianificato |
| TPS Analytics Plugin | UPAKK / altri | Pianificato |
| TPS Warehouse Plugin | IperNatura / altri | Architettura da definire |

CMS Bridge e PrestaShop Bridge figurano inoltre nella wishlist di IperNatura; valutarne il perimetro e l'eventuale sovrapposizione con Editor ed E-commerce. Non creare automaticamente ulteriori plugin per ogni singola funzione: definire confini e dipendenze coerenti.

Nessuna release ufficiale firmata e collaudata su più Template è stata verificata per questi componenti al momento della redazione.

## 9. Primo caso applicativo: l'editor del Core (v1.2)

Fino alla v1.1 si chiamava **TPS Editor Plugin** e doveva nascere dal prototipo di Fotovoltaico Pro (`Trasys-it/fotovoltaico-pro`, `feature/fvp-phase3-pages-editor`, PR #56). Il 3–4 dicembre 2026 il titolare ha deciso:

1. **L'editor fa parte del TPS Core**, non è un plugin. Il plugin `tps-content-editor` 1.0 è ritirato; la sua logica (archivio, schemi, comandi di pubblicazione) è passata nel Core senza spostare dati.
2. **Interfaccia: Decap CMS** (open source, MIT, versione fissata in `scripts/build-editor.sh`), servito dal Core in `/backend/editor/` con un backend proprio verso l'archivio del Core. Niente account GitHub né backend Git: utenti, password, TOTP, sessioni e ruoli sono quelli del Core. Sveltia CMS è stato scartato perché supporta solo backend Git.
3. **Architettura di pubblicazione: «Astro disegna i modelli, il Core genera le pagine».** Astro resta il renderer della grafica: testata, menu, piè di pagina, stili, componenti e **modelli vuoti** per ogni tipo di contenuto, costruiti su GitHub solo quando cambia la grafica. Il Core PHP, al salvataggio, riempie i modelli con i dati dell'archivio e scrive le pagine HTML statiche sul server, senza GitHub e senza Node (l'hosting cPanel non ha Node.js). Questa scelta **sostituisce** la direttiva v1.1 «non introdurre un secondo frontend PHP»: il PHP non disegna nulla, compila i modelli prodotti da Astro. Ogni sezione passa al Core solo con la prova «HTML identico» rispetto alla build Astro.
4. **Indipendenza da GitHub per i contenuti**: un contenuto scritto a mano va online dal server. GitHub resta per il codice (Core, tema, plugin).

Fasi:
- **Fase 1 (4 dicembre 2026, uPakk)**: archivio nel Core, editor Decap nel pannello (Post, Pagine, Media), plugin eliminato. Le pagine si generano ancora con la build Astro (richiesta di pubblicazione letta dal workflow del progetto).
- **Fase 2**: generazione delle pagine dal Core sui modelli esportati dal tema, prima su una scheda prodotto in staging; poi pagine, articoli e ricette, una sezione alla volta con la prova «HTML identico».
- **Fase 3**: menu, piè di pagina e categorie modificabili; ritiro dei workflow di pubblicazione dei contenuti; anteprima vera (pagina generata in una cartella di prova).

Direttive confermate dalla v1.1:
- L'Editor può pubblicare autonomamente i propri contenuti secondo i ruoli del Core. Non estendere questa regola al codice o ai social.
- Nessuna pagina indicizzata può sparire: niente eliminazione dei contenuti dall'editor; i cambi di indirizzo passano da redirect 301.
- Fotovoltaico Pro adotta l'editor del Core: migrare la pagina Configuratore e gli otto approfondimenti preservando contenuti, grafica, attribuzione, URL e collegamenti; estendere i blocchi se una struttura non è rappresentabile. FCC resta un modulo separato (`/configuratore/` collega a `/fcc/`). Contenuto Configuratore: `feature/fcc-commercial-v01`, commit `2990f2c3231e6031944cde4c54aaf4a2a92d52e8`; homepage: commit `98d71c84c82c143dce01f63334e4874d46448129`.

## 10. Manifest dei Template e distribuzione

Ogni Template dovrà dichiarare le versioni effettivamente utilizzate, ad esempio in `tps-project.json`. Schema e identificativi definitivi da concordare con il Core.

Esempio puramente illustrativo:

```json
{
  "project": "upakk",
  "core": "1.0.0",
  "frontend": "astro",
  "plugins": {
    "tps-backend": "1.0.0",
    "tps-editor": "1.0.0",
    "tps-ecommerce": "1.0.0",
    "tps-product": "1.0.0"
  }
}
```

Le versioni riportate non sono versioni attualmente installate. Il manifest non deve contenere credenziali. Il registro deve distinguere versione richiesta, disponibile, installata e verificata per ciascun ambiente, con compatibilità, dipendenze e provenienza della release. Preferire versioni riproducibili e checksum verificabili.

TPS Studio pubblica o segnala gli aggiornamenti; l'Amministratore Tecnico di ogni Template autorizza l'installazione locale. Nessun aggiornamento forzato o silenzioso.

## 11. Roadmap di consolidamento

1. Inventario e confronto del codice dei Core nei diversi progetti.
2. Identificazione della sorgente ufficiale TPS Core e congelamento delle nuove varianti permanenti.
3. Consolidamento delle funzionalità comuni e separazione delle personalizzazioni.
4. Definizione e implementazione del contratto plugin e dei servizi condivisi mancanti.
5. Prima release comune TPS Core 1.0 da collaudare, senza dichiararla pronta prima dei test.
6. TPS Editor Plugin come prova di integrazione, recuperando il prototipo di Fotovoltaico Pro e dando priorità alla validazione uPakk; collaudare entrambi i Template.
7. Migrazione progressiva e reversibile delle installazioni Fotovoltaico Pro, UPAKK e IperNatura; ordine definitivo subordinato alle dipendenze e ai rischi.
8. Estrazione e promozione nella libreria degli altri plugin, dopo collaudo.
9. Aggiornamento del registro e degli handover di tutti i Template.

Lo sviluppo dei singoli progetti può continuare, purché le nuove funzionalità comuni seguano il percorso di consolidamento. Non bloccare modifiche puramente locali e non sostituire sistemi funzionanti con prototipi non verificati.

## 12. Criteri di accettazione e sicurezza

Una release comune è promuovibile quando risultano verificati:

- build e test pertinenti; compatibilità con Core e dipendenze dichiarate;
- installazione, attivazione, aggiornamento e rollback;
- autorizzazioni, isolamento dati, gestione dei segreti, sessioni, CSRF e sanitizzazione;
- migrazioni senza perdita di dati o identità, backup e ripristino in ambiente isolato;
- funzionamento su almeno due Template compatibili per i plugin destinati alla libreria condivisa;
- autonomia del Template con TPS Studio offline;
- documentazione, firma, versione e autorizzazione al rilascio.

Test non eseguito significa non verificato. Non inventare risultati, commit o deployment. Nessun dato personale, segreto, chiave privata, backup reale o credenziale deve essere trasferito tra Template o pubblicato nei repository.

## 13. Istruzioni operative per il provider destinatario

Tratta questo documento come direttiva comune di progetto. Prima del prossimo intervento:

1. Leggi il codice e la documentazione attuale del tuo progetto.
2. Identifica le copie del Core e i moduli candidati a diventare plugin TPS.
3. Classifica ogni componente come Core, plugin condivisibile o personalizzazione del Template.
4. Documenta differenze, commit di riferimento, dipendenze, funzionalità già implementate e test realmente eseguiti.
5. Segnala quali miglioramenti possono essere recuperati nel Core comune e quali moduli possono essere estratti in plugin.
6. Proponi una migrazione non distruttiva con passi, rischi e criteri di verifica.
7. Non avviare trasferimenti, rinomine, sostituzioni di Core, merge, deploy o spese aggiuntive senza autorizzazione.
8. Mantieni un handover Markdown aggiornato nel repository e usa un `AGENTS.md` comune, o un riferimento versionato equivalente, per rendere queste regole disponibili a tutti i provider.

Il primo output richiesto al provider è un inventario verificabile e un piano di allineamento del proprio progetto al TPS Core unico. Distinguere chiaramente fatti verificati, proposte e attività ancora da svolgere.

## 14. Governance: uPakk Developer Master (direttiva vincolante)

**uPakk (`edomea/upakk`) è il Developer Master dell’ecosistema TPS.** Ha priorità nella roadmap dei componenti comuni e nella risoluzione dei conflitti tecnici. Fotovoltaico Pro, IperNatura e i futuri Template sono Developer Contributor. Tutti possono proporre e sviluppare miglioramenti, ma nessuna modifica condivisa proveniente da altri progetti o plugin può essere integrata nella sorgente comune senza approvazione tecnica del Developer Master. La priorità non autorizza regressioni negli altri Template.

Il ruolo Master riguarda la governance dello sviluppo, non la proprietà dei dati o l’esecuzione runtime dei siti. La sorgente ufficiale di TPS Core e di ogni plugin è unica ed è custodita nel repository master `edomea/upakk` (decisione del titolare del 02/12/2026, resa obbligatoria per tutti i siti il 18/12/2026: vedi §14.3). Il sito pubblico uPakk non deve ospitare un servizio di approvazione esposto né diventare una dipendenza operativa degli altri siti. Le modifiche puramente locali che non alterano contratti o codice condiviso non richiedono il gate Master.


### 14.1 Flusso obbligatorio delle modifiche condivise

1. Il Contributor legge l’ultimo stato ufficiale del componente e dell’integrazione uPakk, identifica base SHA e branch e documenta obiettivo, motivazione, impatto e dipendenze.
2. Sviluppa su branch isolato, senza modificare direttamente main o le installazioni operative; conserva i commit precedenti.
3. Apre una PR con diff, test, compatibilità, migrazioni, rischi e piano di rollback.
4. Il Developer Master esamina automaticamente il candidato su un ambiente di test uPakk isolato, con dati sintetici e versioni delle dipendenze dichiarate. Verifica anche le integrazioni degli altri Template compatibili interessati.
5. Il gate restituisce APPROVATO, RESPINTO oppure BLOCCATO/DA REVISIONARE, con motivazioni, evidenze, SHA esatto del candidato e versione delle regole. Mancanza di evidenze, test falliti o accessi insufficienti equivalgono a mancata approvazione. Nessuna approvazione presunta.
6. Solo un candidato approvato può accedere ai successivi gate di merge e release. Qualsiasi modifica del candidato o della base che invalida i test richiede nuova validazione.
7. Release firmata e documentata; adozione locale solo previa autorizzazione dell’Amministratore Tecnico. L’approvazione tecnica non è autorizzazione a installare, spendere o pubblicare in produzione.

Anche le modifiche originate da uPakk devono superare i controlli comuni di sicurezza, compatibilità e qualità. Non derogare alle protezioni degli altri Template.

### 14.2 Approvazione autonoma e implementazione proposta

Realizzare un **TPS Master Validator** mediante GitHub Actions e/o un'app GitHub con permessi minimi, protezioni dei branch e check obbligatorio emesso da un'identità attendibile del Developer Master. Il nome e la scelta implementativa sono proposte; il requisito di approvazione autonoma uPakk è vincolante.

Controlli minimi: aggiornamento rispetto alla base ufficiale, build, lint, test unitari e integrati, compatibilità Core/plugin, sicurezza e isolamento, migrazioni e rollback, documentazione e handover, prova su uPakk e sugli altri Template interessati. Definire un contratto di report verificabile e legato al commit. Proteggere le regole del validator da modifiche dei Contributor; non eseguire codice non fidato con token di scrittura o segreti di produzione. Separare job di test non privilegiati e attestazione attendibile; nessuna autoapprovazione basata soltanto su un commento AI o su un check modificabile dalla PR.

L’automazione deve poter deliberare autonomamente per modifiche ordinarie che soddisfano le policy, senza richiedere la presenza continua di un provider AI. Modifiche a sicurezza, identità, dati, contratti incompatibili, policy del validator, operazioni distruttive o spese aggiuntive richiedono invece autorizzazione esplicita. Se il Master non è disponibile o non ha accesso, la PR resta bloccata; nessun bypass.

Verificare i permessi tra `edomea` e `Trasys-it`, la disponibilità delle protezioni GitHub e le quote CI prima di attivare il sistema. Budget extra zero. Al momento il Validator, le protezioni cross-repository e il gate automatico non sono stati implementati né verificati. Non dichiararli operativi.

### 14.3 Repository master obbligatorio per tutti i siti TPS (decisione del titolare, 18/12/2026)

**`edomea/upakk`, ramo `main`, è il repository master di TPS. Tutti i siti TPS lo seguono obbligatoriamente.** Vale per Trasys, Fotovoltaico Pro, IperNatura e ogni sito futuro.

1. **Nascita di un sito**: Core (`backend/`), plugin (`tps/plugins/`) e tema base (`tps/themes/tps-base/`) si copiano da un commit del master, indicato per SHA nel diario del nuovo repository. Le parti di uPakk (contenuti, traduzioni, foto, configurazione, moduli e-commerce non richiesti) restano fuori.
2. **Aggiornamenti**: un sito riceve le nuove versioni di Core e plugin solo dal master. Copia o confronto da un commit del master, mai da un altro sito.
3. **Sviluppo nato in un altro sito**: una modifica a Core, plugin o tema base fatta in un altro repository, anche per un'urgenza in produzione, va riportata nel master con una PR nello stesso ciclo di lavoro. Il master la riceve, la prova con i test comuni, le assegna la versione e la pubblica. Poi il sito di origine si riallinea alla versione del master. Finché la PR non è nel master, la modifica è una **divergenza aperta** e va annotata nell'handover di entrambi i repository.
4. **Versioni**: i numeri di versione di Core e plugin si assegnano solo nel master. In un altro sito non si crea una versione che il master non ha.
5. **Divergenze già presenti**: si chiudono riallineando il sito all'ultima versione del master. Per esempio, Trasys ha SEO Manager 0.5.7 mentre il master è alla 0.6.1, che contiene già l'OAuth di Trasys.
6. **Personalizzazioni locali** (contenuti, testi, colori, configurazione del sito, moduli solo suoi): restano nel repository del sito e non passano dal master, purché non modifichino Core, plugin o contratti comuni.
7. Il master resta una **sorgente di codice**, non un servizio. Nessun sito dipende dal sito pubblico uPakk per funzionare.

## 15. Continuità dello sviluppo e rendicontazione obbligatoria

### Prima di ogni intervento

Leggere `AGENTS.md`, documentazione, handover, branch ufficiale e ultimo commit remoto, non basarsi soltanto sulla chat o su una copia locale. Verificare anche PR e modifiche concorrenti pertinenti. Partire dall’ultima modifica effettivamente disponibile sul branch di lavoro autorizzato, riconciliata con la base ufficiale più recente; non confondere un branch sperimentale con una release approvata. Se la base è cambiata, esaminare le differenze e preservare il lavoro di tutti; non eseguire reset distruttivi o force-push. Se non è possibile verificare lo stato, dichiarare il blocco prima di scrivere.

Prima di modificare il codice, comunicare in dettaglio all’operatore:

- repository, branch, SHA di partenza e stato effettivo;
- cosa si intende realizzare, perché e quale esigenza risolve;
- soluzione tecnica, file e componenti interessati;
- impatto su Core, plugin, uPakk e altri Template, rischi, dipendenze e verifiche previste.

Durante lo sviluppo, spiegare le decisioni significative e motivare gli scostamenti dal piano; non limitarsi a messaggi generici di avanzamento.

### Dopo ogni intervento

Registrare modifiche realmente effettuate, motivazione, file, commit risultante, test realmente eseguiti ed esiti, problemi, decisioni non esplicitamente autorizzate, attività residue, stato di approvazione Master, merge, release e deploy. Indicare il prossimo punto preciso di ripartenza. Aggiornare l’handover nello stesso ciclo di sviluppo, preservando lo storico. Il provider successivo deve poter riprendere il lavoro senza dipendere dalla chat precedente.

Struttura documentale proposta (riusare equivalenti esistenti, senza duplicare fonti):

| File | Funzione |
|---|---|
| `AGENTS.md` | Direttive comuni e riferimento versionato a questo documento |
| `docs/ARCHITECTURE.md` | Contratti e integrazione |
| `docs/DEVELOPMENT-LOG.md` | Registro cronologico append-only delle modifiche e motivazioni |
| `docs/HANDOVER.md` | Stato corrente, branch, riferimento commit, verifiche e prossimo passo |
| `docs/ROADMAP.md` | Priorità, dipendenze e attività residue, con precedenza uPakk |
| `CHANGELOG.md` | Modifiche per release |
| `tests/` | Evidenze riproducibili di verifica |

Non inserire nel file il suo stesso SHA di commit futuro: indicare il commit del codice verificato e ricavare il commit dell’handover dallo storico Git. Non dichiarare completato ciò che è soltanto progettato, né inventare test o approvazioni.

**Istruzione immediata al provider destinatario:** recepire la versione 1.1 come direttiva comune, confrontarla con le regole già presenti nel proprio repository, segnalare conflitti e proporre un allineamento non distruttivo. Per uPakk, predisporre il ruolo Developer Master e il piano di attuazione del gate; per i Contributor, predisporre il flusso PR verso il Master. Non attivare workflow con costi extra, modificare protezioni o concedere nuovi permessi senza autorizzazione.

## 16. Riferimenti GitHub

- Manuale architetturale esistente: https://github.com/Trasys-it/twc-project-studio/blob/main/docs/TWC-PROJECT-STUDIO-MANUALE-ARCHITETTURA-v1.md
- Piano di riassemblaggio FVP: https://github.com/Trasys-it/twc-project-studio/blob/main/docs/FVP-REASSEMBLY-PLAN.md
- Wishlist IperNatura: https://github.com/Trasys-it/twc-project-studio/blob/main/templates/ipernatura/wishlist.json
- Architettura UPAKK: https://github.com/edomea/upakk/blob/main/docs/architettura.md
- Specifica TPS Editor Plugin: https://github.com/Trasys-it/fotovoltaico-pro/blob/feature/fvp-phase3-pages-editor/docs/FVP-PHASE3-PAGES.md

---

**Principio finale: un solo TPS Core, una libreria di plugin interoperabili, uPakk Developer Master con approvazione tecnica autonoma, più provider che proseguono dall’ultimo commit documentato e Template autonomi che adottano release compatibili e autorizzate.**
