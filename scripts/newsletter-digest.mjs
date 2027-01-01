// Prepara la newsletter con le novità pubblicate dopo una data (ricette, articoli sulla Calabria, racconti).
// Uso: node scripts/newsletter-digest.mjs [AAAA-MM-GG] > digest.json   (senza data: newsletter/ultimo-invio.json)
// Uscita: { count, since, subject{it,en,pl}, html{...}, text{...}, items[] }. Con count 0 non c'è niente da inviare.
import { readFile, readdir } from 'node:fs/promises';
import { existsSync } from 'node:fs';
import yaml from 'js-yaml';

const SITE = process.env.SITE_URL || 'https://www.upakk.com';
const LANGS = ['it', 'en', 'pl'];
// Percorsi come in src/i18n/config.ts (solo lingue attive).
const SEG = {
  it: { ricette: 'ricette', calabria: 'calabria', blog: 'blog', newsletter: 'newsletter' },
  en: { ricette: 'recipes', calabria: 'calabria', blog: 'blog', newsletter: 'newsletter' },
  pl: { ricette: 'przepisy', calabria: 'kalabria', blog: 'blog', newsletter: 'newsletter' }
};
const url = (lang, kind, id) => `${SITE}/${lang === 'it' ? '' : lang + '/'}${SEG[lang][kind]}/${id}/`;
const T = {
  it: { subject: (n) => `Novità da uPakk: ${n === 1 ? '1 nuovo contenuto' : n + ' nuovi contenuti'} sulla Calabria`, hello: 'Ciao,', intro: 'ecco cosa abbiamo pubblicato di nuovo su uPakk:', kinds: { ricette: 'Ricetta', calabria: 'Calabria', blog: 'Racconto' }, read: 'Leggi', outro: 'Hai una ricetta di famiglia o una storia da raccontarci? Rispondi a questa email.', site: 'Vai al sito' },
  en: { subject: (n) => `New on uPakk: ${n === 1 ? '1 new story' : n + ' new stories'} from Calabria`, hello: 'Hi,', intro: "here's what's new on uPakk:", kinds: { ricette: 'Recipe', calabria: 'Calabria', blog: 'Story' }, read: 'Read', outro: 'Do you have a family recipe or a story to share? Just reply to this email.', site: 'Visit the website' },
  pl: { subject: (n) => `Nowości w uPakk: ${n === 1 ? '1 nowy tekst' : [2, 3, 4].includes(n % 10) && ![12, 13, 14].includes(n % 100) ? n + ' nowe teksty' : n + ' nowych tekstów'} o Kalabrii`, hello: 'Cześć,', intro: 'oto nowości opublikowane w uPakk:', kinds: { ricette: 'Przepis', calabria: 'Kalabria', blog: 'Historia' }, read: 'Czytaj', outro: 'Masz rodzinny przepis albo historię do opowiedzenia? Odpowiedz na tego e-maila.', site: 'Przejdź na stronę' }
};
const esc = (s) => String(s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);
const fm = async (p) => yaml.load((await readFile(p, 'utf8')).match(/^---\n([\s\S]*?)\n---/)[1]);

let since = process.argv[2];
if (!since) since = JSON.parse(await readFile('newsletter/ultimo-invio.json', 'utf8')).ultimo_invio;
if (!/^\d{4}-\d{2}-\d{2}$/.test(since)) throw new Error('Data non valida: ' + since);
const sinceDate = new Date(since + 'T23:59:59Z');

const items = [];
for (const kind of ['ricette', 'calabria', 'blog']) {
  const dir = `src/content/${kind}`;
  if (!existsSync(dir)) continue;
  for (const f of (await readdir(dir)).filter((x) => x.endsWith('.md'))) {
    const id = f.replace(/\.md$/, '');
    const d = await fm(`${dir}/${f}`);
    // I racconti del blog sono bozze finché non vengono pubblicati (draft: false).
    if (d.draft === true || (kind === 'blog' && d.draft !== false)) continue;
    const pub = new Date(d.published);
    if (!(pub > sinceDate)) continue;
    const t = { it: { title: d.title, description: d.description } };
    for (const l of LANGS.slice(1)) {
      const tp = `src/content/translations/${kind}/${l}/${id}.md`;
      if (existsSync(tp)) { const x = await fm(tp); t[l] = { title: x.title, description: x.description }; }
    }
    items.push({ kind, id, published: pub.toISOString().slice(0, 10), t });
  }
}
items.sort((a, b) => b.published.localeCompare(a.published) || a.kind.localeCompare(b.kind));

const subject = {}, html = {}, text = {};
for (const l of LANGS) {
  const s = T[l];
  const rows = items.map((it) => {
    const x = it.t[l] ?? it.t.it;
    const u = url(it.t[l] ? l : 'it', it.kind, it.id);
    return { x, u, k: s.kinds[it.kind] };
  });
  subject[l] = s.subject(items.length);
  html[l] = `<p>${esc(s.hello)}</p><p>${esc(s.intro)}</p>` + rows.map(({ x, u, k }) =>
    `<div style="margin:0 0 18px;padding:0 0 18px;border-bottom:1px solid #eee"><p style="margin:0;font-size:12px;font-weight:bold;letter-spacing:.04em;text-transform:uppercase;color:#b3261e">${esc(k)}</p>`
    + `<p style="margin:4px 0;font-size:18px;font-weight:bold"><a href="${u}" style="color:#1d1a17;text-decoration:none">${esc(x.title)}</a></p>`
    + `<p style="margin:0 0 6px;color:#4a433d">${esc(x.description)}</p><a href="${u}" style="color:#b3261e;font-weight:bold">${esc(s.read)} →</a></div>`).join('')
    + `<p>${esc(s.outro)}</p><p><a href="${SITE}/${l === 'it' ? '' : l + '/'}" style="color:#b3261e;font-weight:bold">${esc(s.site)}</a></p>`;
  text[l] = `${s.hello}\n\n${s.intro}\n\n` + rows.map(({ x, u, k }) => `${k}: ${x.title}\n${x.description}\n${u}\n`).join('\n') + `\n${s.outro}\n${SITE}/`;
}
process.stdout.write(JSON.stringify({ count: items.length, since, subject, html, text, items: items.map(({ kind, id, published }) => ({ kind, id, published })) }, null, 2) + '\n');
