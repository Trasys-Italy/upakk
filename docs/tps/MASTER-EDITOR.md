# Master editor del repository uPakk (regola del titolare, 30/12/2026)

Il repository `Trasys-Italy/upakk` (già `edomea/upakk`) è il **repository master dei siti TPS**. Per evitare interferenze:

- **Lo modifica solo il master editor**: Claude, nelle chat del progetto UPAKK (comprese le sue attività programmate). Branch, PR, merge, workflow e allineamento dei siti TPS sono compito suo.
- **Gli altri provider** (Muse, altre AI, altre chat o collaboratori) **non modificano** il repository: lasciano una **segnalazione** con l'operazione da fare.
- **Allineamento dei siti TPS** (Trasys, IperNatura, Fotovoltaico Pro, i futuri): lo chiedono al master editor con una segnalazione; il master editor porta la modifica prima nel master, poi la propaga al sito.
- Muse continua a usare i suoi canali applicativi (API delle bozze, API analytics, newsletter): sono dati dei siti, non modifiche del repository.

## Come si lascia una segnalazione
GitHub → repository `upakk` → **Issues → New issue → Segnalazione**. Il modulo chiede chi segnala, sito, tipo di operazione, cosa fare, perché, urgenza e un'eventuale proposta tecnica in testo. Niente segreti né dati personali: le Issue sono pubbliche.

Il master editor legge le segnalazioni aperte all'inizio di ogni intervento, le esegue con una PR che le cita (`Risolve #N`) o le chiude spiegando perché.

## Le protezioni
1. **Controllo "Master editor"** (`.github/workflows/master-editor.yml`): una PR verso `main` con commit non firmati dal master editor (autore Claude o riga `Co-Authored-By: Claude …` / `Claude-Session:`) non passa.
2. **Regola di `main`** (ruleset "Master editor"): su `main` si entra solo con PR e con il controllo verde; niente push forzati né cancellazioni. Fanno eccezione i workflow del repository (GitHub Actions), che scrivono il registro dei contenuti e le pubblicazioni.

**Limite onesto:** il controllo guarda l'autore dei commit, che chi ha accesso in scrittura può falsificare. La protezione vera è togliere l'accesso in scrittura agli altri provider: in GitHub → Settings → Applications / Integrations (e Developer settings → Personal access tokens), lasciare l'accesso al repository `upakk` solo all'app di Claude e al titolare; agli altri provider basta poter aprire Issue (repository pubblico).

## Per il titolare
- In emergenza le modifiche manuali si fanno dagli editor del pannello, non nel repository (vedi `PUBBLICAZIONI.md`).
- Per sospendere la regola: Settings → Rules → Rulesets → "Master editor" → Disabled.
