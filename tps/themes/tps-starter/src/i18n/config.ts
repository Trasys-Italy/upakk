// Lingue e indirizzi del sito. La lingua principale non ha prefisso; le altre usano /xx/.
// Per aggiungere una lingua: una voce in `locales`, i suoi segmenti, il dizionario in locales/<xx>.json.
import { createI18n } from '@edomea/tps-theme/i18n';
import it from './locales/it.json';
import en from './locales/en.json';

export type Lang = 'it' | 'en';
// Pagine richieste dal tema: home, blog, post, newsletter, privacy, credits; page = pagine libere del Content Editor (/<slug>/).
export type RouteKey = 'home' | 'blog' | 'post' | 'newsletter' | 'privacy' | 'credits' | 'page' | 'search';

export const i18n = createI18n<Lang, RouteKey, typeof it>({
  defaultLang: 'it',
  locales: { it: { label: 'Italiano', intl: 'it-IT' }, en: { label: 'English', intl: 'en-GB' } },
  segments: {
    it: { home: '', page: ':p', blog: 'blog', post: 'blog/:p', newsletter: 'newsletter', privacy: 'privacy', credits: 'crediti-foto', search: 'cerca' },
    en: { home: '', page: ':p', blog: 'blog', post: 'blog/:p', newsletter: 'newsletter', privacy: 'privacy', credits: 'photo-credits', search: 'search' }
  },
  dictionaries: { it, en }
});
export const { LANGS, DEFAULT_LANG, href, routePath, alternates, dict, fmt } = i18n;
