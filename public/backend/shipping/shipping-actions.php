<?php
declare(strict_types=1);
// Dashboard operativa, sezione Logistica: spedizioni InPost (creazione, etichette, impostazioni, prova collegamento)
// e punti IndaBox (segnalazione dell'ordine, stato del ritiro, impostazioni, prova collegamento).
// Chiamato da operational-auth.php dopo autenticazione, CSRF e controllo della sessione.
require_once __DIR__.'/inpost-shipping.php';
require_once __DIR__.'/../indabox/indabox-core.php';
require_once __DIR__.'/../commerce/commerce-core.php';

const SHIP_ACTIONS = ['ship_create', 'ship_label', 'ship_settings_save', 'ship_test', 'ship_ibx_submit', 'ship_ibx_status', 'ship_ibx_settings_save', 'ship_ibx_test'];

function shipAllowed(array $a): bool {
 return roleAllows($a['role_id'], 'logistics.manage') || roleAllows($a['role_id'], 'commerce.manage');
}

/** Verifica il codice Authenticator dell'operatore (una sola volta per codice: aggiorna last_step). */
function shipTotpOk(PDO $pdo, string $dir, array $a, mixed $otp): bool {
 if (!is_string($otp)) return false;
 limitAttempt($dir);
 $step = otpStep(unseal($a['totp_cipher'], keyRead($dir)), trim($otp), (int)$a['last_step']);
 if ($step === null) return false;
 $q = $pdo->prepare('UPDATE twc_operational_auth SET last_step=? WHERE account_id=? AND last_step<? AND BINARY totp_cipher=BINARY ?');
 $q->execute([$step, $a['id'], $step, $a['totp_cipher']]);
 return $q->rowCount() === 1;
}

/** Ordine (dati decifrati) per ID, oppure null. */
function shipFindOrder(PDO $pdo, string $dir, mixed $id): ?array {
 if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) return null;
 foreach (commerceOrderList($pdo, keyRead($dir), 500) as $o) if ($o['id'] === $id) return $o;
 return null;
}

