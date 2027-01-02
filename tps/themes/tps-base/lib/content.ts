// Racconti (collezione "blog") nella lingua richiesta: il sorgente è la lingua principale; senza traduzione si mostra l'originale.
import { getCollection, type CollectionEntry } from 'astro:content';
import config from '@project/tps.config';
import { i18n } from '@project/i18n/config';

type Tr = CollectionEntry<'translations'>;

export interface PostView {
  id: string; lang: string; title: string; description: string; published: Date; updated?: Date; draft: boolean; author: string;
  entry: CollectionEntry<'blog'> | Tr; machine: boolean;
  /** Blocchi (foto, video, testo) della lingua mostrata, altrimenti dell'originale; script sempre dell'originale. */
  blocks: any[]; scripts: any[];
}

/** Pagina libera (collezione "pages") nella lingua richiesta. */
export interface PageView {
  id: string; lang: string; title: string; description: string; h1: string; published: Date; updated?: Date; draft: boolean; noindex: boolean;
  photo?: string; blocks: any[]; scripts: any[]; entry: any; machine: boolean;
  /** Lingue in cui la pagina esiste (originale + traduzioni): solo queste vengono pubblicate. */
  langs: string[];
}

/** Traduzione di un contenuto: chiave "<collezione>/<lingua>/<id sorgente>". */
export async function translationsByKey() {
  const all = await getCollection('translations');
  return new Map(all.map((t) => [`${t.data.kind}/${t.data.lang}/${t.data.source}`, t]));
}

export async function postsFor(lang: string): Promise<PostView[]> {
  const tr = await translationsByKey();
  return (await getCollection('blog', ({ data }) => config.env !== 'production' || !data.draft))
    .sort((a, b) => b.data.published.valueOf() - a.data.published.valueOf() || (a.id < b.id ? -1 : 1)) // stessa data: ordine di indirizzo, come il Core
    .map((p) => {
      const t = lang === i18n.DEFAULT_LANG ? undefined : tr.get(`blog/${lang}/${p.id}`);
      return {
        id: p.id, lang: t ? lang : i18n.DEFAULT_LANG, title: t?.data.title ?? p.data.title, description: t?.data.description ?? p.data.description,
        published: p.data.published, updated: p.data.updated, draft: p.data.draft, author: p.data.author,
        entry: t ?? p, machine: !!t && !t.data.reviewed,
        blocks: (t?.data as any)?.blocks ?? (p.data as any).blocks ?? [], scripts: (p.data as any).scripts ?? []
      };
    });
}

/**
 * Copertina di un articolo nelle card: prima immagine del testo, altrimenti quella indicata dal progetto (blog.covers).
 * La stessa regola la applica il Core quando riscrive gli elenchi (TpsPageGenerator::cover).
 */
export function coverOf(p: PostView & { cover?: { src: string; alt: string } | null }): { src: string; alt: string } | null {
  if (p.cover !== undefined) return p.cover; // modo modello (lib/model.ts)
  const m = String((p.entry as any)?.body ?? '').match(/!\[([^\]]*)\]\(([^)\s]+)\)/);
  return m ? { src: m[2], alt: m[1] || p.title } : config.blog?.covers?.[p.id] ?? null;
}

/** Pagine libere: in produzione solo le pubblicate. Senza traduzione nella lingua si mostra l'originale. */
export async function pagesFor(lang: string): Promise<PageView[]> {
  const tr = await translationsByKey();
  const all = (await getCollection('pages' as any, ({ data }: any) => config.env !== 'production' || !data.draft).catch(() => [])) as any[];
  return all.sort((a, b) => (a.id < b.id ? -1 : 1)).map((p) => {
    const t: any = lang === i18n.DEFAULT_LANG ? undefined : tr.get(`pages/${lang}/${p.id}`);
    const langs = (i18n.LANGS as string[]).filter((l) => l === i18n.DEFAULT_LANG || tr.has(`pages/${l}/${p.id}`));
    return {
      id: p.id, lang: t ? lang : i18n.DEFAULT_LANG, title: t?.data.title ?? p.data.title, description: t?.data.description ?? p.data.description,
      h1: t?.data.h1 ?? (t ? t.data.title : p.data.h1 ?? p.data.title), published: p.data.published, updated: p.data.updated, draft: p.data.draft,
      noindex: !!p.data.noindex, photo: p.data.photo, blocks: t?.data.blocks ?? p.data.blocks ?? [], scripts: p.data.scripts ?? [],
      entry: t ?? p, machine: !!t && !t.data.reviewed, langs
    };
  });
}
