// Percorsi dei modelli per il generatore del TPS Core (fase 2, docs/tps/EDITOR-FASE2.md).
// Si aggiungono ai percorsi della rotta del PROGETTO (src/pages/[...path].astro): così i modelli hanno gli stessi stili delle
// pagine vere (Astro include gli stili di tutti i componenti importati dalla rotta). Vuoto senza TPS_MODELS=1.
//   for (const m of modelPaths()) out.push(m);      // in getStaticPaths
//   {view === 'tps-model' && <Model {...Astro.props} />}
// Un progetto con un elenco del blog o una home propri li passa al modello: <Model {...Astro.props} Blog={Blog} Home={Home} />.
import { i18n } from '@project/i18n/config';
import config from '@project/tps.config';
import { modelsEnabled } from '../lib/model';

export function modelPaths(): { params: { path: string }; props: Record<string, any> }[] {
  if (!modelsEnabled()) return [];
  const { LANGS, DEFAULT_LANG } = i18n as any;
  const out: { params: { path: string }; props: Record<string, any> }[] = [];
  const add = (model: string, props: Record<string, any>) => out.push({ params: { path: `_tps/modelli/${model}` }, props: { view: 'tps-model', ...props } });
  // insiemi di lingue di una pagina libera: contengono sempre la lingua principale e la lingua della pagina
  const subsets = (lang: string) => {
    const others = (LANGS as string[]).filter((l) => l !== DEFAULT_LANG && l !== lang);
    const res: string[][] = [];
    for (let m = 0; m < 1 << others.length; m++) res.push((LANGS as string[]).filter((l) => l === DEFAULT_LANG || l === lang || others.some((o, i) => o === l && m & (1 << i))));
    return res;
  };
  // Varianti solo dove cambia il markup fuori dalle zone: foto in testata, script del video, avviso di traduzione automatica,
  // robots (bozza/noindex), lingue presenti (hreflang e selettore della lingua).
  for (const lang of LANGS as string[]) {
    for (const photo of [0, 1]) for (const video of [0, 1]) for (const machine of lang === DEFAULT_LANG ? [0] : [0, 1]) for (const noindex of [0, 1])
      for (const langs of subsets(lang)) add(`page/${lang}/foto-${photo}.video-${video}.auto-${machine}.noindex-${noindex}.lingue-${langs.join('+')}`, { kind: 'page', lang, photo, video, machine, noindex, langs });
    for (const shown of lang === DEFAULT_LANG ? [DEFAULT_LANG] : [DEFAULT_LANG, lang]) for (const machine of shown !== DEFAULT_LANG ? [0, 1] : [0])
      for (const video of [0, 1]) for (const noindex of [0, 1]) add(`post/${lang}/mostra-${shown}.video-${video}.auto-${machine}.noindex-${noindex}`, { kind: 'post', lang, shown, video, machine, noindex });
    // elenco del blog: vuoto o con i racconti (zona "posts", frammenti blog:item:draft-0/1)
    for (const empty of [0, 1]) add(`blog/${lang}/vuoto-${empty}`, { kind: 'blog', lang, empty });
    // home con gli ultimi articoli: solo se il progetto dichiara blog.homePosts
    if (config.blog?.homePosts) for (const empty of [0, 1]) add(`home/${lang}/vuoto-${empty}`, { kind: 'home', lang, empty });
    add(`frammenti/${lang}`, { kind: 'fragments', lang });
  }
  return out;
}