function shipDispatch(PDO $pdo, string $dir, array $a, string $act): never {
 if (!shipAllowed($a)) { http_response_code(403); exit('Operazione non autorizzata.'); }
 $env = WEB_CORE_ENVIRONMENT;
 $back = './?section=logistics';
 $settings = inpostShipSettings($env);
 $cred = pudoGlobalCredentials($env);
 $user = (string)$a['username'];
 $done = function (string $msg, string $outcome, ?array $form = null) use ($pdo, $act, $back): never {
  auditEvent($pdo, $act, $outcome);
  $_SESSION['op_notice'] = $msg;
  if ($form !== null) $_SESSION['ship_form'] = $form;
  header('Location: '.$back.($form !== null && isset($form['order']) ? '#ordine-'.$form['order'] : ''), true, 303); exit;
 };
 $input = $_POST; unset($input['csrf'], $input['action'], $input['otp']);

 if ($act === 'ship_settings_save') {
  // Le impostazioni decidono mittente, permessi e codice obbligatorio: il codice Authenticator è sempre richiesto.
  if (!shipTotpOk($pdo, $dir, $a, $_POST['otp'] ?? null)) $done('Codice Authenticator errato: impostazioni InPost non salvate.', 'failure', ['form' => 'settings', 'input' => $input, 'errors' => ['otp' => ['codice errato']]]);
  try { inpostShipSaveSettings($env, $input, $user); }
  catch (InpostError $e) { $done('Impostazioni InPost non valide: controlla i campi evidenziati.', 'failure', ['form' => 'settings', 'input' => $input, 'errors' => $e->fields]); }
  $done('Impostazioni InPost salvate.', 'success');
 }

 if ($act === 'ship_test') {
  // Solo lettura: token + organizzazioni. Nessuna spedizione, nessun costo.
  if ($cred === null) $done('Credenziali InPost non presenti sul server: aggiungi i secret INPOST_GLOBAL_ID e INPOST_GLOBAL_KEY e ripubblica lo staging.', 'failure');
  try { $orgs = inpostOrganizations($cred, $settings); }
  catch (InpostError $e) { $done('Prova collegamento non riuscita. '.$e->getMessage(), 'failure'); }
  $_SESSION['ship_orgs'] = $orgs;
  if (count($orgs) === 1 && $settings['organization_id'] === '') {
   $settings['organization_id'] = $orgs[0]['id'];
   $settings['changed_at'] = gmdate('Y-m-d H:i:s'); $settings['changed_by'] = $user;
   inpostShipWriteSettings($env, $settings);
   $done('Collegamento InPost riuscito. Organizzazione "'.$orgs[0]['name'].'" salvata nelle impostazioni.', 'success');
  }
  $done('Collegamento InPost riuscito: '.count($orgs).' organizzazioni trovate.'.($settings['organization_id'] === '' ? ' Scegli l\'ID giusto e inseriscilo nelle impostazioni.' : ''), 'success');
 }

 // IndaBox: impostazioni e prova collegamento
 $ibxSettings = indaboxSettings($env);
 $ibxCred = indaboxCredentials($env);
 if ($act === 'ship_ibx_settings_save') {
  if (!shipTotpOk($pdo, $dir, $a, $_POST['otp'] ?? null)) $done('Codice Authenticator errato: impostazioni IndaBox non salvate.', 'failure', ['form' => 'ibx_settings', 'input' => $input, 'errors' => ['otp' => ['codice errato']]]);
  try { $saved = indaboxSaveSettings($env, $input, $user); }
  catch (IndaboxError $e) { $done('Impostazioni IndaBox non valide: controlla i campi evidenziati.', 'failure', ['form' => 'ibx_settings', 'input' => $input, 'errors' => $e->fields]); }
  $done('Impostazioni IndaBox salvate'.($saved['enabled'] && $ibxCred === null ? ': IndaBox resta invisibile ai clienti finché mancano le credenziali sul server.' : '.'), 'success');
 }
 if ($act === 'ship_ibx_test') {
  if ($ibxCred === null) $done('Credenziali IndaBox non presenti sul server: aggiungi i secret INDABOX_MERCHANT_ID e INDABOX_API_KEY e ripubblica lo staging.', 'failure');
  try { $n = indaboxCountComune($ibxCred, $ibxSettings, 'Cirò Marina'); }
  catch (IndaboxError $e) { $done('Prova collegamento IndaBox non riuscita ('.$ibxSettings['mode'].'). '.$e->getMessage(), 'failure'); }
  $done('Collegamento IndaBox riuscito ('.$ibxSettings['mode'].'): '.$n.' punti IndaBox a Cirò Marina.', 'success');
 }

 $order = shipFindOrder($pdo, $dir, $_POST['order'] ?? null);
 if ($order === null) $done('Ordine non trovato.', 'failure');

 if ($act === 'ship_ibx_submit' || $act === 'ship_ibx_status') {
  indaboxSchema($pdo);
  if ($ibxCred === null) $done('Credenziali IndaBox non presenti sul server.', 'failure');
  if ($act === 'ship_ibx_status') {
   try { $n = indaboxRefreshStatus($pdo, $ibxCred, $ibxSettings, [$order['id']]); }
   catch (IndaboxError $e) { $done('Stato IndaBox non aggiornato. '.$e->getMessage(), 'failure'); }
   $done($n ? 'Stato del ritiro IndaBox aggiornato.' : 'Nessuna segnalazione IndaBox da aggiornare per questo ordine.', 'success');
  }
  $form = ['form' => 'ibx', 'order' => $order['id'], 'input' => $input, 'errors' => []];
  if ($ibxSettings['require_totp'] && !shipTotpOk($pdo, $dir, $a, $_POST['otp'] ?? null)) $done('Codice Authenticator errato: nessuna segnalazione a IndaBox.', 'failure', ['errors' => ['otp' => ['codice errato']]] + $form);
  try { $row = indaboxSubmitOrder($pdo, $ibxCred, $ibxSettings, $order, $input, $user); }
  catch (IndaboxError $e) { $done('Segnalazione a IndaBox non riuscita. '.$e->getMessage(), 'failure', ['errors' => $e->fields] + $form); }
  $done('Ordine segnalato a IndaBox ('.$row['mode'].'): codice di ritiro '.$row['codice'].'.', 'success');
 }
 $parcel = (int)($_POST['parcel_no'] ?? 1);
 inpostShipSchema($pdo);

 if ($act === 'ship_label') {
  $rows = inpostShipmentsByOrder($pdo, [$order['id']])[$order['id']] ?? [];
  $row = $rows[$parcel] ?? null;
  if (!$row || $row['status'] !== 'created') $done('Nessuna etichetta per questo pacco.', 'failure');
  $file = inpostLabelFile($env, (string)$row['tracking_number']);
  if (!is_file($file)) {
   if ($cred === null) $done('Credenziali InPost non presenti sul server.', 'failure');
   try { inpostSaveLabel($env, (string)$row['tracking_number'], inpostLabel($cred, $settings, (string)$row['tracking_number'])); }
   catch (InpostError $e) { $done('Etichetta non scaricata. '.$e->getMessage(), 'failure'); }
  }
  auditEvent($pdo, 'ship_label', 'success');
  header('Content-Type: application/pdf');
  header('Content-Disposition: attachment; filename="inpost-'.$row['tracking_number'].'.pdf"');
  header('Cache-Control: no-store');
  readfile($file); exit;
 }

 // ship_create
 $form = ['form' => 'ship', 'order' => $order['id'], 'input' => $input, 'errors' => []];
 if ($m = inpostShipMissing($settings, $cred)) $done('Spedizioni InPost non ancora pronte. Manca: '.implode('; ', $m).'.', 'failure', $form);
 if ($settings['require_totp'] && !shipTotpOk($pdo, $dir, $a, $_POST['otp'] ?? null)) $done('Codice Authenticator errato: nessuna spedizione creata.', 'failure', ['errors' => ['otp' => ['codice errato']]] + $form);
 try { $row = inpostShipOrderParcel($pdo, $env, $cred, $settings, $order, $parcel, $input, $user); }
 catch (InpostError $e) { $done('Spedizione non creata. '.$e->getMessage(), 'failure', ['errors' => $e->fields] + $form); }
 $done('Spedizione creata: tracking '.$row['tracking_number'].'. Scarica l\'etichetta e stampala su A4.', 'success');
}

