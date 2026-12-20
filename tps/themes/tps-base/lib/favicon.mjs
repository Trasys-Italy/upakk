// Generazione favicon dal master public/favicon.svg, a fine build.
// Google richiede una favicon quadrata >48x48 dichiarata con rel="icon" (SVG non supportata):
// qui produciamo favicon.ico multi-dimensione (16/32/48), favicon-96.png, favicon-32.png e
// apple-touch-icon.png (180), così i file binari non vanno versionati né rigenerati a mano.
// sharp arriva con Astro; se manca, la build continua con i file già in public/ e avvisa.
import { readFile, writeFile } from 'node:fs/promises';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

function icoFromPngs(pngs) {
  const header = Buffer.alloc(6);
  header.writeUInt16LE(0, 0); header.writeUInt16LE(1, 2); header.writeUInt16LE(pngs.length, 4);
  let offset = 6 + pngs.length * 16;
  const entries = pngs.map(({ size, data }) => {
    const e = Buffer.alloc(16);
    e[0] = size >= 256 ? 0 : size; e[1] = e[0];
    e.writeUInt16LE(1, 4); e.writeUInt16LE(32, 6);
    e.writeUInt32LE(data.length, 8); e.writeUInt32LE(offset, 12);
    offset += data.length;
    return e;
  });
  return Buffer.concat([header, ...entries, ...pngs.map((p) => p.data)]);
}

export async function generateFavicons(rootDir, outDir, logger) {
  let sharp;
  try { sharp = (await import('sharp')).default; }
  catch { logger?.warn('sharp non disponibile: favicon non rigenerate, restano quelle in public/'); return false; }
  const svg = await readFile(join(rootDir, 'public/favicon.svg'));
  const png = (size) => sharp(svg, { density: 384 }).resize(size, size).png().toBuffer();
  const [p16, p32, p48, p96, p180] = await Promise.all([16, 32, 48, 96, 180].map(png));
  await Promise.all([
    writeFile(join(outDir, 'favicon.ico'), icoFromPngs([{ size: 16, data: p16 }, { size: 32, data: p32 }, { size: 48, data: p48 }])),
    writeFile(join(outDir, 'favicon-96.png'), p96),
    writeFile(join(outDir, 'favicon-32.png'), p32),
    writeFile(join(outDir, 'apple-touch-icon.png'), p180),
  ]);
  return true;
}
