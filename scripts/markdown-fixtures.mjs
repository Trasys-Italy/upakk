// TPS Core, fase 2: riferimenti "HTML identico" per il convertitore Markdown del Core (backend/content/content-markdown.php).
// Astro (stesse impostazioni del sito) trasforma in HTML i casi di prova e i testi di tutti i contenuti; il Core deve dare
// lo stesso risultato (tests/content-markdown.php).
//   node scripts/markdown-fixtures.mjs                    scrive tests/fixtures/markdown.json (casi di prova)
//   node scripts/markdown-fixtures.mjs --check            CI: ferma se Astro ora produce un HTML diverso (aggiornamento di Astro)
//   node scripts/markdown-fixtures.mjs --corpus <file>    CI: riferimenti per i testi di tutti i contenuti di oggi (non salvati)
//   poi: TPS_MD_CORPUS=<file> php tests/content-markdown.php
import { readFileSync, writeFileSync, existsSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { createMarkdownProcessor } from '@astrojs/markdown-remark';

const cases = [
  'Testo semplice.',
  'Due righe\nnello stesso paragrafo.',
  'A capo forzato  \nseconda riga',
  'Barra a fine riga\\\nseconda riga',
  '## Titolo\n\nParagrafo.\n\n## Titolo\n\n### Titolo',
  '## Città, mare & ’nduja: “prova” (2026)!',
  '#### Quarto livello\n\n##### Quinto\n\n###### Sesto',
  '**grassetto**, *corsivo*, __anche__, _questo_, ***tutti e due***',
  "L'olio dell'anno, 'virgolette singole' e \"doppie\" -- trattino --- lungo... fine",
  "**'nduja** e *'nzuddi*; anni '80 e rock 'n' roll",
  'Prezzo < 10 & > 5, 3*4*5, a_b_c',
  'Un [collegamento](https://www.upakk.com/ricette/) e [uno interno](/calabria/luoghi/ "Titolo del link").',
  'Link con **[grassetto](https://example.com)** e [*corsivo*](/x/).',
  'Indirizzo <https://www.upakk.com/> automatico.',
  'Codice `in linea` e ``con `apici` dentro``.',
  'Caratteri \\*non\\* enfatizzati e \\_così\\_.',
  '- uno\n- due\n- tre',
  '* uno\n* due',
  '1. primo\n2. secondo\n3. terzo',
  '3. parte da tre\n4. quattro',
  '- voce\n  - annidata\n  - annidata due\n- di nuovo',
  '1. passo\n   - dettaglio\n2. passo due',
  '- elenco largo\n\n- con righe vuote\n\n- tra le voci',
  '- **Ceci**: ammollo 12 ore\n- **Fagioli**: ammollo 8 ore',
  'Paragrafo\n- elenco subito dopo',
  '> Una citazione\n> su due righe.',
  '> Citazione\n>\n> con due paragrafi',
  '| A | B |\n|---|---|\n| 1 | 2 |',
  '| Sinistra | Centro | Destra |\n|:---|:---:|---:|\n| a | b | c |\n| **d** | [e](/e/) | f \\| g |',
  'Sopra\n\n---\n\nSotto',
  'Riga con spazi finali   ',
  '   Paragrafo rientrato.',
  '## Titolo con *corsivo* e `codice`',
  'Testo con emoji 🌶️ e accenti àèìòù.',
  '1) parentesi\n2) seconda',
  '![Una foto dell\'ufficio](/media/2027/01/foto.webp)\n\nTesto.',
  'Testo con ![alt "tra virgolette" & *corsivo*](/x/a-b.webp "Titolo") in mezzo e [![foto](/f.webp)](/pagina/).',
  'Collegamento con codice: [`SKILL.md`](/blog/skill/) e **`grassetto`**.',
];
const proc = await createMarkdownProcessor({});
const render = async (md) => (await proc.render(md)).code;
const out = { generator: 'astro @astrojs/markdown-remark (impostazioni predefinite)', cases: [] };
for (const md of cases) out.cases.push({ id: 'caso', md, html: await render(md) });
const at = process.argv.indexOf('--corpus');
if (at > 0) {
  const corpus = { generator: out.generator, cases: [] };
// testi di tutti i contenuti del sito (corpo e blocchi di testo)
  execFileSync('node', ['scripts/content-export-md.mjs', '--out', '/tmp/tps-md-fixtures.json']);
  const e = JSON.parse(readFileSync('/tmp/tps-md-fixtures.json', 'utf8'));
  for (const [t, list] of Object.entries(e.collections)) for (const x of list) {
    const items = [['body', x.body || '']];
    (x.data.blocks || []).forEach((b, i) => { if (b.type === 'text') items.push([`block${i}`, b.md]); });
    for (const [k, md] of items) corpus.cases.push({ id: `${t}/${x.id}#${k}`, md, html: await render(md) });
  }
  writeFileSync(process.argv[at + 1], JSON.stringify(corpus));
  console.log(`${corpus.cases.length} testi dei contenuti in ${process.argv[at + 1]}`);
  process.exit(0);
}
const file = 'tests/fixtures/markdown.json';
const json = JSON.stringify(out, null, 1) + '\n';
if (process.argv.includes('--check')) {
  if (!existsSync(file) || readFileSync(file, 'utf8') !== json) { console.error('::error::Riferimenti Markdown non aggiornati: node scripts/markdown-fixtures.mjs, poi verifica tests/content-markdown.php'); process.exit(1); }
  console.log('Riferimenti Markdown aggiornati'); process.exit(0);
}
writeFileSync(file, json);
console.log(`${out.cases.length} riferimenti in ${file}`);