/** Dati per la vista della sezione Logistica. */
function shipViewData(PDO $pdo, string $dir): array {
 $env = WEB_CORE_ENVIRONMENT;
 $settings = inpostShipSettings($env);
 $cred = pudoGlobalCredentials($env);
 inpostShipSchema($pdo);
 commerceSchema($pdo);
 $orders = array_values(array_filter(commerceOrderList($pdo, keyRead($dir), 200), fn($o) => $o['status'] === 'paid'));
 $form = $_SESSION['ship_form'] ?? null; unset($_SESSION['ship_form']);
 $orgs = $_SESSION['ship_orgs'] ?? null; unset($_SESSION['ship_orgs']);
 indaboxSchema($pdo);
 $ids = array_column($orders, 'id');
 $ibxPoints = [];
 foreach ($orders as $o) { $pid = commercePickupId((string)$o['locker']); if (str_starts_with($pid, INDABOX_PREFIX)) $ibxPoints[$o['id']] = indaboxKnownPoint($env, $pid); }
 return ['settings' => $settings, 'cred' => $cred !== null, 'api' => $cred['base'] ?? '', 'missing' => inpostShipMissing($settings, $cred), 'orders' => $orders,
  'shipments' => inpostShipmentsByOrder($pdo, $ids), 'form' => is_array($form) ? $form : null, 'orgs' => is_array($orgs) ? $orgs : null,
  'ibx' => ['settings' => indaboxSettings($env), 'cred' => indaboxCredentials($env) !== null, 'rows' => indaboxRows($pdo, $ids), 'points' => $ibxPoints]];
}
