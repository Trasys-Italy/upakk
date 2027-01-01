// TPS Security — AntiSpam: prova nel pannello le chiavi appena scritte, così un solo salvataggio basta per chiavi, domini e servizi.
(() => {
  const box = document.getElementById('tps-security-check'), status = document.getElementById('tps-security-check-status');
  const form = box && box.closest('form');
  if (!form || !status) return;
  const site = form.elements.site_key, secret = form.elements.secret_key, domains = form.elements.domains;
  const services = [...form.querySelectorAll('input[name^="service_"]')];
  const say = (k, alert) => { status.textContent = status.dataset[k] || ''; status.setAttribute('role', alert ? 'alert' : 'status'); };
  let widget = null, shown = null, token = '', loading = null, timer = 0;

  const load = () => loading ||= new Promise((resolve, reject) => {
    const s = document.createElement('script');
    s.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
    s.onload = () => window.turnstile.ready(resolve);
    s.onerror = () => { loading = null; reject(new Error('turnstile')); };
    document.head.append(s);
  });

  async function show() {
    const key = site.value.trim();
    if (key === shown) return;
    shown = key; token = '';
    if (widget !== null) { window.turnstile.remove(widget); widget = null; }
    if (!/^[0-9]x[A-Za-z0-9_-]{10,60}$/.test(key)) return say('empty');
    say('wait');
    try { await load(); } catch { if (shown === key) { shown = null; say('error', true); } return; }
    if (shown !== key) return; // nel frattempo la chiave è cambiata
    widget = window.turnstile.render(box, {
      sitekey: key, action: 'tps_security_test', appearance: 'always', theme: 'auto', size: 'flexible',
      callback: t => { if (shown === key) { token = t; say('ok'); } },
      'expired-callback': () => { token = ''; say('wait'); },
      'error-callback': code => {
        token = ''; code = String(code);
        say(['110100', '110110', '400020'].includes(code) ? 'key' : code === '110200' ? 'domain' : 'error', true);
        return true;
      },
    });
  }

  // Stessa regola del server: la verifica serve solo per accendere servizi o per cambiare chiavi e domini con servizi attivi.
  const needsCheck = () => services.some(s => s.checked) && (site.value.trim() !== site.defaultValue || secret.value.trim() !== ''
    || domains.value.trim() !== domains.defaultValue.trim() || services.some(s => s.checked && !s.defaultChecked));

  site.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(show, 500); });
  form.addEventListener('submit', e => {
    if (!needsCheck() || (token && shown === site.value.trim())) return;
    e.preventDefault(); say('block', true); show(); status.scrollIntoView({ block: 'center' });
  });
  show();
})();
