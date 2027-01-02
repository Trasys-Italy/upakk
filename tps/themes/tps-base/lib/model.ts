// Modelli di pagina per il generatore del TPS Core (fase 2 dell'editor: "Astro disegna, il Core riempie").
// In "modo modello" le viste ricevono dati finti fatti di segnaposto e segnano le zone che il Core riempie;
// il resto del markup (grafica, stili, script) resta quello di Astro. Spec: docs/tps/EDITOR-FASE2.md.
//
//   __tps_nome__                  segnaposto di un valore: il Core lo sostituisce con l'escape giusto per il punto in cui si trova
//                                 (testo HTML, valore di attributo, stringa JSON-LD, indirizzo)
//   <!--tps:zona-->…<!--tps:/zona-->   zona: il Core sostituisce tutto il contenuto (testo Markdown, blocchi, foto, script)
//   <!--tps:fragment nome-->…<!--tps:/fragment-->  frammento del catalogo (foto, video, blocchi), scelto e riempito dal Core

/** I modelli si costruiscono solo con TPS_MODELS=1 (pubblicazione): le build normali non cambiano. */
export const modelsEnabled = () => process.env.TPS_MODELS === '1';

export const T = (name: string) => `__tps_${name}__`;
export const open = (zone: string) => `<!--tps:${zone}-->`;
export const close = (zone: string) => `<!--tps:/${zone}-->`;

/** Data finta: toISOString() e dateIn() danno segnaposto (il Core formatta le date come Intl). */
export function modelDate(name: string): Date {
  return { __tps: name, toISOString: () => T(`${name}_iso`), valueOf: () => 0, getTime: () => 0 } as unknown as Date;
}
export const isModelDate = (d: unknown): d is { __tps: string } => !!d && typeof d === 'object' && typeof (d as any).__tps === 'string';

/**
 * Articoli d'esempio per gli elenchi del progetto (blog, home) in modo modello: uno per frammento, che il Core ripete nella
 * zona "posts". `frag` è il nome del frammento; con cover la vista mostra la card con e senza copertina (coverOf).
 */
export function modelPosts(view: 'blog' | 'home', drafts: boolean[] = [false, true]): any[] {
  return drafts.flatMap((draft) => [false, true].map((cover) => ({
    frag: `${view}:item:draft-${draft ? 1 : 0}:cover-${cover ? 1 : 0}`, draft,
    id: T('post_slug'), lang: T('post_lang'), title: T('post_title'), description: T('post_description'), author: T('post_author'),
    published: modelDate('post_published'), cover: cover ? { src: T('post_cover_src'), alt: T('post_cover_alt') } : null
  })));
}
export const fragOpen = (name: string) => `<!--tps:fragment ${name}-->`;
export const fragClose = '<!--tps:/fragment-->';

/** Forme della foto nel catalogo dei frammenti (lib/photos.ts riconosce gli id "__tps_photo_<forma>__"). */
// "-ss": con varianti WebP (<picture>); "-ss-avif": AVIF + WebP. Senza dimensioni (own-nodim) niente varianti.
const SRCSET_FORMS = ['own', 'wiki', 'wiki-nourl', 'wiki-nolic'].flatMap((f) => [`${f}-ss`, `${f}-ss-avif`]);
export const PHOTO_FORMS = ['own', 'own-nodim', 'wiki', 'wiki-nourl', 'wiki-nolic', 'missing', ...SRCSET_FORMS] as const;
export const photoModelId = (form: string) => `__tps_photo_${form}__`;
