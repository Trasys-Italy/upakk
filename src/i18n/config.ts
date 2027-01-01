// Lingue, rotte localizzate e dizionari di uPakk. Il motore è nel tema TPS (@edomea/tps-theme/i18n): qui solo i dati.
// Italiano = lingua sorgente, senza prefisso; le altre con /xx/.
import { createI18n } from '@edomea/tps-theme/i18n';
import locales from '../../backend/commerce/locales.json';
import it from './locales/it.json';
import en from './locales/en.json';
import es from './locales/es.json';
import fr from './locales/fr.json';
import pl from './locales/pl.json';

export type Lang = 'it' | 'en' | 'es' | 'fr' | 'pl';
/** Chiavi di pagina → segmenti URL per lingua. ":param" resta uguale in tutte le lingue (id pacco, slug). */
export type RouteKey = 'home' | 'recipes' | 'recipe' | 'pantry' | 'ingredient' | 'project' | 'credits' | 'calabria' | 'article' | 'newsletter' | 'shop' | 'packs' | 'pack' | 'how' | 'pickup' | 'blog' | 'post' | 'campaigns' | 'campaign' | 'privacy' | 'terms' | 'thanks' | 'cancelled' | 'page' | 'search' | 'section' | 'shopProduct' | 'shopBox' | 'shopFamily';
const segments: Record<Lang, Record<Exclude<RouteKey, 'thanks' | 'cancelled'>, string>> = {
  it: { home: '', search: 'cerca', page: ':p', calabria: 'calabria', section: 'calabria/:p', article: 'calabria/:p', newsletter: 'newsletter', recipes: 'ricette', recipe: 'ricette/:p', pantry: 'dispensa', ingredient: 'dispensa/:p', project: 'il-progetto', credits: 'crediti-foto', shop: 'shop', packs: 'pacchi', pack: 'pacchi/:p', how: 'come-funziona', pickup: 'punti-di-ritiro', blog: 'blog', post: 'blog/:p', campaigns: 'campagne', campaign: 'campagne/:p', privacy: 'privacy', terms: 'condizioni', shopProduct: 'shop/prodotti/:p', shopBox: 'shop/box/:p', shopFamily: 'shop/ingredienti/:p' },
  en: { home: '', search: 'search', page: ':p', calabria: 'calabria', section: 'calabria/:p', article: 'calabria/:p', newsletter: 'newsletter', recipes: 'recipes', recipe: 'recipes/:p', pantry: 'pantry', ingredient: 'pantry/:p', project: 'the-project', credits: 'photo-credits', shop: 'shop', packs: 'packs', pack: 'packs/:p', how: 'how-it-works', pickup: 'pickup-points', blog: 'blog', post: 'blog/:p', campaigns: 'campaigns', campaign: 'campaigns/:p', privacy: 'privacy', terms: 'terms', shopProduct: 'shop/products/:p', shopBox: 'shop/box/:p', shopFamily: 'shop/ingredients/:p' },
  es: { home: '', search: 'buscar', page: ':p', calabria: 'calabria', section: 'calabria/:p', article: 'calabria/:p', newsletter: 'boletin', recipes: 'recetas', recipe: 'recetas/:p', pantry: 'despensa', ingredient: 'despensa/:p', project: 'el-proyecto', credits: 'creditos-fotos', shop: 'tienda', packs: 'paquetes', pack: 'paquetes/:p', how: 'como-funciona', pickup: 'puntos-de-recogida', blog: 'blog', post: 'blog/:p', campaigns: 'campanas', campaign: 'campanas/:p', privacy: 'privacidad', terms: 'condiciones', shopProduct: 'tienda/productos/:p', shopBox: 'tienda/caja/:p', shopFamily: 'tienda/ingredientes/:p' },
  fr: { home: '', search: 'recherche', page: ':p', calabria: 'calabre', section: 'calabre/:p', article: 'calabre/:p', newsletter: 'lettre', recipes: 'recettes', recipe: 'recettes/:p', pantry: 'garde-manger', ingredient: 'garde-manger/:p', project: 'le-projet', credits: 'credits-photos', shop: 'boutique', packs: 'colis', pack: 'colis/:p', how: 'comment-ca-marche', pickup: 'points-de-retrait', blog: 'blog', post: 'blog/:p', campaigns: 'campagnes', campaign: 'campagnes/:p', privacy: 'confidentialite', terms: 'conditions', shopProduct: 'boutique/produits/:p', shopBox: 'boutique/box/:p', shopFamily: 'boutique/ingredients/:p' },
  pl: { home: '', search: 'szukaj', page: ':p', calabria: 'kalabria', section: 'kalabria/:p', article: 'kalabria/:p', newsletter: 'newsletter', recipes: 'przepisy', recipe: 'przepisy/:p', pantry: 'spizarnia', ingredient: 'spizarnia/:p', project: 'projekt', credits: 'zdjecia', shop: 'sklep', packs: 'paczki', pack: 'paczki/:p', how: 'jak-to-dziala', pickup: 'punkty-odbioru', blog: 'blog', post: 'blog/:p', campaigns: 'kampanie', campaign: 'kampanie/:p', privacy: 'prywatnosc', terms: 'regulamin', shopProduct: 'sklep/produkty/:p', shopBox: 'sklep/box/:p', shopFamily: 'sklep/skladniki/:p' }
};

type Info = { label: string; paypal: string; intl: string; thanks: string; cancelled: string; enabled?: boolean };
const i18n = createI18n<Lang, RouteKey, typeof it>({
  defaultLang: locales.default as Lang,
  locales: locales.locales as Record<Lang, Info>,
  segments,
  dictionaries: { it, en, es, fr, pl } as Record<Lang, typeof it>,
  // Pagine di esito ordine: indirizzi fissi in locales.json (usati anche dal backend per PayPal).
  external: (lang, key) => (key === 'thanks' || key === 'cancelled' ? (locales.locales as Record<Lang, Info>)[lang][key] : undefined)
});
/** Lingue pubblicate (enabled in locales.json). Le altre restano nei dizionari ma non generano pagine. */
export const { LANGS, DEFAULT_LANG, setLocalSlugs, localSlug, href, routePath, alternates, dict, fmt, isMachine, intl, euroIn, countryName, listIn, dateIn, ogLocale, langFromPath } = i18n;
export const localeInfo = i18n.localeInfo as Record<Lang, Info>;
export { i18n };

/** Testi del pacco nella lingua (il catalogo italiano resta l'unica fonte di prezzi e disponibilità). */
export interface PackText { name: string; short: string; items_label: string; serves: string; contents: string[] }
export function packText(lang: Lang, pack: PackText & { id: string }): PackText {
  const base = { name: pack.name, short: pack.short, items_label: pack.items_label, serves: pack.serves, contents: pack.contents };
  if (lang === DEFAULT_LANG) return base;
  const t = (({ it, en, es, fr, pl } as Record<Lang, any>)[lang]).catalog?.[pack.id] ?? {};
  return {
    name: t.name || base.name, short: t.short || base.short, items_label: t.items_label || base.items_label, serves: t.serves || base.serves,
    contents: Array.isArray(t.contents) && t.contents.length === base.contents.length ? t.contents : base.contents
  };
}

