// Dati dei modelli per il generatore del TPS Core (fase 2): indirizzi per tipo e lingua, formato delle date, foto del sito.
// /_tps/modelli/index.json, solo con TPS_MODELS=1 (lib/model.ts).
import type { APIRoute } from 'astro';
import config from '@project/tps.config';
import { i18n } from '@project/i18n/config';
import { allPhotos } from '../lib/photos';
import { modelsEnabled, T } from '../lib/model';

export const GET: APIRoute = ({ site }) => {
  const { LANGS, DEFAULT_LANG, href, intl } = i18n as any;
  const route = (key: string) => Object.fromEntries((LANGS as string[]).map((l) => [l, href(l, key, T('slug'))]));
  // data lunga come Intl (dateStyle: long) per ogni mese: il Core sostituisce giorno e anno nel modello
  const months = Object.fromEntries((LANGS as string[]).map((l) => [l, Array.from({ length: 12 }, (_, m) =>
    new Intl.DateTimeFormat(intl(l), { dateStyle: 'long', timeZone: 'UTC' }).format(new Date(Date.UTC(2031, m, 27))).replace('27', '{d}').replace('2031', '{y}'))]));
  const body = modelsEnabled() ? {
    format: 'tps-models', version: 1, site: new URL('/', site).href, env: config.env, langs: LANGS, defaultLang: DEFAULT_LANG,
    mediaOrigin: process.env.PUBLIC_MEDIA_ORIGIN ?? '',
    intl: Object.fromEntries((LANGS as string[]).map((l) => [l, intl(l)])),
    routes: { page: route('page'), post: route('post'), blog: Object.fromEntries((LANGS as string[]).map((l) => [l, href(l, 'blog')])),
      ...(config.blog?.homePosts ? { home: Object.fromEntries((LANGS as string[]).map((l) => [l, href(l, 'home')])) } : {}) },
    homePosts: config.blog?.homePosts ?? 0, covers: config.blog?.covers ?? {},
    months,
    photos: Object.fromEntries(allPhotos().map((p) => [p.id, p]))
  } : {};
  return new Response(JSON.stringify(body), { headers: { 'Content-Type': 'application/json; charset=utf-8' } });
};
