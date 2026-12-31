// Avviso informativo (solo strumenti tecnici). Id e nome file neutri: le liste dei blocca-banner (es. EasyList Cookie,
// filtri integrati in Brave/Opera/Edge) nascondono gli elementi chiamati cookie-banner subito dopo il caricamento.
(()=>{ 'use strict';
const key='upk_cookie_notice_v1';
const banner=document.getElementById('upk-info');
if(!banner)return;
const closeButton=document.getElementById('upk-info-close');
const ack=document.getElementById('upk-info-ok');
let previous=null;
let saved=0;
try{saved=Number(window.localStorage.getItem(key))||0;}catch{}
banner.hidden=saved>0&&saved<=Date.now()&&Date.now()-saved<183*86400000;
function close(){try{window.localStorage.setItem(key,String(Date.now()));}catch{}banner.hidden=true;if(previous&&previous.isConnected)previous.focus();previous=null;}
function reopen(event){previous=event.currentTarget;banner.hidden=false;closeButton?.focus();}
closeButton?.addEventListener('click',close);
ack?.addEventListener('click',close);
document.querySelectorAll('#cookie-settings,[data-cookie-reopen]').forEach(button=>button.addEventListener('click',reopen));
banner.addEventListener('keydown',event=>{if(event.key==='Escape')close();});
})();
// Google Analytics 4 (facoltativo, si attiva dal pannello): /api/ga4.php risponde vuoto se è spento.
// Il consenso e il tag arrivano da lì; in staging e nelle anteprime non si carica.
(()=>{ 'use strict';
if(!document.getElementById('upk-info')||document.querySelector('.env-banner')||window.self!==window.top)return;
const s=document.createElement('script');s.src='/api/ga4.php';s.async=true;document.head.append(s);
})();
