// Riquadro «API di lettura per gli agenti»: selezione totale della chiave e copia
// con fallback. File asset del plugin perche' la CSP del pannello blocca
// script inline (segnalazione titolare 20/12/2026: pulsante copia morto).
(function () {
  'use strict';
  function init() {
    var field = document.querySelector('.seo-key-value');
    var btn = document.querySelector('.seo-key-copy');
    var status = document.querySelector('.seo-key-copy-status');
    if (!field || !btn || !status) return;
    function selectAll() {
      field.focus();
      field.select();
      try { field.setSelectionRange(0, field.value.length); } catch (e) { /* textarea: ok */ }
    }
    field.addEventListener('click', selectAll);
    field.addEventListener('focus', selectAll);
    function fallback() {
      selectAll();
      try { return document.execCommand('copy'); } catch (e) { return false; }
    }
    function done(ok) {
      status.textContent = ok
        ? 'Copiata: ora incollala nel flusso sicuro dell\u2019agente (connettore Muse o segreto dell\u2019ambiente di Claude).'
        : 'Copia non riuscita: seleziona il campo e premi Ctrl+C (o Cmd+C).';
      btn.textContent = ok ? 'Copiata' : 'Copia la chiave';
    }
    btn.addEventListener('click', function () {
      if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(field.value).then(
          function () { done(true); },
          function () { done(fallback()); }
        );
      } else {
        done(fallback());
      }
    });
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
