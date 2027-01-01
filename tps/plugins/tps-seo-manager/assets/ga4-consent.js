// Google Analytics 4 in Basic Consent Mode: prima del consenso non si carica nulla da Google e non si invia nulla.
// Servito da /api/ga4.php solo in produzione e solo se attivato nel pannello (SEO Manager). Usa il riquadro
// dell'avviso cookie del tema (#upk-info) e il pulsante "Riapri informativa cookie" nel piè di pagina.
(() => {
  'use strict';
  const ID = '__TPS_GA4_ID__';
  const KEY = 'tps_ga4_consent_v1';
  const DAYS = 180; // la scelta vale sei mesi, poi si richiede
  const box = document.getElementById('upk-info');
  if (!box || !/^G-[A-Z0-9]+$/.test(ID) || document.querySelector('.env-banner') || window.__tpsGa4) return;
  window.__tpsGa4 = true;

  const TEXTS = {
    it: ['Cookie e statistiche', 'Usiamo strumenti tecnici necessari. Con il tuo consenso usiamo anche i cookie di Google Analytics 4 per capire come viene usato il sito e quante richieste di contatto arrivano. Nessuna pubblicità. Se rifiuti o chiudi l\'avviso, Google Analytics non si attiva. Puoi cambiare idea quando vuoi dal piè di pagina.', 'Accetta', 'Rifiuta', 'Chiudi e rifiuta'],
    en: ['Cookies and statistics', 'We use strictly necessary tools. With your consent we also use Google Analytics 4 cookies to understand how the site is used and how many contact requests we receive. No advertising. If you decline or close this notice, Google Analytics stays off. You can change your mind at any time from the footer.', 'Accept', 'Decline', 'Close and decline'],
    pl: ['Pliki cookie i statystyki', 'Używamy niezbędnych narzędzi technicznych. Za Twoją zgodą używamy też plików cookie Google Analytics 4, aby zrozumieć, jak używana jest strona i ile otrzymujemy zapytań. Bez reklam. Jeśli odmówisz lub zamkniesz to okno, Google Analytics się nie włączy. Decyzję możesz zmienić w każdej chwili w stopce.', 'Akceptuję', 'Odrzucam', 'Zamknij i odrzuć'],
    es: ['Cookies y estadísticas', 'Usamos herramientas técnicas necesarias. Con tu consentimiento usamos también las cookies de Google Analytics 4 para entender cómo se usa el sitio y cuántas solicitudes de contacto recibimos. Sin publicidad. Si rechazas o cierras el aviso, Google Analytics no se activa. Puedes cambiar de opinión cuando quieras desde el pie de página.', 'Aceptar', 'Rechazar', 'Cerrar y rechazar'],
    fr: ['Cookies et statistiques', 'Nous utilisons des outils techniques nécessaires. Avec votre accord, nous utilisons aussi les cookies de Google Analytics 4 pour comprendre l\'utilisation du site et le nombre de demandes de contact. Aucune publicité. Si vous refusez ou fermez cet avis, Google Analytics reste désactivé. Vous pouvez changer d\'avis à tout moment depuis le pied de page.', 'Accepter', 'Refuser', 'Fermer et refuser']
  };
  const t = TEXTS[(document.documentElement.lang || 'it').slice(0, 2)] || TEXTS.en;

  const read = () => {
    try {
      const v = JSON.parse(localStorage.getItem(KEY) || 'null');
      return v && v.id === ID && v.at <= Date.now() && Date.now() - v.at < DAYS * 86400000 ? v.choice : null;
    } catch { return null; }
  };
  let choice = read();
  let loaded = false;

  function gtag() { window.dataLayer.push(arguments); }
  // Indirizzo senza parametri (possono contenere dati personali), tranne quelli delle campagne.
  function cleanUrl() {
    const q = new URLSearchParams(location.search);
    const keep = new URLSearchParams();
    for (const k of ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'utm_id', 'gclid']) if (q.get(k)) keep.set(k, q.get(k).slice(0, 200));
    const s = keep.toString();
    return location.origin + location.pathname + (s ? '?' + s : '');
  }
  function start() {
    window['ga-disable-' + ID] = false;
    if (loaded) { gtag('consent', 'update', { analytics_storage: 'granted' }); return; }
    loaded = true;
    window.dataLayer = window.dataLayer || [];
    gtag('consent', 'default', { ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied', analytics_storage: 'denied' });
    gtag('consent', 'update', { analytics_storage: 'granted' });
    gtag('js', new Date());
    gtag('config', ID, { page_location: cleanUrl(), allow_google_signals: false, allow_ad_personalization_signals: false, cookie_expires: DAYS * 86400 });
    const s = document.createElement('script');
    s.async = true;
    s.src = 'https://www.googletagmanager.com/gtag/js?id=' + ID;
    document.head.append(s);
  }
  function stop() {
    window['ga-disable-' + ID] = true;
    if (loaded) gtag('consent', 'update', { analytics_storage: 'denied' });
    const parts = location.hostname.split('.');
    for (const c of document.cookie.split(';')) {
      const name = c.split('=')[0].trim();
      if (!/^_ga(_|$)/.test(name)) continue;
      document.cookie = name + '=; Max-Age=0; path=/';
      for (let i = 0; i < parts.length - 1; i++) document.cookie = name + '=; Max-Age=0; path=/; domain=.' + parts.slice(i).join('.');
    }
  }
  function decide(v) {
    choice = v;
    try { localStorage.setItem(KEY, JSON.stringify({ id: ID, choice: v, at: Date.now() })); } catch { /* scelta valida per questa pagina */ }
    if (v === 'yes') start(); else stop();
  }

  // Il riquadro del tema diventa una richiesta di consenso: due pulsanti uguali, nessuna scelta preimpostata.
  const title = document.getElementById('upk-info-title');
  const text = box.querySelector('p');
  const ok = document.getElementById('upk-info-ok');
  const x = document.getElementById('upk-info-close');
  if (!ok || !x || !text) return;
  if (title) title.textContent = t[0];
  text.textContent = t[1];
  x.setAttribute('aria-label', t[4]);
  // I pulsanti nascono da "ok" senza i suoi ascoltatori; il click originale chiude il riquadro e ricorda la chiusura.
  const make = (label, value) => {
    const b = ok.cloneNode(false);
    b.removeAttribute('id');
    b.dataset.tpsConsent = value;
    b.textContent = label;
    b.style.marginRight = '12px';
    b.addEventListener('click', () => { decide(value); ok.click(); });
    return b;
  };
  ok.before(make(t[2], 'yes'), make(t[3], 'no'));
  ok.hidden = true;
  ok.style.display = 'none';
  // Chiudere senza scegliere (X o Esc) equivale a rifiutare; riaprire e chiudere non cambia una scelta già fatta.
  const dismiss = () => { if (choice === null) decide('no'); };
  x.addEventListener('click', dismiss);
  box.addEventListener('keydown', (e) => { if (e.key === 'Escape') dismiss(); });

  // Contatti: nomi degli eventi in TpsSeoReport::GA4_LEADS. Nessun dato della persona, solo il tipo di contatto.
  const send = (name, params) => { if (choice === 'yes' && loaded) gtag('event', name, params || {}); };
  document.addEventListener('click', (e) => {
    const a = e.target instanceof Element ? e.target.closest('a[href]') : null;
    if (!a) return;
    const h = a.getAttribute('href');
    if (/^tel:/i.test(h)) send('click_phone');
    else if (/^mailto:/i.test(h)) send('click_email');
    else if (/^https:\/\/(wa\.me|api\.whatsapp\.com)\//i.test(h)) send('click_whatsapp');
  });
  // Un modulo inviato con successo lo segnala con: document.dispatchEvent(new CustomEvent('tps:lead', { detail: { form: 'contatti' } }))
  document.addEventListener('tps:lead', (e) => send('generate_lead', { form_name: String((e.detail && e.detail.form) || 'contatti').slice(0, 40) }));
  // Iscrizione alla newsletter inviata (tema ≥ 0.6.4), prima della conferma via email. Non è un contatto: resta fuori da GA4_LEADS.
  document.addEventListener('tps:newsletter', (e) => send('newsletter_signup', { form_name: String((e.detail && e.detail.form) || 'sito').slice(0, 40) }));

  if (choice === 'yes') start();
  else if (choice === null) box.hidden = false;
})();
