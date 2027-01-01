// Prova "HTML identico" del generatore di pagine del TPS Core (fase 2 dell'editor, docs/tps/EDITOR-FASE2.md).
// Sul progetto di partenza del tema: contenuti di prova ricchi (foto proprie e Wikimedia, gallerie, video, traduzioni
// rivista/automatica, bozze, noindex, script, caratteri speciali) → build di Astro con i modelli (TPS_MODELS=1) →
// il Core rigenera ogni Pagina e Post → confronto byte per byte (tests/e2e/pages-identity.php).
//   node tests/e2e/pages-identity.mjs
import { readFileSync, writeFileSync, mkdirSync, mkdtempSync, copyFileSync, existsSync, rmSync, readdirSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const root = process.cwd();
const starter = join(root, 'tps/themes/tps-starter');
const work = mkdtempSync(join(tmpdir(), 'tps-pages-'));
const H = 'a'.repeat(64);
const canonical = (v) => Array.isArray(v) ? `[${v.map(canonical).join(',')}]` : v && typeof v === 'object' ? `{${Object.keys(v).sort().map((k) => `${JSON.stringify(k)}:${canonical(v[k])}`).join(',')}}` : JSON.stringify(v);

const body = `Un testo con **grassetto**, *corsivo*, un [collegamento](https://www.example.com/) e l'apostrofo.

## Un sottotitolo

- primo punto
- secondo punto

| Colonna | Valore |
|---|---|
| a | 1 |`;
const allBlocks = [
  { type: 'text', md: 'Un blocco di **testo** dopo il corpo.' },
  { type: 'photo', photo: 'foto-mia', caption: 'La nostra foto & la didascalia', wide: true },
  { type: 'photo', photo: 'mare' },
  { type: 'gallery', photos: ['borgo', 'senza-dim', 'castello', 'inesistente', 'solo-webp', 'mare'], caption: 'Una galleria' },
  { type: 'photo', photo: 'con-varianti', caption: 'Varianti AVIF e WebP', wide: true },
  { type: 'youtube', id: 'aqz-KE-bpKQ', title: 'Video "di prova"', caption: 'Si carica al clic.', start: 30 },
  { type: 'vimeo', id: '76979871', title: 'Il frantoio' },
  { type: 'video', src: '/media/2026/12/clip.mp4', title: 'La raccolta', caption: 'Clip nostra', poster: 'foto-mia' },
  { type: 'video', src: 'https://cdn.example.com/v.webm', title: 'Senza copertina' }
];
const pages = [
  { id: 'chi-siamo-prova', data: { title: 'Chi siamo, prova completa', description: 'Pagina con tutto: foto, blocchi, video, script.', h1: 'Chi siamo davvero', published: '2026-12-03', updated: '2026-12-04', draft: false, photo: 'mare', blocks: allBlocks,
    scripts: [{ kind: 'src', src: 'https://widget.example.com/w.js', placement: 'head', async: true }, { kind: 'inline', code: 'console.log("ciao")', placement: 'body', module: true }] }, body },
  { id: 'solo-italiano', data: { title: 'Città & "mare" <prova> \'apici\'', description: 'Descrizione con & e "virgolette"', published: '2026-11-01', draft: false, noindex: true }, body: 'Solo testo.' },
  { id: 'traduzione-automatica', data: { title: 'Tradotta in automatico', description: 'Foto mancante e solo video.', published: '2026-10-15', draft: false, photo: 'inesistente', blocks: [allBlocks[5]] }, body: 'Testo originale.' },
  { id: 'bozza-pagina', data: { title: 'Bozza', description: 'Non deve uscire', published: '2026-12-01', draft: true }, body: 'Bozza.' },
  { id: 'con-varianti', data: { title: 'Con varianti responsive', description: 'Foto in testata con AVIF e WebP create sul server.', published: '2026-12-05', draft: false, photo: 'con-varianti', blocks: [allBlocks[3]] }, body: 'Foto leggere.' },
  { id: 'foto-propria', data: { title: 'Con foto propria', description: 'Foto senza dimensioni in testata.', published: '2026-09-09', draft: false, photo: 'senza-dim', blocks: [allBlocks[0], allBlocks[2]] }, body: '' }
];
const blog = [
  { id: 'racconto-tradotto', data: { title: 'Un racconto tradotto', description: 'Con traduzione rivista e una foto nei blocchi.', published: '2026-12-02', author: 'Redazione', draft: false, blocks: [allBlocks[1]] }, body },
  { id: 'solo-originale', data: { title: 'Solo originale', description: 'In inglese mostra l\'originale.', published: '2026-01-31T10:30:00.000Z', updated: '2026-02-01', author: 'Anna', draft: false, blocks: [allBlocks[4], allBlocks[6]] }, body: 'Testo -- con trattino e "virgolette".' },
  { id: 'bozza-racconto', data: { title: 'Bozza', description: 'Non deve uscire', published: '2026-12-01', author: 'X', draft: true }, body: 'Bozza.' },
  { id: 'automatico', data: { title: 'Tradotto in automatico', description: 'Traduzione non rivista.', published: '2026-08-08', author: 'Redazione', draft: false }, body: 'Ciao.' }
];
const tr = (kind, source, data, b, reviewed = true) => ({ id: `${kind}/en/${source}`, data: { kind, lang: 'en', source, source_hash: H, machine: !reviewed, reviewed, ...data }, body: b });
const translations = [
  tr('pages', 'chi-siamo-prova', { title: 'About us, full test', description: 'Page with everything.', h1: 'Who we really are', blocks: allBlocks.slice(0, 5) }, 'An English **text**.'),
  tr('pages', 'traduzione-automatica', { title: 'Machine translated', description: 'Missing photo and video.' }, 'Machine text.', false),
  tr('blog', 'racconto-tradotto', { title: 'A translated story', description: 'Reviewed translation.' }, 'English story with a [link](/en/blog/).'),
  tr('blog', 'automatico', { title: 'Machine translated story', description: 'Not reviewed.' }, 'Hello.', false)
];
const collections = { blog: blog.sort((a, b) => a.id.localeCompare(b.id)), pages: pages.sort((a, b) => a.id.localeCompare(b.id)), translations };
const exp = { format: 'tps-content-export', version: 1, source: 'tps-content-editor', collections, checksum: createHash('sha256').update(canonical(collections)).digest('hex'),
  media: [{ id: 'foto-mia', kind: 'image', src: '/media/2026/12/foto-mia.jpg', alt: 'La nostra foto', width: 1200, height: 800, author: '', license: '' },
          { id: 'senza-dim', kind: 'image', src: '/media/2026/12/senza-dim.webp', alt: 'Foto senza dimensioni', author: '', license: '' },
          // varianti responsive create sul server dal plugin images.variants (il Core le riscopre dai file: tests/e2e/pages-identity.php)
          { id: 'con-varianti', kind: 'image', src: '/media/2026/12/con-varianti-a1b2c3.jpg', alt: 'Foto con varianti', width: 1600, height: 1067, author: '', license: '',
            srcset: [480, 800, 1200].map((w) => ({ w, src: `/media/2026/12/con-varianti-a1b2c3-${w}.webp` })), avif: [480, 800, 1200].map((w) => ({ w, src: `/media/2026/12/con-varianti-a1b2c3-${w}.avif` })) },
          { id: 'solo-webp', kind: 'image', src: '/media/2026/12/solo-webp-d4e5f6.png', alt: 'Solo WebP', width: 900, height: 600, author: '', license: '',
            srcset: [480, 800].map((w) => ({ w, src: `/media/2026/12/solo-webp-d4e5f6-${w}.webp` })) }] };
const exportFile = join(work, 'export.json');
writeFileSync(exportFile, JSON.stringify(exp));

// foto "Wikimedia" di prova nel progetto di partenza (ripristinato alla fine)
const manifestFile = join(starter, 'src/data/foto.json');
const creditsFile = join(starter, 'src/data/foto-credits.json');
const manifest = readFileSync(manifestFile, 'utf8');
const fotoDir = join(starter, 'public/foto');
const hadFoto = existsSync(fotoDir);
try {
  writeFileSync(manifestFile, JSON.stringify({ photos: { mare: { file: 'a.jpg', alt: 'Il mare & le barche' }, borgo: { file: 'b.jpg', alt: 'Il borgo' }, castello: { file: 'c.jpg', alt: 'Il castello' } } }));
  writeFileSync(creditsFile, JSON.stringify({
    mare: { src: '/foto/mare.jpg', width: 1600, height: 1067, author: 'Mario Rossi', license: 'CC BY-SA 4.0', licenseUrl: 'https://creativecommons.org/licenses/by-sa/4.0/', source: 'https://commons.wikimedia.org/wiki/File:a.jpg',
      srcset: [480, 800, 1200].map((w) => ({ w, src: `/foto/mare-${w}.webp` })) },
    borgo: { src: '/foto/borgo.jpg', width: 1200, height: 800, author: 'Lucia & Co', license: 'Pubblico dominio', source: 'https://commons.wikimedia.org/wiki/File:b.jpg' },
    castello: { src: '/foto/castello.jpg', width: 900, height: 600, author: 'Ignoto', source: 'https://commons.wikimedia.org/wiki/File:c.jpg' } }));
  mkdirSync(fotoDir, { recursive: true });
  for (const f of ['mare', 'borgo', 'castello']) writeFileSync(join(fotoDir, `${f}.jpg`), 'x');
  rmSync(join(starter, 'dist'), { recursive: true, force: true });
  execFileSync('npx', ['astro', 'build'], { cwd: starter, stdio: 'pipe', env: { ...process.env, TPS_MODELS: '1', TPS_CONTENT_SOURCE: 'export', TPS_CONTENT_EXPORT: exportFile, PUBLIC_DEPLOY_ENV: 'production', PUBLIC_SITE_URL: 'https://www.example.com' } });
  mkdirSync(join(work, 'schemas'));
  for (const f of readdirSync(join(starter, '.astro/collections'))) copyFileSync(join(starter, '.astro/collections', f), join(work, 'schemas', f));
  writeFileSync(join(work, 'schemas/types.json'), JSON.stringify({ types: ['blog', 'pages'], languages: { source: 'it', targets: ['en'] } }));
  const out = execFileSync('php', ['tests/e2e/pages-identity.php', work, join(starter, 'dist'), exportFile], { cwd: root, encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'] });
  process.stdout.write(out);
} finally {
  writeFileSync(manifestFile, manifest);
  rmSync(creditsFile, { force: true });
  if (!hadFoto) rmSync(fotoDir, { recursive: true, force: true }); else for (const f of ['mare', 'borgo', 'castello']) rmSync(join(fotoDir, `${f}.jpg`), { force: true });
  rmSync(work, { recursive: true, force: true });
}
