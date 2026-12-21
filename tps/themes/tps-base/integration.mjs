// Integrazione Astro del tema TPS: collega il tema al progetto.
// "@project/..." punta alla cartella src/ del progetto: il tema legge da lì configurazione (tps.config.ts), testi e dati.
// Uso in astro.config.mjs:  import tpsTheme from '@edomea/tps-theme/integration';  integrations: [tpsTheme()]
import { fileURLToPath } from 'node:url';
import { generateFavicons } from './lib/favicon.mjs';

export default function tpsTheme() {
  let faviconRoot;
  return {
    name: '@edomea/tps-theme',
    hooks: {
      'astro:config:setup': ({ config, updateConfig, injectRoute }) => {
        updateConfig({ vite: { resolve: { alias: { '@project': fileURLToPath(new URL('./src', config.root)) } } } });
        // Dati dei modelli per il generatore del TPS Core (fase 2): solo nelle build di pubblicazione (TPS_MODELS=1).
        // I modelli stessi escono dalla rotta del progetto (models/paths.ts), per avere gli stessi stili delle pagine.
        faviconRoot = fileURLToPath(config.root);
        if (process.env.TPS_MODELS === '1') {
          injectRoute({ pattern: '/_tps/modelli/index.json', entrypoint: new URL('./models/index.json.ts', import.meta.url) });
        }
      },
      // Favicon conformi a Google generate dal master SVG (vedi lib/favicon.mjs).
      'astro:build:done': async ({ dir, logger }) => {
        if (faviconRoot) await generateFavicons(faviconRoot, fileURLToPath(dir), logger);
      }
    }
  };
}
