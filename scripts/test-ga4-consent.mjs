// Consenso Google Analytics 4 (Basic Consent Mode) nel browser: nessuna richiesta a Google prima di "Accetta" né dopo "Rifiuta".
// Serve il sito in anteprima su 127.0.0.1:4321. /api/ga4.php e Google sono simulati: nessuna chiamata esterna.
import { chromium } from 'playwright';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const HOME = 'http://127.0.0.1:4321/';
const ID = 'G-TEST123456';
const js = readFileSync('tps/plugins/tps-seo-manager/assets/ga4-consent.js', 'utf8').replace('__TPS_GA4_ID__', ID);
const browser = await chromium.launch({ headless: true });

async function open({ on = true, staging = false, url = HOME, viewport = { width: 1280, height: 800 } } = {}) {
  const ctx = await browser.newContext({ viewport });
  const seen = { google: [], ga4: 0, errors: [] };
  await ctx.route(/google|gstatic|doubleclick/, (r) => { seen.google.push(r.request().url()); return r.fulfill({ contentType: 'text/javascript', body: '' }); });
  await ctx.route('**/api/ga4.php', (r) => { seen.ga4++; return r.fulfill({ contentType: 'text/javascript', body: on ? js : '/* GA4 non attivo */' }); });
  // La fascia "ambiente di prova" spegne il tag: la build di prova viene letta con e senza.
  await ctx.route(/127\.0\.0\.1:4321\/(\?.*)?$/, async (r) => {
    const res = await r.fetch();
    const html = (await res.text()).replaceAll('env-banner', 'env-off');
    return r.fulfill({ response: res, body: staging ? html.replace('<body', '<body data-t="1"').replace('</body>', '<div class="env-banner"></div></body>') : html });
  });
  const page = await ctx.newPage();
  page.on('pageerror', (e) => seen.errors.push(String(e)));
  await page.goto(url, { waitUntil: 'networkidle' });
  return { ctx, page, seen, layer: () => page.evaluate(() => (window.dataLayer || []).map((a) => Array.from(a))) };
}
const yes = '[data-tps-consent=yes]', no = '[data-tps-consent=no]';

try {
  { // staging: lo script non si chiede nemmeno
    const { ctx, seen } = await open({ staging: true });
    assert.equal(seen.ga4, 0, 'staging: ga4.php non richiesto');
    await ctx.close();
  }
  { // spento dal pannello: avviso informativo come prima
    const { ctx, page, seen } = await open({ on: false });
    assert.equal(seen.ga4, 1);
    assert.equal(await page.locator(yes).count(), 0, 'spento: nessuna richiesta di consenso');
    assert.equal(await page.locator('#upk-info-ok').isVisible(), true);
    assert.deepEqual(seen.google, []);
    await ctx.close();
  }
  for (const viewport of [{ width: 1280, height: 800 }, { width: 390, height: 844 }]) {
    const { ctx, page, seen, layer } = await open({ viewport, url: HOME + '?utm_source=prova&email=mario@example.test' });
    const banner = page.locator('#upk-info');
    await page.locator(yes).waitFor({ state: 'visible' });
    // pari evidenza: stessa altezza, stesso stile
    const look = (s) => page.locator(s).evaluate((e) => { const c = getComputedStyle(e); return [c.backgroundColor, c.color, c.fontSize, e.offsetHeight].join('|'); });
    assert.equal(await look(yes), await look(no), 'Accetta e Rifiuta con la stessa evidenza');
    assert.equal(await page.locator('#upk-info-ok').isVisible(), false);
    assert.deepEqual(seen.google, [], 'prima della scelta: nessuna richiesta a Google');
    assert.equal(await page.evaluate(() => typeof window.dataLayer), 'undefined');
    assert.deepEqual(await ctx.cookies(), [], 'nessun cookie prima della scelta');
    // rifiuto
    await page.locator(no).click();
    await banner.waitFor({ state: 'hidden' });
    await page.reload({ waitUntil: 'networkidle' });
    assert.equal(await banner.isVisible(), false, 'scelta ricordata');
    assert.deepEqual(seen.google, [], 'dopo il rifiuto: nessuna richiesta a Google');
    // ripensamento dal piè di pagina
    await page.locator('[data-cookie-reopen]').click();
    await page.locator(yes).click();
    await page.waitForFunction(() => document.querySelector('script[src*="googletagmanager"]'));
    await banner.waitFor({ state: 'hidden' });
    assert.equal(seen.google.length, 1);
    assert.ok(seen.google[0].startsWith('https://www.googletagmanager.com/gtag/js?id=' + ID));
    let l = await layer();
    assert.deepEqual(l[0].slice(0, 2), ['consent', 'default']);
    assert.deepEqual(new Set(Object.values(l[0][2])), new Set(['denied']), 'consenso predefinito negato');
    assert.deepEqual(l[1], ['consent', 'update', { analytics_storage: 'granted' }], 'solo statistiche, mai pubblicità');
    const cfg = l.find((x) => x[0] === 'config');
    assert.equal(cfg[2].page_location, HOME + '?utm_source=prova', 'indirizzo senza dati personali');
    assert.equal(cfg[2].allow_google_signals, false);
    // contatti
    await page.evaluate(() => {
      for (const h of ['tel:+390000', 'mailto:a@example.test', 'https://wa.me/390000', '#altro']) { const a = document.createElement('a'); a.href = h; a.addEventListener('click', (e) => e.preventDefault()); document.body.append(a); a.click(); }
      document.dispatchEvent(new CustomEvent('tps:lead', { detail: { form: 'contatti' } }));
      document.dispatchEvent(new CustomEvent('tps:newsletter', { detail: { form: 'articolo-blog' } }));
    });
    l = await layer();
    assert.deepEqual(l.filter((x) => x[0] === 'event').map((x) => x[1]), ['click_phone', 'click_email', 'click_whatsapp', 'generate_lead', 'newsletter_signup']);
    assert.ok(!JSON.stringify(l).includes('example.test') && !JSON.stringify(l).includes('390000'), 'nessun dato personale negli eventi');
    // riaprire e chiudere non cambia la scelta; ritirare il consenso cancella i cookie
    await page.locator('[data-cookie-reopen]').click();
    await page.keyboard.press('Escape');
    assert.equal(await page.evaluate((id) => window['ga-disable-' + id], ID), false);
    await page.evaluate(() => { document.cookie = '_ga=1; path=/'; document.cookie = '_ga_TEST=1; path=/'; document.cookie = 'altro=1; path=/'; });
    await page.locator('[data-cookie-reopen]').click();
    await page.locator(no).click();
    assert.equal(await page.evaluate((id) => window['ga-disable-' + id], ID), true);
    assert.deepEqual((await ctx.cookies()).map((c) => c.name), ['altro'], 'cookie di Google cancellati');
    const n = seen.google.length;
    await page.reload({ waitUntil: 'networkidle' });
    assert.equal(seen.google.length, n, 'consenso ritirato: nessuna nuova richiesta');
    assert.deepEqual(seen.errors, []);
    await ctx.close();
  }
  { // chiudere l'avviso senza scegliere equivale a rifiutare
    const { ctx, page, seen } = await open();
    await page.locator('#upk-info-close').click();
    await page.reload({ waitUntil: 'networkidle' });
    assert.equal(await page.locator('#upk-info').isVisible(), false);
    assert.deepEqual(seen.google, []);
    await ctx.close();
  }
} finally { await browser.close(); }
console.log('GA4 consent browser test passed');
