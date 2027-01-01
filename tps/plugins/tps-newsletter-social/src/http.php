<?php
declare(strict_types=1);
/**
 * TPS Newsletter e Social — API pubblica della newsletter (contratto usato dal modulo del tema TPS, NewsletterForm.astro).
 *
 * POST action=subscribe    email, consent=1, lang, source, website (trappola), cf-turnstile-response
 * POST action=unsubscribe_request  email, lang, website (trappola), cf-turnstile-response -> stessa risposta per chiunque;
 *                          se l'indirizzo è iscritto parte un'email con il link action=unsubscribe
 * GET  action=confirm&t=   -> redirect alla pagina newsletter con ?stato=confermata|scaduto
 * GET|POST action=unsubscribe&t= (POST = one-click RFC 8058) -> ?stato=cancellata
 * POST action=send         (header X-Newsletter-Token) JSON {subject, html, text?, offset?, test?, test_to?, test_lang?}
 * GET  action=health|stats (header X-Newsletter-Token)
 * GET  action=antispam     -> {site_key} se il servizio antispam è attivo, altrimenti null
 * GET  action=leggi&n=&l=  -> pagina HTML di un'email inviata (archivio pubblico, "leggi online"; noindex)
 * GET  action=archivio&l=  -> pagina HTML con l'elenco delle email inviate (noindex)
 *
 * Funzione pura: riceve la richiesta e restituisce la risposta, così è verificabile dai test senza server web.
 */

if (!class_exists('TpsNewsletter', false)) require_once __DIR__ . '/Newsletter.php';

/**
 * @param array{method:string,get:array,post:array,token:?string,body:string,ip:string} $req
 * @param array{site_key?:callable():?string, verify?:callable(string,string):bool} $antispam
 * @return array{code:int,json?:array,location?:string,cache?:string,after?:callable} after = lavoro da fare dopo aver risposto
 */
