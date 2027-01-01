<?php
declare(strict_types=1);
/**
 * TPS Core — area protetta /preview: bozze da approvare (26/12/2026).
 * Stesse credenziali operative del pannello /backend/ (password + TOTP, utenti gestiti
 * nel backend operativo): senza sessione valida redirect al login backend; entrano solo
 * ruoli editor, editorial_manager, operational_admin, technical_admin.
 * Noindex completo: X-Robots-Tag + meta robots; /preview non è una pagina Astro, quindi
 * non entra in sitemap. Comandi Approva / Richiedi modifiche in fondo alla pagina bozza.
 * Vedi docs/tps/BOZZE-DA-APPROVARE.md.
 * Cambio HTML dichiarato con etichetta cambia-html sulla PR #175 (nuova pagina /preview).
 */
ini_set('display_errors', '0');
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$backend = dirname(__DIR__) . '/backend';
require $backend . '/site-config.php';
require_once $backend . '/rbac-core.php';
require_once $backend . '/i18n.php';
$env = webCoreRequireEnvironment();
$dir = webCorePrivateDir($env);
function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function formStart(): void { echo '<form method="post"><input type="hidden" name="csrf" value="' . e((string)$_SESSION['csrf']) . '">'; }
function action(string $v, string $label): void { echo '<button name="action" value="' . e($v) . '">' . te($label) . '</button></form>'; }
try {
    umask(0077);
    $cfg = require $dir . '/config.php';
    $pdo = webCorePdo(webCoreDatabaseConfig($cfg, $env));
    $sessions = $dir . '/sessions';
    if (!is_dir($sessions)) mkdir($sessions, 0700, true);
    ini_set('session.save_path', $sessions);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    session_name(webCoreSessionName($env));
    // Path '/': la stessa sessione del pannello deve valere anche su /preview.
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
    session_start();
    if (isset($_SESSION['seen']) && (time() - $_SESSION['seen'] > 900 || time() - ($_SESSION['started'] ?? 0) > 28800)) {
        $_SESSION = []; session_regenerate_id(true);
    }
    $_SESSION['started'] ??= time(); $_SESSION['seen'] = time();
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));

    require_once $backend . '/staff-state.php';
    require_once $backend . '/staff-management.php';
    require_once $backend . '/staff-sessions.php';
    require_once $backend . '/operational-auth.php';

    $a = null;
    if (isset($_SESSION['operational_id'])) {
        $cand = operationalFind($pdo, (int)$_SESSION['operational_id']);
        if ($cand && operationalSessionValid($cand, $_SESSION) && staffSessionCheck($pdo, $cand, $_SESSION['staff_session'] ?? null)) $a = $cand;
    } elseif (($_SESSION['auth'] ?? false) === true) {
        $admin = $pdo->query('SELECT username FROM twc_admin WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        if ($admin) $a = ['id' => 0, 'username' => (string)$admin['username'], 'role_id' => 'technical_admin'];
    }
    if ($a === null) { header('Location: /backend/', true, 303); exit; }
    if (!reviewRoleAllowed((string)$a['role_id'])) { http_response_code(403); exit('Area riservata a editor e amministratori.'); }

    require_once $backend . '/content/content-review.php';
    $review = new TpsContentReview($pdo, contentStore($pdo), $dir);
    $baseUrl = 'https://' . (string)($_SERVER['HTTP_HOST'] ?? '');
    $audit = static function (string $event, string $outcome) use ($pdo): void {
        try { $pdo->prepare('INSERT INTO twc_security_audit (created_at,event,outcome) VALUES (UTC_TIMESTAMP(),?,?)')->execute([$event, $outcome]); }
        catch (Throwable) {}
    };

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $act = $_POST['action'] ?? null;
        if (!is_string($_POST['csrf'] ?? null) || !hash_equals((string)$_SESSION['csrf'], $_POST['csrf'])
            || !in_array($act, ['review_approve', 'review_changes'], true)) {
            http_response_code(403); exit('Operazione non autorizzata.');
        }
        $id = (int)($_POST['id'] ?? 0);
        try {
            if ($act === 'review_approve') {
                if (($_POST['confirm'] ?? '') !== '1') throw new InvalidArgumentException('conferma mancante');
                $out = $review->approve($id, (string)$a['username'], $baseUrl);
                $audit('review_approve_' . $id, 'success');
                $_SESSION['op_notice'] = 'Bozza approvata e pubblicata: ' . $out['public_url'] . ' — Muse avvisata per la distribuzione social immediata.';
            } else {
                $review->requestChanges($id, (string)$a['username'], (string)($_POST['note'] ?? ''));
                $audit('review_changes_' . $id, 'success');
                $_SESSION['op_notice'] = 'Modifiche richieste: nota salvata sulla bozza e inviata a Muse.';
            }
        } catch (InvalidArgumentException | DomainException $ex) {
            $audit('review_action', 'failure');
            $_SESSION['op_notice'] = $ex->getMessage();
        }
        header('Location: /preview/' . ($id > 0 ? '?id=' . $id : ''), true, 303); exit;
    }

    $reviewSettings = TpsContentReview::loadSettings($dir);
    $reviewRows = []; $reviewDetail = null; $reviewBase = '/preview/?'; $reviewBaseIsPreview = true;
    $rid = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($rid) {
        $decision = $review->decision((int)$rid);
        $item = $decision ? contentStore($pdo)->get($decision['type'], $decision['slug']) : null;
        if ($decision && $item) $reviewDetail = ['decision' => $decision, 'item' => $item, 'preview_url' => null];
    }
    if ($reviewDetail === null) $reviewRows = $review->pending();
    $section = 'review';
    ?>
<!doctype html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Bozze da approvare | <?= e(webCoreProjectName()) ?></title>
<link rel="stylesheet" href="/backend/dashboard-v020.css"><link rel="stylesheet" href="/backend/responsive-v1.css"></head>
<body class="dash"><main>
<p class="overline">AREA PROTETTA · <?= e((string)$a['username']) ?> (<?= e((string)$a['role_id']) ?>) · <a href="/backend/?section=review">Pannello backend</a></p>
<h1>Bozze da approvare</h1>
<?php require $backend . '/review-view.php'; ?>
</main></body></html>
    <?php
} catch (Throwable $ex) {
    error_log('TPS preview: ' . get_class($ex) . ' ' . $ex->getMessage());
    http_response_code(500);
    echo '<meta name="robots" content="noindex, nofollow">Area bozze non disponibile.';
}
