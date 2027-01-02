/**
 * Configurazione del tema TPS. Ogni progetto la scrive in src/tps.config.ts (export default defineTheme({...})).
 * Contiene solo dati del progetto: identità, marchio, menu, piè di pagina. Nessuna logica di pagina.
 */
export interface ThemeLink { href: string; label: string; /** testo piccolo dopo l'etichetta, es. "(in arrivo)" */ note?: string }

export interface ThemeConfig<L extends string = string> {
  /** production = indicizzabile; ogni altro ambiente è noindex e mostra la fascia "ambiente di prova". */
  env: 'production' | 'staging';
  site: {
    name: string; owner: string; ownerAddress: string; vat?: string; email: string; origin?: string;
    developer: { name: string; url: string };
    social: { instagram?: string; facebook?: string; tiktok?: string };
  };
  brand: {
    /** Logo in public/ (SVG consigliato), con misure nell'intestazione e nel piè di pagina. */
    logo: string; logoHeader: { width: number; height: number }; logoFooter: { width: number; height: number };
    /** Immagine di condivisione predefinita (1200×630) e colore della barra del browser. */
    ogImage: string; themeColor: string;
    /** Immagine mostrata quando una foto non è disponibile. */
    photoFallback: string;
  };
  /** Voci del menu principale: [indirizzo, etichetta]. */
  nav(lang: L): Promise<[string, string][]> | [string, string][];
  /** Link WhatsApp nel menu (null = nessun pulsante). */
  whatsapp?(lang: L): string | null;
  /** Link del piè di pagina a gruppi (es. contenuti, negozio, note legali); i gruppi vuoti sono ignorati.
   *  Il pulsante "preferenze cookie" lo aggiunge il tema in fondo. */
  footerLinks(lang: L): ThemeLink[][];
  /** Script dell'avviso cookie/informativa in public/. */
  cookieScript: string;
  /**
   * Blog. homePosts: quanti articoli mostra la home; se indicato, la vista della home ha il modo modello e il Core la riscrive
   * a ogni articolo pubblicato (docs/tps/EDITOR-FASE2.md). covers: copertine degli articoli senza un'immagine nel testo.
   */
  blog?: { homePosts?: number; covers?: Record<string, { src: string; alt: string }> };
}

export const defineTheme = <L extends string>(c: ThemeConfig<L>) => c;