function tpsNewsletterHandle(TpsNewsletter $nl, array $req, array $antispam = []): array
{
    $action = $req['post']['action'] ?? $req['get']['action'] ?? '';
    $method = $req['method'];
    try {
        if ($action === 'antispam') {
            return ['code' => 200, 'json' => ['site_key' => isset($antispam['site_key']) ? ($antispam['site_key'])() : null], 'cache' => 'public, max-age=300'];
        }
        if ($action === 'subscribe' && $method === 'POST') {
            $nl->db();
            if (!empty($req['post']['website'])) return ['code' => 200, 'json' => ['state' => 'inviata']];
            if (isset($antispam['verify']) && !($antispam['verify'])((string)($req['post']['cf-turnstile-response'] ?? ''), $req['ip'])) return ['code' => 422, 'json' => ['state' => 'antispam']];
            [$code, $state] = $nl->subscribe($req['post'], $req['ip']);
            return ['code' => $code, 'json' => ['state' => $state]];
        }
        if ($action === 'unsubscribe_request' && $method === 'POST') {
            if (empty($req['post']['website']) && isset($antispam['verify']) && !($antispam['verify'])((string)($req['post']['cf-turnstile-response'] ?? ''), $req['ip'])) return ['code' => 422, 'json' => ['state' => 'antispam']];
            [$code, $state, $after] = $nl->requestUnsubscribe($req['post'], $req['ip']);
            return ['code' => $code, 'json' => ['state' => $state]] + ($after ? ['after' => $after] : []);
        }
        if ($action === 'confirm') {
            [$lang, $state] = $nl->confirm((string)($req['get']['t'] ?? ''));
            return ['code' => 303, 'location' => $nl->pageUrl($lang, $state)];
        }
        if ($action === 'unsubscribe') {
            $lang = $nl->unsubscribe((string)($req['post']['t'] ?? $req['get']['t'] ?? ''));
            if ($method === 'POST') return ['code' => 200, 'json' => ['state' => 'cancellata']];
            return ['code' => 303, 'location' => $nl->pageUrl($lang, 'cancellata')];
        }
        if ($action === 'leggi') {
            $c = $nl->publicCampaign((string)($req['get']['n'] ?? ''));
            if (!$c) return ['code' => 404, 'html' => tpsNewsletterPage($nl, $nl->lang($req['get']['l'] ?? ''), 'Newsletter', '<p>—</p>'), 'cache' => 'no-store'];
            $m = $nl->renderCampaign($c, $nl->lang($req['get']['l'] ?? ''));
            return ['code' => 200, 'html' => $m['html'], 'cache' => 'public, max-age=600'];
        }
        if ($action === 'archivio') {
            $l = $nl->lang($req['get']['l'] ?? '');
            $ui = $nl->ui($l);
            $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
            $rows = '';
            foreach ($nl->campaigns('sent', 200) as $c) {
                $cl = $nl->campaignLang($c, $l);
                $rows .= '<li style="margin:0 0 14px"><a href="' . $h($nl->readOnlineUrl($c, $cl)) . '" style="color:#1d1a17;font-weight:bold">' . $h((string)$c['subject'][$cl]) . '</a><br><span style="font-size:13px;color:#6b625a">' . $h(substr((string)$c['sent_at'], 0, 10)) . '</span></li>';
            }
            $inner = '<h1 style="font-size:24px;margin:0 0 16px">' . $h($ui['archive_title']) . '</h1>' . ($rows !== '' ? '<ul style="list-style:none;padding:0;margin:0">' . $rows . '</ul>' : '<p>' . $h($ui['archive_empty']) . '</p>')
                . '<p style="margin-top:20px"><a href="' . $h($nl->pageUrl($l, '')) . '" style="color:' . $h((string)$nl->cfg['accent']) . ';font-weight:bold">' . $h($ui['back']) . '</a></p>';
            return ['code' => 200, 'html' => tpsNewsletterPage($nl, $l, $ui['archive_title'], $inner), 'cache' => 'public, max-age=600'];
        }
        if ($action === 'health' || $action === 'stats') {
            if (!$nl->authorized($req['token'])) return ['code' => 403, 'json' => ['error' => 'non autorizzato']];
            return ['code' => 200, 'json' => ['ok' => true, 'env' => $nl->cfg['env'], 'php' => PHP_VERSION, 'sqlite' => true, 'mail' => function_exists('mail'), 'plugin' => 'tps-newsletter-social'] + $nl->stats()];
        }
        if ($action === 'send' && $method === 'POST') {
            if (!$nl->authorized($req['token'])) return ['code' => 403, 'json' => ['error' => 'non autorizzato']];
            $in = json_decode($req['body'], true);
            if (!is_array($in)) return ['code' => 422, 'json' => ['error' => 'JSON non valido']];
            $r = $nl->send($in);
            return ['code' => $r['code'], 'json' => $r['body']];
        }
    } catch (Throwable $e) {
        error_log('newsletter: ' . get_class($e) . ' ' . mb_substr($e->getMessage(), 0, 120));
        return ['code' => 500, 'json' => ['state' => 'errore']];
    }
    return ['code' => 400, 'json' => ['state' => 'errore']];
}

/** Pagina pubblica semplice con il layout delle email (archivio). */
function tpsNewsletterPage(TpsNewsletter $nl, string $lang, string $title, string $inner): string
{
    $t = $nl->text($lang);
    $html = $nl->layout($lang, $inner, htmlspecialchars($t['footer'], ENT_QUOTES, 'UTF-8'));
    return str_replace('<meta charset="utf-8">', '<meta charset="utf-8"><title>' . htmlspecialchars($title . ' · ' . $nl->cfg['brand'], ENT_QUOTES, 'UTF-8') . '</title><meta name="robots" content="noindex, follow">', $html);
}

/** Invia la risposta al client (usata dall'adattatore pubblico del Template). */
function tpsNewsletterEmit(array $r): never
{
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: ' . ($r['cache'] ?? 'no-store'));
    http_response_code($r['code']);
    if (isset($r['location'])) { header('Location: ' . $r['location'], true, 303); exit; }
    if (isset($r['html'])) {
        header('Content-Type: text/html; charset=utf-8');
        header('X-Robots-Tag: noindex, follow');
        header("Content-Security-Policy: default-src 'none'; img-src https: data:; style-src 'unsafe-inline'; frame-ancestors 'self'; base-uri 'none'; form-action 'none'");
        echo $r['html'];
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    $body = (string)json_encode($r['json'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!isset($r['after'])) { echo $body; exit; }
    // Prima la risposta, poi il lavoro: chi chiede non può misurare se l'indirizzo era iscritto.
    ignore_user_abort(true);
    header('Content-Length: ' . strlen($body));
    header('Connection: close');
    while (ob_get_level() > 0) ob_end_clean();
    echo $body;
    flush();
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
    try { ($r['after'])(); } catch (Throwable $e) { error_log('newsletter: ' . get_class($e) . ' dopo la risposta'); }
    exit;
}
