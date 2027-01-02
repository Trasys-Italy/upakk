<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
require __DIR__.'/site-config.php';require_once __DIR__.'/username-policy.php';
$webCoreEnv=webCoreRequireEnvironment();
$dir=webCorePrivateDir($webCoreEnv);
// Runtime 1.1: file statici dei plugin accesi (script e stili del pannello), prima di sessione e pagina.
if(isset($_GET['plugin_asset'])&&is_string($_GET['plugin_asset'])){require_once __DIR__.'/plugin-runtime.php';header_remove('Content-Security-Policy');TwcRuntime::serveAsset($dir,__DIR__.'/plugins',$_GET['plugin_asset']);exit;}
require __DIR__.'/i18n.php';
header('Content-Language: '.webCoreLanguage());
require __DIR__.'/smtp-core.php';
require __DIR__.'/rbac-core.php';
require __DIR__.'/plugin-manager.php';
require __DIR__.'/security/tps-security.php';
/** Azioni del pannello del Core: nessun plugin può ridefinirle. */
const TWC_CORE_ACTIONS=['release_token_save','release_token_remove','release_start','release_refresh','release_pair','promote_push','promote_link_save','promote_link_test','promote_link_remove','logout','token','enroll','login','rotate','download','confirm_recovery','change_password','change_email','mfa_begin','mfa_cancel','mfa_finish','reset_begin','reset_verify','reset_download','reset_commit','reset_cancel','master_begin','master_proof','master_cancel','revoke_others','smtp_save','smtp_test','plugin_prepare','plugin_install','plugin_remove','admin_profile_save','password_reset_begin','operational_provision','invite_save','invite_send','invite_save_send','invite_revoke','backup_keys','backup_drive_save','backup_drive_connect','backup_now','tps_security_save','plugin_activate','plugin_deactivate','plugin_update','plugin_release','plugin_unlock','plugin_toggle'];
final class TwcUnlockDone extends Exception{}
require_once __DIR__.'/plugin-session.php';
function twcPluginAllowed(string $role,string $permission):bool{$known=false;foreach(roleCatalog() as $r)if(in_array($permission,$r[1],true)){$known=true;break;}return $known?roleAllows($role,$permission):$role==='technical_admin';}
header('Content-Security-Policy: '.tpsSecurityCsp());
require __DIR__.'/account-provision.php';
require __DIR__.'/account-invite.php';
require __DIR__.'/operational-auth.php';
require __DIR__.'/authenticator-label.php';
require __DIR__.'/auth-feedback.php';
require __DIR__.'/staff-recovery.php';
require __DIR__.'/staff-management.php';
require __DIR__.'/staff-state.php';
require __DIR__.'/staff-sessions.php';
require __DIR__.'/staff-profile.php';
$activationBase=webCoreBackendBase($webCoreEnv);
function e(string $s):string{return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function field(string $name,string $label,string $type='text',string $auto='off',array $extra=[]):void {$attrs='';foreach(['pattern','minlength','inputmode','title'] as $k)if(isset($extra[$k]))$attrs.=' '.$k.'="'.e((string)$extra[$k]).'"';$hint=isset($extra['hint'])?'<small>'.te((string)$extra['hint']).'</small>':'';if(!empty($extra['username_rules'])){echo '<label>'.te($label).'<input required name="'.e($name).'" type="text" autocomplete="'.e($auto).'"'.usernameInputAttrs().'>'.usernameRulesHtml().'</label>';return;}echo '<label>'.te($label).'<input required name="'.e($name).'" type="'.e($type).'" autocomplete="'.e($auto).'" maxlength="256"'.$attrs.'>'.$hint.'</label>';}
function formStart():void{echo '<form method="post"><input type="hidden" name="csrf" value="'.e($_SESSION['csrf']).'">';}
function action(string $v,string $label):void{echo '<button name="action" value="'.e($v).'">'.te($label).'</button></form>';}
function base32(string $s):string{$alphabet='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';$bits='';foreach(str_split($s) as $c)$bits.=str_pad(decbin(ord($c)),8,'0',STR_PAD_LEFT);$out='';foreach(str_split($bits,5) as $part)$out.=$alphabet[bindec(str_pad($part,5,'0'))];return $out;}
function enrollmentUri(string $issuer,string $account,string $secret):string{return 'otpauth://totp/'.rawurlencode($issuer).':'.rawurlencode($account).'?'.http_build_query(['secret'=>$secret,'issuer'=>$issuer,'algorithm'=>'SHA1','digits'=>6,'period'=>30],'','&',PHP_QUERY_RFC3986);}
function otpStep(string $secret,string $code,int $last=-1):?int{if(!preg_match('/^[0-9]{6}$/D',$code))return null;$now=intdiv(time(),30);foreach([$now,$now-1,$now+1] as $step){if($step<=$last)continue;$hash=hash_hmac('sha1',pack('N2',0,$step),$secret,true);$offset=ord($hash[19])&15;$n=unpack('N',substr($hash,$offset,4))[1]&0x7fffffff;if(hash_equals(str_pad((string)($n%1000000),6,'0',STR_PAD_LEFT),$code))return $step;}return null;}
function limitAttempt(string $dir):void{$f=fopen($dir.'/auth-rate.lock','c+');if(!$f||!flock($f,LOCK_EX))throw new RuntimeException('rate');try{chmod($dir.'/auth-rate.lock',0600);$data=json_decode(stream_get_contents($f),true);$now=time();$data=is_array($data)?array_values(array_filter($data,fn($t)=>is_int($t)&&$t>$now-900)):[];if(count($data)>=15)throw new RuntimeException('rate');$data[]=$now;rewind($f);ftruncate($f,0);fwrite($f,json_encode($data));fflush($f);}finally{flock($f,LOCK_UN);fclose($f);}}
require_once __DIR__.'/core-crypto.php';
require_once __DIR__.'/activation-key.php';
// activation.token: il token in chiaro, oppure "sha256:<impronta>" (prima installazione dal pannello dello staging: il token
// lo conosce solo lo staging, sul server e su GitHub passa solo l'impronta; oppure chiave di 16 caratteri acquisita da
// activation-key.txt, vedi activation-key.php). Valido 24 ore.
function tokenValid(string $dir,string $input):bool{$p=$dir.'/activation.token';if(!is_file($p)||!validPrivate($p,0600)||filemtime($p)<time()-86400)return false;$token=trim(file_get_contents($p));if(preg_match('/^sha256:([a-f0-9]{64})$/D',$token,$m))return (strlen($input)===16||strlen($input)>=40)&&strlen($input)<=128&&hash_equals($m[1],hash('sha256',$input));return strlen($token)>=40&&strlen($token)<=128&&hash_equals($token,$input);}
/** Impronta SHA-256 del token di attivazione valido (in chiaro o già come impronta), null se manca o è scaduto. */
function activationDigest(string $dir):?string{$p=$dir.'/activation.token';if(!is_file($p)||!validPrivate($p,0600)||filemtime($p)<time()-86400)return null;$token=trim(file_get_contents($p));if(preg_match('/^sha256:([a-f0-9]{64})$/D',$token,$m))return $m[1];return strlen($token)>=40&&strlen($token)<=128?hash('sha256',$token):null;}
function authFingerprint(array $admin):string{return hash('sha256',json_encode([$admin['password_hash'],$admin['email'],$admin['totp_cipher']],JSON_THROW_ON_ERROR));}
function recoveryMatches(array $hashes,string $key):bool{if(count($hashes)<1||count($hashes)>8||!preg_match('/^(?:[a-f0-9]{32}|[a-f0-9]{64})$/D',$key))return false;$ok=false;foreach($hashes as $hash){if(is_string($hash)&&password_verify($key,$hash))$ok=true;}return $ok;}
function recoveryState(array $admin):string{return hash('sha256',authFingerprint($admin).$admin['recovery_hashes'].$admin['master_hash']);}
function hostingProof(string $dir,string $challenge,int $issued):bool{
 $path=$dir.'/master-recovery.token';clearstatcache(true,$path);
 if(!preg_match('/^[a-f0-9]{64}$/D',$challenge)||!is_file($path)||!validPrivate($path,0600)||filesize($path)>128)return false;
 $mtime=filemtime($path);if($mtime===false||$mtime<$issued||$mtime>time()+5||time()-$mtime>600)return false;
 $value=file_get_contents($path);return is_string($value)&&hash_equals($challenge,trim($value));
}
function recoveryDownload(string $username,string $key,string $master=''):never {
 header('Content-Type: text/plain; charset=UTF-8');
 header('Content-Disposition: attachment; filename="'.webCoreRecoveryFilename(WEB_CORE_ENVIRONMENT).'"');
 echo webCoreProjectName()." — ".webCoreEnvironmentLabel(WEB_CORE_ENVIRONMENT)."\nUtente: ".$username."\nData UTC: ".gmdate('c')."\nRecovery Key: ".$key."\n";
 echo $master!==''?"Master Recovery Key: ".$master."\n":"Master Recovery Key: conserva quella originale separatamente.\n";
 echo "Conservare offline in luogo protetto. Per recuperare MFA usa username, password e Recovery Key. La Master Recovery Key richiede anche la verifica del controllo dell’hosting.\n";exit;
}
function auditEvent(PDO $pdo,string $event,string $outcome):void{
 try{$q=$pdo->prepare('INSERT INTO twc_security_audit (created_at,event,outcome) VALUES (UTC_TIMESTAMP(),?,?)');$q->execute([$event,$outcome]);}catch(Throwable $e){error_log('TWC security audit unavailable');}
}
function registerSession(PDO $pdo,array $admin):void{
 $id=bin2hex(random_bytes(32));$q=$pdo->prepare('INSERT INTO twc_security_sessions (id,fingerprint,created_at,last_seen) VALUES (?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())');$q->execute([$id,authFingerprint($admin)]);$_SESSION['registry_id']=$id;
}
$view='locked';$message='';$codes=[];$master='';
try{
 umask(0077);
 if(!validPrivate($dir,0700)||!validPrivate(dirname($dir),0700)||!validPrivate($dir.'/config.php',0600))throw new RuntimeException('private');
 ob_start();
 try { $cfg=require $dir.'/config.php'; } finally { ob_end_clean(); }
 if(!is_array($cfg)||!is_array($cfg['database']??null))throw new RuntimeException('config');
 $db=$cfg['database'];
 $db=webCoreDatabaseConfig($cfg,$webCoreEnv);$pdo=webCorePdo($db);
 $sessions=$dir.'/sessions';if(!is_dir($sessions)&&!mkdir($sessions,0700))throw new RuntimeException('session');if(!validPrivate($sessions,0700))throw new RuntimeException('session');
 if(headers_sent()||session_status()!==PHP_SESSION_NONE)throw new RuntimeException('session state');
 if(ini_set('session.save_path',$sessions)===false||ini_set('session.use_strict_mode','1')===false||ini_set('session.use_only_cookies','1')===false||ini_set('session.use_trans_sid','0')===false||session_name(webCoreSessionName($webCoreEnv))===false||!session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict'])||!session_start()||session_status()!==PHP_SESSION_ACTIVE)throw new RuntimeException('session start');
 if(isset($_SESSION['seen'])&&(time()-$_SESSION['seen']>900||time()-($_SESSION['started']??0)>28800)){$_SESSION=[];session_regenerate_id(true);}
 $_SESSION['started']??=time();$_SESSION['seen']=time();$_SESSION['csrf']??=bin2hex(random_bytes(32));
 $pdo->exec("CREATE TABLE IF NOT EXISTS twc_admin (id TINYINT PRIMARY KEY, username VARCHAR(64) NOT NULL, email VARCHAR(254) NOT NULL, password_hash VARCHAR(255) NOT NULL, totp_cipher TEXT NOT NULL, last_step BIGINT NOT NULL, recovery_hashes TEXT NOT NULL, master_hash VARCHAR(255) NOT NULL, CONSTRAINT twc_single_admin CHECK (id=1)) ENGINE=InnoDB");
 $pdo->exec("CREATE TABLE IF NOT EXISTS twc_security_audit (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,created_at DATETIME NOT NULL,event VARCHAR(48) NOT NULL,outcome VARCHAR(16) NOT NULL,INDEX(created_at)) ENGINE=InnoDB");
 $pdo->exec("CREATE TABLE IF NOT EXISTS twc_security_sessions (id CHAR(64) PRIMARY KEY,fingerprint CHAR(64) NOT NULL,created_at DATETIME NOT NULL,last_seen DATETIME NOT NULL,INDEX(last_seen)) ENGINE=InnoDB");
 $pdo->exec("DELETE FROM twc_security_sessions WHERE last_seen < UTC_TIMESTAMP()-INTERVAL 15 MINUTE OR created_at < UTC_TIMESTAMP()-INTERVAL 8 HOUR");
 $pdo->exec("DELETE FROM twc_security_audit WHERE created_at < UTC_TIMESTAMP()-INTERVAL 30 DAY");
 $pdo->exec("CREATE TABLE IF NOT EXISTS twc_admin_profile (admin_id TINYINT PRIMARY KEY,first_name VARCHAR(100) NOT NULL DEFAULT '',last_name VARCHAR(100) NOT NULL DEFAULT '',phone VARCHAR(40) NOT NULL DEFAULT '',updated_at DATETIME NOT NULL, FOREIGN KEY(admin_id) REFERENCES twc_admin(id)) ENGINE=InnoDB");
 pendingAccountSchema($pdo);invitationSchema($pdo);operationalSchema($pdo);staffStateSchema($pdo);staffSessionSchema($pdo);staffSessionAuditSchema($pdo);staffProfileSchema($pdo);$pdo->exec("DELETE FROM twc_staff_sessions WHERE last_seen<UTC_TIMESTAMP()-INTERVAL 15 MINUTE OR created_at<UTC_TIMESTAMP()-INTERVAL 8 HOUR");
 $admin=$pdo->query('SELECT * FROM twc_admin WHERE id=1')->fetch(PDO::FETCH_ASSOC);
 nicknameSchema($pdo);
 // TPS Security — AntiSpam: verifica Turnstile lato server prima di login, recupero password e attivazione account
 // (amministratore e utenti operativi). Token accettati una sola volta. Servizi non attivi: nessun effetto.
 if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
  $tsr=tpsSecurityGuardPost($_POST,(string)($_SERVER['REMOTE_ADDR']??''));
  if($tsr&&!$tsr->allowed){auditEvent($pdo,'tps_security_'.$tsr->reason,'failure');$_SESSION['tps_security_block']=true;$back=(string)($_SERVER['REQUEST_URI']??'');header('Location: '.(preg_match('~^/backend/[A-Za-z0-9/._?=&%-]*$~D',$back)?$back:'./'),true,303);exit;}
  if($tsr&&$tsr->reason==='unavailable')auditEvent($pdo,'tps_security_unavailable','failure');
 }
 if($admin){$admin['nickname']=nicknameRead($pdo,'technical',1);operationalDispatch($pdo,$dir,$admin);}
 $keyFile=activationKeyImport(dirname(__DIR__),$dir,(bool)$admin);
 if(!$admin){
  if($keyFile!=='none')auditEvent($pdo,'activation_key_'.$keyFile,$keyFile==='imported'?'success':'failure');
  if($keyFile==='invalid')$message='Il file activation-key.txt non è valido: deve contenere solo una chiave di 16 caratteri, lettere e numeri, con almeno 8 caratteri diversi. Il file è stato cancellato: caricane uno nuovo.';
  if($keyFile==='expired')$message='Il file activation-key.txt è stato caricato da più di 24 ore ed è stato cancellato: caricane uno nuovo.';
  if($keyFile==='undeletable')$message='Il server non riesce a cancellare activation-key.txt: controlla i permessi del file, poi ricarica la pagina.';
 }
 $view=$admin?'login':(activationDigest($dir)!==null?'token':'locked');
 if($admin&&($_SESSION['auth']??false)===true&&(!is_string($_SESSION['auth_fingerprint']??null)||!hash_equals(authFingerprint($admin),$_SESSION['auth_fingerprint'])||!is_string($_SESSION['registry_id']??null))){
  $_SESSION=[];if(!session_regenerate_id(true))throw new RuntimeException('session rotate');$_SESSION=['csrf'=>bin2hex(random_bytes(32)),'started'=>time(),'seen'=>time()];
 }
 if($admin&&($_SESSION['auth']??false)===true){
  $q=$pdo->prepare('SELECT id FROM twc_security_sessions WHERE id=? AND fingerprint=? AND last_seen>=UTC_TIMESTAMP()-INTERVAL 15 MINUTE AND created_at>=UTC_TIMESTAMP()-INTERVAL 8 HOUR');$q->execute([$_SESSION['registry_id'],authFingerprint($admin)]);
  if(!$q->fetchColumn()){$_SESSION=[];if(!session_regenerate_id(true))throw new RuntimeException('session rotate');$_SESSION=['csrf'=>bin2hex(random_bytes(32)),'started'=>time(),'seen'=>time()];}
  else{$q=$pdo->prepare('UPDATE twc_security_sessions SET last_seen=UTC_TIMESTAMP() WHERE id=?');$q->execute([$_SESSION['registry_id']]);}
 }
 if($admin&&session_status()===PHP_SESSION_ACTIVE&&($_SESSION['auth']??false)===true){
  $hashes=json_decode($admin['recovery_hashes'],true,512,JSON_THROW_ON_ERROR);
  if(!is_array($hashes)||count($hashes)<1)throw new RuntimeException('recovery state');
  if(isset($_SESSION['recovery_pending'])){
   $pending=$_SESSION['recovery_pending'];
   if(($pending['until']??0)<time()||!hash_equals($admin['recovery_hashes'],$pending['expected']??'')){unset($_SESSION['recovery_pending']);}
  }
  $view=isset($_SESSION['recovery_pending'])?'recovery':(count($hashes)>1?'rotate':'dashboard');
 }
 if($admin&&$view==='login'&&isset($_SESSION['reset_pending'])){
  $reset=$_SESSION['reset_pending'];
  if(($reset['until']??0)<time()||!hash_equals(recoveryState($admin),$reset['state']??'')){unset($_SESSION['reset_pending']);}
  else{$view=isset($reset['step'])?'reset_save':'reset_mfa';}
 }
 if($admin&&$view==='login'&&isset($_SESSION['master_challenge'])){
  $challenge=$_SESSION['master_challenge'];if(($challenge['until']??0)<time()){unset($_SESSION['master_challenge']);}else{$view='master_proof';}
 }
 if(!$admin&&isset($_SESSION['enroll'])&&($_SESSION['enroll_until']??0)>time())$view='enroll';
 // TPS Plugin Runtime: i plugin attivi si caricano solo nel pannello tecnico autenticato.
 $twcRuntime=null;$twcRuntimeProblems=[];
 if($view==='dashboard'){require_once __DIR__.'/plugin-runtime.php';try{$twcRuntime=new TwcRuntime($dir,__DIR__.'/plugins',$pdo,(string)webCoreSiteDefinition()['version'],TWC_CORE_ACTIONS);$twcRuntimeProblems=$twcRuntime->boot();foreach($twcRuntimeProblems as $pid=>$why)auditEvent($pdo,'plugin_problem_'.$pid,'failure');}catch(Throwable $ex){error_log('TPS runtime unavailable '.get_class($ex));$twcRuntime=null;}}
 if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
  if(!is_string($_POST['csrf']??null)||!hash_equals($_SESSION['csrf'],$_POST['csrf']))throw new RuntimeException('csrf');
  $act=$_POST['action']??'';
  if($act==='logout'){if(isset($_SESSION['registry_id'])){$q=$pdo->prepare('DELETE FROM twc_security_sessions WHERE id=?');$q->execute([$_SESSION['registry_id']]);auditEvent($pdo,'logout','success');}$_SESSION=[];session_regenerate_id(true);header('Location: ./',true,303);exit;}
  if(!in_array($act,TWC_CORE_ACTIONS,true)&&!isset($twcRuntime?->actions[$act]))throw new RuntimeException('action');
  if($view==='dashboard'){
   $pluginAction=is_string($act)?($twcRuntime?->actions[$act]??null):null;
   $permission=$pluginAction?$pluginAction['permission']:(is_string($act)?backendActionPermission($act):null);
   if($permission===null||!($pluginAction?twcPluginAllowed(legacyBackendRole($admin),$permission):roleAllows(legacyBackendRole($admin),$permission))){auditEvent($pdo,'authorization_denied','failure');http_response_code(403);exit('Operazione non autorizzata.');}
  }
  if(in_array($act,['release_token_save','release_token_remove','release_start','release_refresh','release_pair'],true)){
   // Pubblicazione del software in produzione (backend/release/, sezione Staging): l'avvio richiede password e codice Authenticator.
   require_once __DIR__.'/release/release-http.php';
   $verified=false;
   if($act==='release_start'){
    limitAttempt($dir);
    $pw=$_POST['current_password']??null;$otp=$_POST['otp']??null;
    $step=is_string($pw)&&strlen($pw)<=256&&is_string($otp)&&password_verify($pw,$admin['password_hash'])?otpStep(unseal($admin['totp_cipher'],keyRead($dir)),$otp,(int)$admin['last_step']):null;
    if($step!==null){$q=$pdo->prepare('UPDATE twc_admin SET last_step=? WHERE id=1 AND last_step<? AND BINARY password_hash=BINARY ? AND BINARY totp_cipher=BINARY ?');$q->execute([$step,$step,$admin['password_hash'],$admin['totp_cipher']]);$verified=$q->rowCount()===1;}
   }
   $_SESSION['release_notice']=releaseAction($pdo,tpsRelease($dir),$dir,$act,preg_replace('/[^A-Za-z0-9_.@-]/','',(string)$admin['username'])?:'admin',$verified);header('Location: ./?section=staging'.(str_starts_with($act,'release_token_')?'&tab=opzioni':''),true,303);exit;
  }
  if(in_array($act,['promote_push','promote_link_save','promote_link_test','promote_link_remove'],true)){
   // Migrazione Staging → Live (backend/content/promote-http.php): pubblicazione via API firmata, collegamento del tecnico.
   require_once __DIR__.'/content/promote-http.php';
   // 10/12/2026 (decisione del titolare): dal pannello tecnico dello staging i contenuti non si sincronizzano più (sono di prova).
   if($act==='promote_push'&&!promoteIsProduction()){$_SESSION['promote_notice']='Sincronizzazione dei contenuti spenta sullo staging: passano in produzione solo le evoluzioni tecniche (Sync in produzione).';header('Location: ./?section=staging',true,303);exit;}
   $_SESSION['promote_notice']=promoteAction($pdo,$dir,promoteAuthor((string)$admin['username'],1),$act,true);header('Location: ./?section=staging'.(str_starts_with($act,'promote_link_')?'&tab=opzioni':''),true,303);exit;
  }
  if($act==='plugin_toggle'){
   // Interruttore dei plugin: un clic durante la sessione di gestione plugin (password + TOTP all'ingresso, 15 minuti di inattività).
   $notice='Sessione di gestione plugin scaduta: rientra con password e codice Authenticator.';$success=false;
   if(twcPluginSessionOpen()&&$twcRuntime){twcPluginSessionTouch();
    try{
     $pid=(string)($_POST['plugin_id']??'');if(!preg_match('/^[a-z][a-z0-9-]{2,62}$/D',$pid))throw new RuntimeException('plugin non valido');
     $status=$twcRuntime->plugins[$pid]['status']??'';$on=($_POST['to']??'')==='on';
     if(in_array($status,['core','suspended'],true)){$twcRuntime->setSuspended($pid,!$on);$notice=$on?'Plugin ripreso.':'Plugin sospeso: nessun effetto finché non lo riaccendi.';}
     elseif($on){if($status==='quarantined')$twcRuntime->release($pid);$twcRuntime->reenable($pid);$notice='Plugin riacceso.';}
     else{$twcRuntime->deactivate($pid);$notice='Plugin spento.';}
     $success=true;
    }catch(Throwable $ex){error_log('TPS plugin toggle failure '.get_class($ex));$notice='Operazione non riuscita: '.mb_substr($ex->getMessage(),0,200);}
   }
   auditEvent($pdo,'plugin_toggle'.(isset($pid)?'_'.$pid:''),$success?'success':'failure');$_SESSION['plugin_runtime_notice']=$notice;header('Location: ./?section=plugins#runtime',true,303);exit;
  }
  if(in_array($act,['plugin_activate','plugin_deactivate','plugin_update','plugin_release','plugin_unlock'],true)||$pluginAction){
   // TPS Plugin Runtime: ingresso nella gestione (password + TOTP), gestione nella sessione aperta, azioni dei plugin (password + TOTP se il plugin lo richiede).
   $needReauth=$act==='plugin_unlock'||($pluginAction&&$pluginAction['reauth']);$success=false;$notice='Autenticazione errata.';$authOk=!$needReauth;
   if(!$pluginAction&&$act!=='plugin_unlock'){$authOk=twcPluginSessionOpen();if($authOk)twcPluginSessionTouch();else $notice='Sessione di gestione plugin scaduta: rientra con password e codice Authenticator.';}
   if($needReauth){
    limitAttempt($dir);
    $pw=$_POST['current_password']??null;$otp=$_POST['otp']??null;
    $step=is_string($pw)&&strlen($pw)<=256&&is_string($otp)&&password_verify($pw,$admin['password_hash'])?otpStep(unseal($admin['totp_cipher'],keyRead($dir)),$otp,(int)$admin['last_step']):null;
    if($step!==null){$q=$pdo->prepare('UPDATE twc_admin SET last_step=? WHERE id=1 AND last_step<? AND BINARY password_hash=BINARY ? AND BINARY totp_cipher=BINARY ?');$q->execute([$step,$step,$admin['password_hash'],$admin['totp_cipher']]);$authOk=$q->rowCount()===1;}
   }
   // Se la riautenticazione di un'azione di plugin fallisce si torna comunque alla sezione del plugin (con l'avviso), non alla gestione plugin.
   $back=$pluginAction&&$twcRuntime?'./?section='.rawurlencode((string)array_key_first(array_filter($twcRuntime->sections,fn($s)=>$s['plugin']===$pluginAction['plugin'])) ?: 'plugins'):'./?section=plugins';
   // Il modulo può indicare la propria sezione (solo dello stesso plugin) e la scheda: si torna lì con l'avviso.
   $from=$_POST['section']??null;$fromTab=$_POST['tab']??null;
   if($pluginAction&&$twcRuntime&&is_string($from)&&($twcRuntime->sections[$from]['plugin']??null)===$pluginAction['plugin'])$back='./?section='.rawurlencode($from).(is_string($fromTab)&&preg_match('/^[a-z0-9-]{1,40}$/D',$fromTab)?'&tab='.$fromTab:'');
   if($authOk){
    try{
     if(!$twcRuntime)throw new RuntimeException('runtime non disponibile');
     if($pluginAction){
      $post=$_POST;unset($post['current_password'],$post['otp'],$post['csrf']);
      $notice=(string)$twcRuntime->run($pluginAction['plugin'],$pluginAction['handler'],$post,(string)($_SERVER['REMOTE_ADDR']??''));$success=true;
     }else{
      if($act==='plugin_unlock'){twcPluginSessionTouch();$notice='';$success=true;$back='./?section=plugins#runtime';throw new TwcUnlockDone();}
      $pid=(string)($_POST['plugin_id']??'');if(!preg_match('/^[a-z][a-z0-9-]{2,62}$/D',$pid))throw new RuntimeException('plugin non valido');
      if(in_array($act,['plugin_activate','plugin_update'],true)){
       if($act==='plugin_activate'&&($_POST['approve_capabilities']??'')!=='1')throw new RuntimeException('approva le capacità richieste dal plugin');
       // Backup del Core prima di attivare o aggiornare un plugin: se è configurato e non riesce, l'operazione si ferma.
       require_once __DIR__.'/backup/backup-core.php';
       if(bkpConfigured(bkpSettings($dir)))bkpRun($pdo,$dir,'preupdate',($act==='plugin_activate'?'attivazione':'aggiornamento').' plugin '.$pid,(string)$admin['username'],webCoreBrand().' backup - '.webCoreHost(WEB_CORE_ENVIRONMENT),WEB_CORE_ENVIRONMENT==='production'?dirname($dir).'/www/newsletter.sqlite':null,'bkpHttp');
       $act==='plugin_activate'?$twcRuntime->activate($pid):$twcRuntime->update($pid);
       $notice=$act==='plugin_activate'?'Plugin attivato.':'Plugin aggiornato.';
      }elseif($act==='plugin_deactivate'){$twcRuntime->deactivate($pid);$notice='Plugin disattivato.';}
      else{$twcRuntime->release($pid);$notice='Quarantena rimossa: il plugin resta disattivo finché non lo riattivi.';}
      $success=true;
     }
    }catch(TwcUnlockDone){}catch(Throwable $ex){error_log('TPS runtime action failure '.get_class($ex));$notice='Operazione non riuscita: '.mb_substr($ex->getMessage(),0,200);}
   }
   auditEvent($pdo,$act.(isset($pid)?'_'.$pid:''),$success?'success':'failure');$_SESSION['plugin_runtime_notice']=$notice;header('Location: '.$back,true,303);exit;
  }
  if(in_array($act,TPS_SECURITY_ACTIONS,true)){
   // TPS Security — AntiSpam: ogni modifica richiede password e codice Authenticator.
   limitAttempt($dir);
   $pw=$_POST['current_password']??null;$otp=$_POST['otp']??null;
   $step=is_string($pw)&&strlen($pw)<=256&&is_string($otp)&&password_verify($pw,$admin['password_hash'])?otpStep(unseal($admin['totp_cipher'],keyRead($dir)),$otp,(int)$admin['last_step']):null;
   $success=false;$notice='Autenticazione errata.';
   if($step!==null){
    $q=$pdo->prepare('UPDATE twc_admin SET last_step=? WHERE id=1 AND last_step<? AND BINARY password_hash=BINARY ? AND BINARY totp_cipher=BINARY ?');
    $q->execute([$step,$step,$admin['password_hash'],$admin['totp_cipher']]);
    if($q->rowCount()===1){
     try{$sec=tpsSecurity();if(!$sec||!function_exists('tpsSecurityAdminHandle'))throw new RuntimeException('modulo non disponibile');$notice=tpsSecurityAdminHandle($sec,$act,$_POST,(string)($_SERVER['REMOTE_ADDR']??''));$success=!str_contains($notice,'non ')&&!str_contains($notice,'Completa');}
     catch(Throwable $ex){error_log('TPS Security action failure '.get_class($ex));$notice='Operazione non riuscita: '.mb_substr($ex->getMessage(),0,200);}
    }
   }
   auditEvent($pdo,$act,$success?'success':'failure');$_SESSION['tps_security_notice']=$notice;header('Location: ./?section=security#tps-security',true,303);exit;
  }
  if(in_array($act,['backup_keys','backup_drive_save','backup_drive_connect','backup_now'],true)){
   // TPS Backup: ogni azione richiede password e codice Authenticator.
   limitAttempt($dir);require_once __DIR__.'/backup/backup-core.php';
   $pw=$_POST['current_password']??null;$otp=$_POST['otp']??null;
   $step=is_string($pw)&&strlen($pw)<=256&&is_string($otp)&&password_verify($pw,$admin['password_hash'])?otpStep(unseal($admin['totp_cipher'],keyRead($dir)),$otp,(int)$admin['last_step']):null;
   $success=false;$notice='Autenticazione errata.';
   if($step!==null){
    $q=$pdo->prepare('UPDATE twc_admin SET last_step=? WHERE id=1 AND last_step<? AND BINARY password_hash=BINARY ? AND BINARY totp_cipher=BINARY ?');
    $q->execute([$step,$step,$admin['password_hash'],$admin['totp_cipher']]);
    if($q->rowCount()===1){
     try{
      $bs=bkpSettings($dir);
      if($act==='backup_keys'){
       if(($bs['public_key']??'')!=='')throw new RuntimeException('chiave già presente');
       $pair=twcBackupKeypair();$bs['public_key']=$pair['public'];bkpSettingsSave($dir,$bs);auditEvent($pdo,$act,'success');
       header('Content-Type: text/plain; charset=UTF-8');header('Content-Disposition: attachment; filename="'.preg_replace('/[^A-Za-z0-9-]/','',webCoreProjectName()).'-'.(WEB_CORE_ENVIRONMENT==='production'?'Produzione':'Staging').'-Backup-Recovery.txt"');
       echo webCoreProjectName().' — chiave di ripristino dei backup ('.webCoreEnvironmentLabel(WEB_CORE_ENVIRONMENT).")\nData UTC: ".gmdate('c')."\nChiave: ".$pair['recovery']."\n\nServe per aprire i backup cifrati salvati su Google Drive. Il server non la conserva.\nConservala offline e in un luogo sicuro: chi la possiede, insieme a un archivio di backup, può leggerne il contenuto.\n";
       sodium_memzero($pair['recovery']);exit;
      }
      if($act==='backup_drive_save'){
       $cid=trim((string)($_POST['client_id']??''));$sec=trim((string)($_POST['oauth_secret']??''));
       if(!preg_match('/^[0-9]{6,30}-[a-z0-9]{10,64}\.apps\.googleusercontent\.com$/D',$cid)||!preg_match('/^[\x21-\x7e]{10,200}$/D',$sec))throw new RuntimeException('credenziali non valide');
       if(($bs['client_id']??'')!==$cid)unset($bs['refresh_token'],$bs['folder_id']);
       $bs['client_id']=$cid;$bs['oauth_secret']=$sec;bkpSettingsSave($dir,$bs);$notice='Credenziali Google salvate. Ora collega Google Drive.';
      }elseif($act==='backup_drive_connect'){
       if(($bs['client_id']??'')==='')throw new RuntimeException('credenziali mancanti');
       $_SESSION['backup_auth_url']=['url'=>bkpOauthStart($dir,$bs['client_id'],webCoreHost(WEB_CORE_ENVIRONMENT)),'until'=>time()+600];
       $notice='Apri il link "Apri Google e autorizza" e scegli l’account Google dove salvare i backup.';
      }else{
       $reason=trim((string)($_POST['reason']??''));if(mb_strlen($reason)<3||mb_strlen($reason)>200)throw new RuntimeException('motivo');
       $r=bkpRun($pdo,$dir,'manual',$reason,(string)$admin['username'],webCoreBrand().' backup - '.webCoreHost(WEB_CORE_ENVIRONMENT),WEB_CORE_ENVIRONMENT==='production'?dirname($dir).'/www/newsletter.sqlite':null,'bkpHttp');
       $notice='Backup riuscito e verificato su Google Drive ('.number_format($r['bytes']/1024,0,',','.').' KB).';
      }
      $success=true;
     }catch(Throwable $ex){error_log('TPS backup action failure '.get_class($ex));$notice='Operazione non riuscita: '.mb_substr($ex->getMessage(),0,200);}
    }
   }
   auditEvent($pdo,$act,$success?'success':'failure');$_SESSION['backup_notice']=$notice;header('Location: ./?section=backup',true,303);exit;
  }
  if(in_array($act,['plugin_prepare','plugin_install','plugin_remove'],true)){
   // Pacchetti: solo nella sessione di gestione plugin aperta (password + TOTP all'ingresso della sezione).
   $_GET['section']='plugins';
   $success=false;$notice='Sessione di gestione plugin scaduta: rientra con password e codice Authenticator.';
   if(twcPluginSessionOpen()){
    twcPluginSessionTouch();
    {
     try{
      $root=$dir.'/plugins';
      if($act==='plugin_prepare'){twcPluginPrepareStorage($root);$notice='Cartella privata plugin predisposta.';}
      elseif($act==='plugin_remove'){
       if(($_POST['confirm']??null)!=='yes')throw new RuntimeException('confirmation');
       $rid=twcPluginId($_POST['plugin_id']??null);$rpath=__DIR__.'/plugins/'.$rid;
       if(is_file($rpath.'/.twc-state.json')&&!is_file($rpath.'/.twc-files.json')&&!empty($twcRuntime)&&($twcRuntime->plugins[$rid]['status']??'')!=='active'){twcPluginDeleteTree($rpath);}
       else twcPluginRemoveDisabled($root,$rid);
       $notice='Plugin non attivo rimosso.';
      }else{
       $pubFile=$dir.'/plugins-signing-public.key';
       if(!is_file($pubFile)||is_link($pubFile)||!is_readable($pubFile))throw new RuntimeException('trusted signing key absent');
       $upload=$_FILES['plugin_zip']??null;
       if(!is_array($upload)||($upload['error']??null)!==UPLOAD_ERR_OK||!is_uploaded_file($upload['tmp_name'])||($upload['size']??0)>TWC_PLUGIN_MAX_ZIP)throw new RuntimeException('upload');
       $public=trim(file_get_contents($pubFile));
       $meta=twcPluginInstallZip($root,$upload['tmp_name'],(string)($_POST['plugin_signature']??''),$public);
       // Tutti i plugin stanno nella cartella del sito backend/plugins/<id>/ (rimovibili via FTP o File Manager di cPanel).
       $pid=$meta['manifest']['id'];$target=__DIR__.'/plugins/'.$pid;
       if(!is_dir(__DIR__.'/plugins')&&!mkdir(__DIR__.'/plugins',0755))throw new RuntimeException('plugins dir');
       if(file_exists($target)){twcPluginDeleteTree($root.'/disabled/'.$pid);throw new RuntimeException('esiste già un plugin con questo id');}
       if(!rename($root.'/disabled/'.$pid,$target))throw new RuntimeException('plugin move');
       $notice='Pacchetto verificato e installato in stato inattivo in backend/plugins/'.$pid.'.';
      }
      $success=true;
     }catch(Throwable $ex){error_log('TWC plugin management failure '.get_class($ex));$notice='Operazione plugin non riuscita. Controlla le condizioni di sicurezza e il pacchetto.';}
    }
   }
   auditEvent($pdo,$act,$success?'success':'failure');$_SESSION['plugin_notice']=$notice;header('Location: ./?section=plugins',true,303);exit;
  }
  if(!in_array($act,['download','confirm_recovery','mfa_cancel','reset_download','reset_cancel','master_cancel'],true))limitAttempt($dir);
  if(in_array($act,['invite_save','invite_send','invite_save_send','invite_revoke'],true)&&$admin&&$view==='dashboard'){
   $_GET['section']='users';$id=filter_var($_POST['account_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
   $pw=$_POST['current_password']??null;$otp=$_POST['otp']??null;
   $step=is_string($pw)&&strlen($pw)<=256&&is_string($otp)&&password_verify($pw,$admin['password_hash'])?otpStep(unseal($admin['totp_cipher'],keyRead($dir)),$otp,(int)$admin['last_step']):null;
   if(!$id||$step===null){$_SESSION['auth_error']=true;$message='Autenticazione errata.';}
   else{
    $url=null;$recipient=null;
    try{
     $pdo->beginTransaction();
     $q=$pdo->prepare('UPDATE twc_admin SET last_step=? WHERE id=1 AND last_step<? AND BINARY password_hash=BINARY ? AND BINARY totp_cipher=BINARY ? AND BINARY email=BINARY ?');$q->execute([$step,$step,$admin['password_hash'],$admin['totp_cipher'],$admin['email']]);if($q->rowCount()!==1)throw new RuntimeException('credentials changed');
     $q=$pdo->prepare("SELECT id,username,email FROM twc_pending_accounts WHERE id=? AND role_id='operational_admin' FOR UPDATE");$q->execute([$id]);$account=$q->fetch(PDO::FETCH_ASSOC);if(!$account||operationalFind($pdo,$id))throw new RuntimeException('account missing or active');
     if(in_array($act,['invite_save','invite_save_send'],true))invitationEdit($pdo,$admin,$id,['username'=>$_POST['new_username']??null,'email'=>$_POST['new_email']??null,'role'=>'operational_admin']);
     if($act==='invite_revoke'){$q=$pdo->prepare('DELETE FROM twc_account_invites WHERE account_id=?');$q->execute([$id]);}
     if(in_array($act,['invite_send','invite_save_send'],true)){
      $q=$pdo->prepare('SELECT email FROM twc_pending_accounts WHERE id=?');$q->execute([$id]);$recipient=$q->fetchColumn();
      $url=invitationIssue($pdo,$id,$recipient,$activationBase);
     }
     $pdo->commit();$message='Modifica registrata.';
     if($url!==null){
      $hash=hash('sha256',substr($url,-64));$delivery='failed';
      try{$cfg=smtpLoad($dir);if(!$cfg)throw new RuntimeException('smtp missing');smtpSendText($cfg,$recipient,'Attivazione account - '.webCoreProjectName(),"Invito personale valido 24 ore. Apri il link per attivare il tuo account:\n".$url."\nNon inoltrare questo messaggio.");$delivery='accepted';$message='Invito inviato a '.$recipient.'. Il server SMTP ha accettato il messaggio.';}catch(Throwable $ex){$message='Invio non riuscito: '.smtpSafeError($ex);}
      $q=$pdo->prepare("UPDATE twc_account_invites SET delivery=?,expires_at=IF(?='failed',UTC_TIMESTAMP(),expires_at) WHERE account_id=? AND token_hash=?");$q->execute([$delivery,$delivery,$id,$hash]);
      auditEvent($pdo,$act,$delivery==='accepted'?'success':'failure');$_SESSION['invite_notice']=['success'=>$delivery==='accepted','message'=>$message];header('Location: ./?section=users',true,303);exit;
     }else{auditEvent($pdo,$act,'success');}
    }catch(Throwable $ex){if($pdo->inTransaction())$pdo->rollBack();auditEvent($pdo,$act,'failure');$message='Operazione non riuscita. Verifica dati e account.';}
   }
  }elseif($act==='operational_provision'&&$admin&&$view==='dashboard'){
   $_GET['section']='users';unset($_GET['edit']);$pw=$_POST['current_password']??null;$otp=$_POST['otp']??null;
   $step=is_string($pw)&&strlen($pw)<=256&&is_string($otp)&&password_verify($pw,$admin['password_hash'])?otpStep(unseal($admin['totp_cipher'],keyRead($dir)),$otp,(int)$admin['last_step']):null;
   if($step===null){auditEvent($pdo,'operational_provision','failure');$_SESSION['auth_error']=true;$message='Autenticazione errata.';}
   else{
    $pdo->beginTransaction();
    try{$q=$pdo->prepare('UPDATE twc_admin SET last_step=? WHERE id=1 AND last_step<? AND BINARY password_hash=BINARY ? AND BINARY totp_cipher=BINARY ? AND BINARY email=BINARY ?');$q->execute([$step,$step,$admin['password_hash'],$admin['totp_cipher'],$admin['email']]);if($q->rowCount()!==1)throw new RuntimeException('credentials changed');provisionOperational($pdo,$admin,['username'=>$_POST['new_username']??null,'email'=>$_POST['new_email']??null,'role'=>'operational_admin']);$pdo->commit();auditEvent($pdo,'operational_provision','success');$_SESSION['users_notice']='Amministratore Operativo registrato, in attesa di attivazione.';header('Location: ./?section=users',true,303);exit;}
    catch(Throwable $ex){if($pdo->inTransaction())$pdo->rollBack();auditEvent($pdo,'operational_provision','failure');$message=(!is_string($_POST['new_username']??null)||!preg_match('/^[A-Za-z0-9_.-]{3,64}$/D',$_POST['new_username']))?TWC_USERNAME_ERROR:'Creazione non riuscita: controlla username, email e che non esista già un Amministratore Operativo.';}
   }
  }elseif($act==='admin_profile_save'&&$admin&&$view==='dashboard'){
   $fields=[];$valid=true;
   foreach(['first_name'=>100,'last_name'=>100,'phone'=>40] as $k=>$max){$val=$_POST[$k]??null;if(!is_string($val)||!mb_check_encoding($val,'UTF-8')||mb_strlen($val)>$max||preg_match('/[\x00-\x1f\x7f]/',$val)){$valid=false;break;}$fields[$k]=trim($val);}
   try{$nickname=nicknameInput($_POST['nickname']??'');}catch(InvalidArgumentException $ex){$valid=false;}
   if($valid){$pdo->beginTransaction();try{$q=$pdo->prepare('INSERT INTO twc_admin_profile (admin_id,first_name,last_name,phone,updated_at) VALUES (1,?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE first_name=?,last_name=?,phone=?,updated_at=UTC_TIMESTAMP()');$q->execute([$fields['first_name'],$fields['last_name'],$fields['phone'],$fields['first_name'],$fields['last_name'],$fields['phone']]);nicknameSave($pdo,'technical',1,$nickname);$pdo->commit();}catch(Throwable $ex){if($pdo->inTransaction())$pdo->rollBack();throw $ex;}auditEvent($pdo,'admin_profile_save','success');$_SESSION['users_notice']='Anagrafica aggiornata.';header('Location: ./?section=users&edit=admin',true,303);exit;}
   auditEvent($pdo,'admin_profile_save','failure');$message='Dati anagrafici non validi.';
  }elseif(in_array($act,['smtp_save','smtp_test'],true)&&$admin&&$view==='dashboard'){
   $smtpDraft=[];$smtpSent=false;$smtpOutcome=null;
   try{
    if($act==='smtp_save'){
     $input=[];foreach(['host','port','username','password','from','reply','sender_name'] as $k){$input[$k]=$_POST['smtp_'.$k]??($k==='sender_name'?'':null);if($k!=='password'&&is_string($input[$k])){$input[$k]=trim($input[$k]);$smtpDraft[$k]=substr($input[$k],0,254);}}
     if($input['password']===''){$previous=smtpLoad($dir);$input['password']=$previous['password']??'';if($previous&&(strtolower((string)$input['host'])!==$previous['host']||$input['username']!==$previous['username']||$input['port']!==$previous['port']))throw new InvalidArgumentException('new password required');}
     $validated=smtpValidate($input);
     smtpTest($validated,$admin['email']);$smtpSent=true;
     smtpSave($dir,$validated);
     if(smtpLoad($dir)!==$validated)throw new RuntimeException('smtp config');
     $smtpDraft=[];$message='Il server SMTP ha accettato il messaggio di prova. Configurazione salvata e riletta correttamente. Verifica la ricezione nella casella amministratore.';
    }else{$smtp=smtpLoad($dir);if(!$smtp)throw new RuntimeException('smtp missing');smtpTest($smtp,$admin['email']);$message='Il server SMTP ha accettato il messaggio di prova. Verifica la ricezione nella casella amministratore.';}
    $smtpOutcome=['success'=>true,'title'=>$act==='smtp_save'?'Configurazione SMTP salvata':'Email di prova inviata','message'=>$message];auditEvent($pdo,$act,'success');
   }catch(Throwable $ex){auditEvent($pdo,$act,'failure');$message=($act==='smtp_test'?'Invio email di prova non riuscito. ':($smtpSent?'Test accettato, ma salvataggio non confermato. ':'Test o validazione non riusciti: nessuna nuova configurazione salvata. ')).smtpSafeError($ex);$smtpOutcome=['success'=>false,'title'=>$act==='smtp_test'?'Invio email di prova non riuscito':($smtpSent?'Salvataggio SMTP non confermato':'Configurazione SMTP non salvata'),'message'=>$message];}
   // Test uses the already saved configuration. Redirect prevents duplicate mail on refresh.
   if($act==='smtp_test'||$smtpOutcome['success']){$_SESSION['smtp_outcome']=$smtpOutcome;header('Location: ./?section=smtp',true,303);exit;}
  }elseif($act==='revoke_others'&&$admin&&$view==='dashboard'){
   $pw=$_POST['current_password']??null;$otp=$_POST['otp']??null;
   $step=is_string($pw)&&strlen($pw)<=256&&is_string($otp)&&password_verify($pw,$admin['password_hash'])?otpStep(unseal($admin['totp_cipher'],keyRead($dir)),$otp,(int)$admin['last_step']):null;
   if($step===null){auditEvent($pdo,'revoke_sessions','failure');$_SESSION['auth_error']=true;$message='Autenticazione errata.';}
   else{
    $pdo->beginTransaction();
    try{$q=$pdo->prepare('UPDATE twc_admin SET last_step=? WHERE id=1 AND last_step<? AND BINARY password_hash=BINARY ? AND BINARY totp_cipher=BINARY ? AND BINARY email=BINARY ?');$q->execute([$step,$step,$admin['password_hash'],$admin['totp_cipher'],$admin['email']]);if($q->rowCount()!==1)throw new RuntimeException('credentials changed');$q=$pdo->prepare('DELETE FROM twc_security_sessions WHERE id<>?');$q->execute([$_SESSION['registry_id']]);$pdo->commit();}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    auditEvent($pdo,'revoke_sessions','success');$message='Altre sessioni revocate.';
   }
  }elseif($act==='master_cancel'&&$view==='master_proof'){
   unset($_SESSION['master_challenge']);header('Location: ./',true,303);exit;
  }elseif($act==='master_begin'&&$admin&&$view==='login'){
   if(!session_regenerate_id(true))throw new RuntimeException('session rotate');
   $_SESSION=['csrf'=>bin2hex(random_bytes(32)),'started'=>time(),'seen'=>time(),'master_challenge'=>['value'=>bin2hex(random_bytes(32)),'issued'=>time(),'until'=>time()+600]];
   header('Location: ./',true,303);exit;
  }elseif($act==='master_proof'&&$admin&&$view==='master_proof'){
   $user=$_POST['username']??null;$masterInput=$_POST['master_key']??null;$pw=$_POST['new_password']??null;
   if(!is_string($user)||!hash_equals($admin['username'],$user)||!is_string($masterInput)||!preg_match('/^[a-f0-9]{64}$/D',$masterInput)||!is_string($pw)||strlen($pw)>256||mb_strlen($pw)<15||$pw!==($_POST['confirm_password']??null)||!hostingProof($dir,$challenge['value'],$challenge['issued'])||!password_verify($masterInput,$admin['master_hash'])){
    auditEvent($pdo,'master_proof','failure');$_SESSION['auth_error']=true;$message='Autenticazione errata.';
   }else{
    $lock=fopen($dir.'/master-proof.lock','c+');if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('proof lock');
    try{
     if(!hostingProof($dir,$challenge['value'],$challenge['issued'])||!unlink($dir.'/master-recovery.token'))throw new RuntimeException('proof consumed');
     if(!session_regenerate_id(true))throw new RuntimeException('session rotate');
     $_SESSION=['csrf'=>bin2hex(random_bytes(32)),'started'=>time(),'seen'=>time(),'reset_pending'=>['secret'=>bin2hex(random_bytes(20)),'state'=>recoveryState($admin),'until'=>time()+600,'master_mode'=>true,'password_hash'=>password_hash($pw,PASSWORD_ARGON2ID)]];
    }finally{flock($lock,LOCK_UN);fclose($lock);}
    auditEvent($pdo,'master_proof','success');header('Location: ./',true,303);exit;
   }
  }elseif($act==='reset_cancel'&&$admin&&in_array($view,['login','reset_mfa','reset_save'],true)){
   unset($_SESSION['reset_pending']);header('Location: ./',true,303);exit;
  }elseif($act==='password_reset_begin'&&$admin&&$view==='login'){
   $user=$_POST['username']??null;$rk=$_POST['recovery_key']??null;$otp=$_POST['otp']??null;$pw=$_POST['new_password']??null;
   $hashes=json_decode($admin['recovery_hashes'],true,512,JSON_THROW_ON_ERROR);
   $ok=is_string($user)&&hash_equals($admin['username'],$user)&&is_string($rk)&&is_array($hashes)&&is_string($pw)&&strlen($pw)<=256&&mb_strlen($pw)>=15&&$pw===($_POST['confirm_password']??null)&&recoveryMatches($hashes,trim($rk));
   $step=$ok&&is_string($otp)?otpStep(unseal($admin['totp_cipher'],keyRead($dir)),$otp,(int)$admin['last_step']):null;
   if($step===null){auditEvent($pdo,'password_recovery','failure');$_SESSION['auth_error']=true;$message='Autenticazione errata.';}
   else{
    $q=$pdo->prepare('UPDATE twc_admin SET last_step=? WHERE id=1 AND last_step<? AND BINARY password_hash=BINARY ? AND BINARY email=BINARY ? AND BINARY totp_cipher=BINARY ? AND BINARY recovery_hashes=BINARY ? AND BINARY master_hash=BINARY ?');
    $q->execute([$step,$step,$admin['password_hash'],$admin['email'],$admin['totp_cipher'],$admin['recovery_hashes'],$admin['master_hash']]);
    if($q->rowCount()!==1)throw new RuntimeException('recovery changed');
    if(!session_regenerate_id(true))throw new RuntimeException('session rotate');
    $_SESSION=['csrf'=>bin2hex(random_bytes(32)),'started'=>time(),'seen'=>time(),'reset_pending'=>['password_only'=>true,'password_hash'=>password_hash($pw,PASSWORD_ARGON2ID),'state'=>recoveryState($admin),'until'=>time()+600,'step'=>$step,'key'=>bin2hex(random_bytes(32)),'downloaded'=>false]];
    header('Location: ./',true,303);exit;
   }
  }elseif($act==='reset_begin'&&$admin&&$view==='login'){
   $user=$_POST['username']??null;$pw=$_POST['password']??null;$rk=$_POST['recovery_key']??null;
   $hashes=json_decode($admin['recovery_hashes'],true,512,JSON_THROW_ON_ERROR);
   if(is_string($user)&&is_string($pw)&&strlen($pw)<=256&&is_string($rk)&&hash_equals($admin['username'],$user)&&password_verify($pw,$admin['password_hash'])&&is_array($hashes)&&recoveryMatches($hashes,trim($rk))){
    if(!session_regenerate_id(true))throw new RuntimeException('session rotate');
    $_SESSION=['csrf'=>bin2hex(random_bytes(32)),'started'=>time(),'seen'=>time(),'reset_pending'=>['secret'=>bin2hex(random_bytes(20)),'state'=>recoveryState($admin),'until'=>time()+600]];
    header('Location: ./',true,303);exit;
   }
   auditEvent($pdo,'recovery_proof','failure');$_SESSION['auth_error']=true;$message='Autenticazione errata.';
  }elseif($act==='reset_verify'&&$admin&&$view==='reset_mfa'){
   $otp=$_POST['new_otp']??null;$step=is_string($otp)?otpStep(hex2bin($reset['secret']),$otp):null;
   if($step===null){auditEvent($pdo,'recovery_totp','failure');$_SESSION['auth_error']=true;$message='Autenticazione errata.';}
   else{
    $_SESSION['reset_pending']['step']=$step;
    $_SESSION['reset_pending']['key']=bin2hex(random_bytes(32));
    if(!empty($reset['master_mode']))$_SESSION['reset_pending']['master']=bin2hex(random_bytes(32));
    $_SESSION['reset_pending']['downloaded']=false;
    header('Location: ./',true,303);exit;
   }
  }elseif($act==='reset_download'&&$admin&&$view==='reset_save'){
   $_SESSION['reset_pending']['downloaded']=true;
   recoveryDownload($admin['username'],$reset['key'],$reset['master']??'');
  }elseif($act==='reset_commit'&&$admin&&$view==='reset_save'){
   if(!($reset['downloaded']??false)||($_POST['saved']??'')!=='yes'){$message='Scarica la nuova chiave e conferma il salvataggio.';}
   else{
    if(!empty($reset['password_only'])){
     $q=$pdo->prepare('UPDATE twc_admin SET password_hash=?,recovery_hashes=? WHERE id=1 AND BINARY password_hash=BINARY ? AND BINARY email=BINARY ? AND BINARY totp_cipher=BINARY ? AND BINARY recovery_hashes=BINARY ? AND BINARY master_hash=BINARY ?');
     $q->execute([$reset['password_hash'],json_encode([password_hash($reset['key'],PASSWORD_ARGON2ID)],JSON_THROW_ON_ERROR),$admin['password_hash'],$admin['email'],$admin['totp_cipher'],$admin['recovery_hashes'],$admin['master_hash']]);
    }else{
    $q=$pdo->prepare('UPDATE twc_admin SET password_hash=?,totp_cipher=?,last_step=?,recovery_hashes=?,master_hash=? WHERE id=1 AND BINARY password_hash=BINARY ? AND BINARY email=BINARY ? AND BINARY totp_cipher=BINARY ? AND BINARY recovery_hashes=BINARY ? AND BINARY master_hash=BINARY ?');
    $q->execute([$reset['password_hash']??$admin['password_hash'],seal(hex2bin($reset['secret']),keyRead($dir)),$reset['step'],json_encode([password_hash($reset['key'],PASSWORD_ARGON2ID)],JSON_THROW_ON_ERROR),!empty($reset['master_mode'])?password_hash($reset['master'],PASSWORD_ARGON2ID):$admin['master_hash'],$admin['password_hash'],$admin['email'],$admin['totp_cipher'],$admin['recovery_hashes'],$admin['master_hash']]);}
    if($q->rowCount()!==1)throw new RuntimeException('recovery changed');
    auditEvent($pdo,!empty($reset['password_only'])?'password_recovery':(!empty($reset['master_mode'])?'master_recovery':'recovery'),'success');$_SESSION=[];if(!session_regenerate_id(true))throw new RuntimeException('session rotate');
    $_SESSION=['csrf'=>bin2hex(random_bytes(32)),'started'=>time(),'seen'=>time(),'profile_notice'=>true];
    header('Location: ./',true,303);exit;
   }
  }elseif($act==='mfa_cancel'&&$admin&&$view==='dashboard'){
   unset($_SESSION['mfa_pending']);header('Location: ./?section=users&edit=admin',true,303);exit;
  }elseif($act==='mfa_begin'&&$admin&&$view==='dashboard'){
   $pw=$_POST['current_password']??null;$otp=$_POST['otp']??null;
   $step=is_string($pw)&&strlen($pw)<=256&&is_string($otp)&&password_verify($pw,$admin['password_hash'])?otpStep(unseal($admin['totp_cipher'],keyRead($dir)),$otp,(int)$admin['last_step']):null;
   if($step===null){$_SESSION['auth_error']=true;$message='Autenticazione errata.';}
   else{
    $q=$pdo->prepare('UPDATE twc_admin SET last_step=? WHERE id=1 AND last_step<? AND BINARY password_hash=BINARY ? AND BINARY totp_cipher=BINARY ? AND BINARY email=BINARY ?');
    $q->execute([$step,$step,$admin['password_hash'],$admin['totp_cipher'],$admin['email']]);
    if($q->rowCount()!==1)throw new RuntimeException('mfa changed');
    $_SESSION['mfa_pending']=['secret'=>bin2hex(random_bytes(20)),'until'=>time()+600,'fingerprint'=>authFingerprint($admin)];
    header('Location: ./?section=users&edit=admin',true,303);exit;
   }
  }elseif($act==='mfa_finish'&&$admin&&$view==='dashboard'){
   $pendingMfa=$_SESSION['mfa_pending']??null;$otp=$_POST['new_otp']??null;
   if(!is_array($pendingMfa)||($pendingMfa['until']??0)<time()||!hash_equals(authFingerprint($admin),$pendingMfa['fingerprint']??'')){unset($_SESSION['mfa_pending']);$message='Configurazione scaduta. Ripeti la verifica.';}
   else{
    $secret=hex2bin($pendingMfa['secret']);$step=is_string($otp)?otpStep($secret,$otp):null;
    if($step===null){$_SESSION['auth_error']=true;$message='Autenticazione errata.';}
    else{
     $q=$pdo->prepare('UPDATE twc_admin SET totp_cipher=?,last_step=? WHERE id=1 AND BINARY password_hash=BINARY ? AND BINARY totp_cipher=BINARY ? AND BINARY email=BINARY ?');
     $q->execute([seal($secret,keyRead($dir)),$step,$admin['password_hash'],$admin['totp_cipher'],$admin['email']]);
     if($q->rowCount()!==1)throw new RuntimeException('mfa changed');
     auditEvent($pdo,'mfa_change','success');$_SESSION=[];if(!session_regenerate_id(true))throw new RuntimeException('session rotate');
     $_SESSION=['csrf'=>bin2hex(random_bytes(32)),'started'=>time(),'seen'=>time(),'profile_notice'=>true];
     header('Location: ./',true,303);exit;
    }
   }
  }elseif(in_array($act,['change_password','change_email'],true)&&$admin&&$view==='dashboard'){
   $current=$_POST['current_password']??null;$otp=$_POST['otp']??null;
   $new=$_POST['new_password']??null;$email=$_POST['new_email']??null;
   $valid=$act==='change_password'?(is_string($new)&&strlen($new)<=256&&mb_strlen($new)>=15&&$new===($_POST['confirm_password']??null)):(is_string($email)&&strlen($email)<=254&&filter_var($email,FILTER_VALIDATE_EMAIL)!==false&&$email!==$admin['email']);
   $step=$valid&&is_string($current)&&strlen($current)<=256&&is_string($otp)&&password_verify($current,$admin['password_hash'])?otpStep(unseal($admin['totp_cipher'],keyRead($dir)),$otp,(int)$admin['last_step']):null;
   if($step===null){$_SESSION['auth_error']=true;$message='Autenticazione errata.';}
   else{
    $hash=$act==='change_password'?password_hash($new,PASSWORD_ARGON2ID):$admin['password_hash'];
    $nextEmail=$act==='change_email'?$email:$admin['email'];
    $q=$pdo->prepare('UPDATE twc_admin SET password_hash=?,email=?,last_step=? WHERE id=1 AND last_step<? AND BINARY password_hash=BINARY ? AND BINARY email=BINARY ? AND BINARY totp_cipher=BINARY ?');
    $q->execute([$hash,$nextEmail,$step,$step,$admin['password_hash'],$admin['email'],$admin['totp_cipher']]);
    if($q->rowCount()!==1)throw new RuntimeException('profile changed');
    auditEvent($pdo,$act,'success');$_SESSION=[];if(!session_regenerate_id(true))throw new RuntimeException('session rotate');
    $_SESSION=['csrf'=>bin2hex(random_bytes(32)),'started'=>time(),'seen'=>time(),'profile_notice'=>true];
    header('Location: ./',true,303);exit;
   }
  }elseif($act==='rotate'&&$admin&&$view==='rotate'){
   $pw=(string)($_POST['password']??'');
   $step=password_verify($pw,$admin['password_hash'])?otpStep(unseal($admin['totp_cipher'],keyRead($dir)),(string)($_POST['otp']??''),(int)$admin['last_step']):null;
   if($step!==null){
    $q=$pdo->prepare('UPDATE twc_admin SET last_step=? WHERE id=1 AND last_step<? AND BINARY recovery_hashes=BINARY ?');
    $q->execute([$step,$step,$admin['recovery_hashes']]);
    if($q->rowCount()===1){
     $_SESSION['recovery_pending']=['key'=>bin2hex(random_bytes(32)),'master'=>'','expected'=>$admin['recovery_hashes'],'until'=>time()+600,'downloaded'=>false,'new'=>false];$view='recovery';
    }else{$message='Richiesta già utilizzata. Riprova.';}
   }else{$_SESSION['auth_error']=true;$message='Autenticazione errata.';}
  }elseif($act==='download'&&$admin&&$view==='recovery'){
   $_SESSION['recovery_pending']['downloaded']=true;
   recoveryDownload($admin['username'],$pending['key'],$pending['master']);
  }elseif($act==='confirm_recovery'&&$admin&&$view==='recovery'){
   if(!($pending['downloaded']??false)||($_POST['saved']??'')!=='yes'){$message='Scarica il file e conferma il salvataggio.';}
   else{
    if(!$pending['new']){
     $newHashes=json_encode([password_hash($pending['key'],PASSWORD_ARGON2ID)],JSON_THROW_ON_ERROR);
     $q=$pdo->prepare('UPDATE twc_admin SET recovery_hashes=? WHERE id=1 AND BINARY recovery_hashes=BINARY ?');
     $q->execute([$newHashes,$pending['expected']]);
     if($q->rowCount()!==1)throw new RuntimeException('recovery changed');
    }
    unset($_SESSION['recovery_pending']);header('Location: ./',true,303);exit;
   }
  }elseif($act==='token'&&!$admin&&tokenValid($dir,(string)($_POST['token']??''))){
   session_regenerate_id(true);$_SESSION['enroll']=bin2hex(random_bytes(20));$_SESSION['enroll_until']=time()+600;$_SESSION['token_digest']=hash('sha256',(string)$_POST['token']);$view='enroll';
  }elseif($act==='enroll'&&!$admin&&$view==='enroll'){
   $user=(string)($_POST['username']??'');$email=(string)($_POST['email']??'');$pw=(string)($_POST['password']??'');$secret=hex2bin($_SESSION['enroll']);$step=otpStep($secret,(string)($_POST['otp']??''));
   $p=$dir.'/activation.token';$digest=activationDigest($dir);
   $enrollError=match(true){
    $digest===null||!hash_equals((string)$_SESSION['token_digest'],$digest)=>'Chiave di attivazione scaduta o già usata. Carica un nuovo file activation-key.txt e ricarica la pagina.',
    !preg_match('/^[A-Za-z0-9_.-]{3,64}$/D',$user)=>TWC_USERNAME_ERROR,
    !filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>254=>'Email non valida.',
    mb_strlen($pw)<15||strlen($pw)>256=>'La password deve avere almeno 15 caratteri.',
    $pw!==($_POST['confirm']??null)=>'Le due password non coincidono.',
    $step===null=>'Codice Authenticator non valido: inserisci il codice attuale a 6 cifre. Se il problema continua, controlla che l\'ora del telefono sia automatica.',
    default=>null};
   if($enrollError!==null){$message=$enrollError;}
   else{
    $lock=fopen($dir.'/activation.lock','c+');if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('lock');
    try{
     if($pdo->query('SELECT COUNT(*) FROM twc_admin')->fetchColumn()!=0||activationDigest($dir)!==$digest)throw new RuntimeException('used');
     $path=$dir.'/app.key';if(!is_file($path)){$fp=fopen($path,'xb');if(!$fp)throw new RuntimeException('key');try{if(fwrite($fp,random_bytes(32))!==32)throw new RuntimeException('key');}finally{fclose($fp);}chmod($path,0600);}
     $key=keyRead($dir);$code=bin2hex(random_bytes(32));$hashes=[password_hash($code,PASSWORD_ARGON2ID)];$encodedHashes=json_encode($hashes,JSON_THROW_ON_ERROR);
     $master=bin2hex(random_bytes(32));
     $q=$pdo->prepare('INSERT INTO twc_admin (id,username,email,password_hash,totp_cipher,last_step,recovery_hashes,master_hash) VALUES (1,?,?,?,?,?,?,?)');
     $q->execute([$user,$email,password_hash($pw,PASSWORD_ARGON2ID),seal($secret,$key),$step,$encodedHashes,password_hash($master,PASSWORD_ARGON2ID)]);
     @unlink($p);$_SESSION=[];session_regenerate_id(true);$_SESSION['csrf']=bin2hex(random_bytes(32));$_SESSION['started']=time();$_SESSION['seen']=time();$_SESSION['auth']=true;$fresh=$pdo->query('SELECT * FROM twc_admin WHERE id=1')->fetch(PDO::FETCH_ASSOC);$_SESSION['auth_fingerprint']=authFingerprint($fresh);registerSession($pdo,$fresh);auditEvent($pdo,'enrollment','success');$_SESSION['recovery_pending']=['key'=>$code,'master'=>$master,'expected'=>$encodedHashes,'until'=>time()+600,'downloaded'=>false,'new'=>true];$view='recovery';$pending=$_SESSION['recovery_pending'];
    }finally{flock($lock,LOCK_UN);fclose($lock);}
   }
  }elseif($act==='login'&&$admin&&$view==='login'){
   $pw=(string)($_POST['password']??'');$user=(string)($_POST['username']??'');$ok=password_verify($pw,$admin['password_hash'])&&hash_equals($admin['username'],$user);
   $step=$ok?otpStep(unseal($admin['totp_cipher'],keyRead($dir)),(string)($_POST['otp']??''),(int)$admin['last_step']):null;
   if($step!==null){$q=$pdo->prepare('UPDATE twc_admin SET last_step=? WHERE id=1 AND last_step<? AND BINARY password_hash=BINARY ? AND BINARY totp_cipher=BINARY ? AND BINARY email=BINARY ?');$q->execute([$step,$step,$admin['password_hash'],$admin['totp_cipher'],$admin['email']]);if($q->rowCount()===1){$_SESSION=[];session_regenerate_id(true);$_SESSION=['auth'=>true,'auth_fingerprint'=>authFingerprint($admin),'csrf'=>bin2hex(random_bytes(32)),'started'=>time(),'seen'=>time()];registerSession($pdo,$admin);auditEvent($pdo,'login','success');header('Location: ./',true,303);exit;}}
   auditEvent($pdo,'login','failure');$_SESSION['auth_error']=true;$message='Autenticazione errata.';
  }else{$message='Richiesta non valida o attivazione scaduta.';}
 }
}catch(Throwable $ex){$view='unavailable';http_response_code(503);error_log('TWC backend startup/operation failure: '.get_class($ex).' code '.preg_replace('/[^A-Za-z0-9]/','',(string)$ex->getCode()));$message='Servizio temporaneamente non disponibile. Non ripetere la configurazione iniziale.';}
if($view==='login'&&isset($_SESSION['activation_error'])){$message=$_SESSION['activation_error'];unset($_SESSION['activation_error']);}
if($view==='login'&&($_SESSION['profile_notice']??false)){unset($_SESSION['profile_notice']);$message='Profilo aggiornato. Accedi nuovamente con le credenziali attuali.';}
if($view==='dashboard'){$backendRole=legacyBackendRole($admin);$requestedSection=$_GET['section']??'home';if(!backendSectionAllowed($backendRole,$requestedSection,$twcRuntime)){http_response_code(403);exit('Sezione non autorizzata.');}if(isset($_SESSION['mfa_pending'])&&($_SESSION['mfa_pending']['until']??0)<time())unset($_SESSION['mfa_pending']);$adminProfile=[];$pendingAccounts=[];if(in_array($_GET['section']??null,['users','profile'],true)){$pendingAccounts=$pdo->query('SELECT p.id,p.username,p.email,p.role_id,p.created_at,i.issued_at,i.expires_at,i.delivery,i.recipient,a.activated_at,COALESCE(s.status,\'active\') status FROM twc_pending_accounts p LEFT JOIN twc_account_invites i ON i.account_id=p.id LEFT JOIN twc_operational_auth a ON a.account_id=p.id LEFT JOIN twc_staff_state s ON s.account_id=p.id ORDER BY p.id')->fetchAll(PDO::FETCH_ASSOC);$adminProfile=$pdo->query('SELECT first_name,last_name,phone,updated_at FROM twc_admin_profile WHERE admin_id=1')->fetch(PDO::FETCH_ASSOC)?:[];if(isset($_SESSION['users_notice'])){$message=$_SESSION['users_notice'];unset($_SESSION['users_notice']);}}$smtpPublic=null;$smtpError=false;if(isset($act)&&in_array($act,['smtp_save','smtp_test'],true))$_GET['section']='smtp';if(($_GET['section']??null)==='smtp'){if(isset($_SESSION['smtp_outcome'])){$smtpOutcome=$_SESSION['smtp_outcome'];unset($_SESSION['smtp_outcome']);}try{$smtpPublic=smtpLoad($dir);if($smtpPublic!==null)unset($smtpPublic['password']);}catch(Throwable $ex){$smtpError=true;}}$pluginRows=[];$pluginNotice=null;$pluginStorageReady=false;$pluginSigningReady=false;if(($_GET['section']??null)==='plugins'){if(twcPluginSessionOpen())twcPluginSessionTouch();
 $pluginStorageReady=is_dir($dir.'/plugins');$pluginSigningReady=is_file($dir.'/plugins-signing-public.key');
 if(isset($_SESSION['plugin_notice'])){$pluginNotice=$_SESSION['plugin_notice'];unset($_SESSION['plugin_notice']);}
 if($pluginStorageReady)try{$pluginRows=twcPluginList($dir.'/plugins');}catch(Throwable $ex){$pluginNotice='Archivio plugin non disponibile: verifica permessi e struttura.';}
 }$securityEvents=[];$activeSessions=[];if(($_GET['section']??null)==='security'){$securityEvents=$pdo->query('SELECT created_at,event,outcome FROM twc_security_audit ORDER BY id DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);$q=$pdo->prepare('SELECT id,created_at,last_seen FROM twc_security_sessions WHERE fingerprint=? ORDER BY last_seen DESC');$q->execute([authFingerprint($admin)]);$activeSessions=$q->fetchAll(PDO::FETCH_ASSOC);}if(($_GET['section']??null)==='backup'){try{require_once __DIR__.'/backup/backup-core.php';$bkpS=bkpSettings($dir);$bkpRuns=bkpRuns($pdo);$bkpOk=array_values(array_filter($bkpRuns,fn($r)=>$r['status']==='ok'));$bkpAuth=$_SESSION['backup_auth_url']??null;if(is_array($bkpAuth)&&($bkpAuth['until']??0)<time()){unset($_SESSION['backup_auth_url']);$bkpAuth=null;}
$backupState=['has_key'=>($bkpS['public_key']??'')!=='','has_client'=>($bkpS['oauth_secret']??'')!=='','client_id'=>(string)($bkpS['client_id']??''),'drive'=>($bkpS['refresh_token']??'')!=='','runs'=>$bkpRuns,'last_ok'=>$bkpOk[0]['finished_at']??null,'redirect_uri'=>bkpRedirectUri(webCoreHost(WEB_CORE_ENVIRONMENT)),'auth_url'=>is_array($bkpAuth)?$bkpAuth['url']:null];}catch(Throwable $ex){error_log('TPS backup view failure '.get_class($ex));$backupState=null;}}require __DIR__.'/dashboard-view.php';exit;}
?>
<!doctype html><html lang="<?=webCoreLanguage()?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Backend | <?=e(webCoreProjectName())?></title><link rel="icon" href="/favicon.ico?v=a67c0bea" sizes="48x48"><link rel="icon" type="image/svg+xml" href="/favicon.svg?v=a67c0bea"><link rel="apple-touch-icon" href="/apple-touch-icon.png?v=a67c0bea"><link rel="stylesheet" href="./backend.css"><link rel="stylesheet" href="./responsive-v1.css"><?php if(in_array($view,['enroll','reset_mfa'],true)):?><script defer src="./totp-qr-v1.js"></script><?php endif;?><link rel="stylesheet" href="./auth-feedback-v1.css"><script defer src="./auth-feedback-v1.js"></script></head><body><main><article><?php authErrorDialog();?><img src="/favicon.svg" width="80" height="80" alt=""><p class="eyebrow"><?=e(strtoupper(webCoreProjectName()))?> · CONTROL PANEL</p><h1><?=te(match($view){'token'=>'Attivazione amministratore','enroll'=>'Crea amministratore','rotate'=>'Aggiornamento Recovery Key','recovery'=>'Chiavi di recupero','master_proof'=>'Recupero straordinario','reset_mfa'=>'Recupero: nuovo Authenticator','reset_save'=>'Salva nuova Recovery Key','login'=>'Accesso riservato','dashboard'=>'Dashboard','unavailable'=>'Servizio non disponibile',default=>'Prima configurazione'})?></h1>
<?php if($message!==''):?><p class="status" role="alert"><?=te($message)?></p><?php endif;?>
<?php if($view==='token'):?><p><?=te('Inserisci la stessa chiave di 16 caratteri che hai scritto nel file activation-key.txt. Se hai installato il sito dal pannello dello staging, va bene anche il token mostrato lì.')?></p><?php formStart();field('token','Chiave di attivazione','password');echo tpsSecurityWidgetFor('registration');action('token','Continua');?>
<?php elseif($view==='enroll'):?><?php $secretText=base32(hex2bin($_SESSION['enroll']));$issuer=authenticatorIssuer(WEB_CORE_DOMAIN,'technical_admin',WEB_CORE_ENVIRONMENT);$account='AT';?><p>Apri Google Authenticator, scegli Aggiungi account e scansiona il QR Code.</p><canvas id="totp-qr" data-uri="<?=e(enrollmentUri($issuer,$account,$secretText))?>" width="256" height="256" aria-label="QR Code Authenticator"></canvas><p id="qr-status" role="status">Se il QR non compare, usa la chiave manuale.</p><p>Chiave manuale (TOTP, SHA-1, 6 cifre, 30 secondi):</p><p class="secret" id="totp-secret"><?=e($secretText)?></p><button type="button" id="copy-secret"><?=te('Copia chiave')?></button><?php formStart();field('username','Nome utente','text','username',['username_rules'=>true]);field('email','Email','email','email');field('password','Password (almeno 15 caratteri)','password','new-password',['minlength'=>15]);field('confirm','Conferma password','password','new-password',['minlength'=>15]);field('otp','Codice Authenticator','text','one-time-code',['pattern'=>'[0-9]{6}','inputmode'=>'numeric','title'=>'6 cifre']);action('enroll','Attiva amministratore');?>
<?php elseif($view==='rotate'):?><p>Passaggio da otto Recovery Key a una. Username, password, Authenticator e Master Recovery Key rimangono invariati. Conferma la tua identità.</p><?php formStart();field('password','Password','password','current-password');field('otp','Nuovo codice Authenticator');action('rotate','Genera nuova Recovery Key');?>
<?php elseif($view==='recovery'):?><p>Scarica il file e conservalo offline. <?php if(!$_SESSION['recovery_pending']['new']):?>Le vecchie chiavi restano registrate fino alla conferma. Conserva la Master Recovery Key originale.<?php else:?>Il file contiene anche la Master Recovery Key.<?php endif;?> Il recupero straordinario richiede anche il controllo dell’hosting.</p><?php formStart();action('download','Scarica chiavi di recupero');formStart();?><label><input type="checkbox" name="saved" value="yes" required> Confermo di aver salvato le chiavi.</label><?php action('confirm_recovery','Conferma e accedi alla dashboard');?>
<?php elseif($view==='master_proof'):?><p>Da cPanel crea nella directory privata staging il file <strong>master-recovery.token</strong>, permessi 0600. Inserisci esclusivamente questo codice temporaneo:</p><p class="secret"><?=e($challenge['value'])?></p><p>Il codice scade dopo 10 minuti. Non inserire la Master Recovery Key nel file.</p><p><a href="./recovery-guide.php" target="_blank" rel="noopener noreferrer">Apri guida in una nuova scheda</a></p><?php formStart();field('username','Nome utente','text','username');field('master_key','Master Recovery Key','password');field('new_password','Nuova password (almeno 15 caratteri)','password','new-password');field('confirm_password','Conferma nuova password','password','new-password');action('master_proof','Verifica titolarità');formStart();action('master_cancel','Annulla');?>
<?php elseif($view==='reset_mfa'): $secretText=base32(hex2bin($reset['secret']));?><p>Scansiona il nuovo QR Code. Il vecchio Authenticator e la vecchia Recovery Key restano validi fino alla conferma finale.</p><canvas id="totp-qr" data-uri="<?=e(enrollmentUri(authenticatorIssuer(WEB_CORE_DOMAIN,'technical_admin',WEB_CORE_ENVIRONMENT,$admin['nickname']??''),($admin['nickname']?:'AT'),$secretText))?>" width="256" height="256" aria-label="QR Code Authenticator"></canvas><p id="qr-status" role="status">Se necessario usa la chiave manuale.</p><p id="totp-secret" class="secret"><?=e($secretText)?></p><button id="copy-secret" type="button"><?=te('Copia chiave')?></button><?php formStart();field('new_otp','Codice nuovo Authenticator','text','one-time-code');action('reset_verify','Verifica Authenticator');formStart();action('reset_cancel','Annulla');?>
<?php elseif($view==='reset_save'):?><p><?php if(!empty($reset['password_only'])):?>Scarica la nuova Recovery Key. La password precedente e la vecchia Recovery Key saranno sostituite alla conferma. Authenticator e Master Recovery Key restano invariati.<?php elseif(!empty($reset['master_mode'])):?>Scarica entrambe le nuove chiavi. Alla conferma verranno sostituite password, MFA e chiavi precedenti.<?php else:?>Scarica la nuova Recovery Key. Conserva la Master Recovery Key originale. Solo dopo la conferma le vecchie credenziali MFA e di recupero saranno invalidate.<?php endif;?></p><?php formStart();action('reset_download','Scarica nuova Recovery Key');formStart();?><label><input type="checkbox" name="saved" value="yes" required> Confermo di aver salvato la nuova chiave.</label><?php action('reset_commit','Conferma recupero');formStart();action('reset_cancel','Annulla');?>
<?php elseif($view==='login'):echo tpsSecurityNotice();formStart();field('username','Nome utente','text','username');field('password','Password','password','current-password');field('otp','Codice Authenticator');echo tpsSecurityWidgetFor('login');action('login','Accedi');?><details><summary><?=te('Hai dimenticato la password?')?></summary><p>Usa la Recovery Key e un codice del tuo Authenticator. La nuova password deve avere almeno 15 caratteri.</p><?php formStart();field('username','Nome utente','text','username');field('recovery_key','Recovery Key','password');field('otp','Codice Authenticator','text','one-time-code');field('new_password','Nuova password','password','new-password');field('confirm_password','Conferma nuova password','password','new-password');action('password_reset_begin','Recupera password');?></details><details><summary><?=te('Non hai più accesso ad Authenticator?')?></summary><p>Recupera MFA con password e Recovery Key.</p><?php formStart();field('username','Nome utente','text','username');field('password','Password','password','current-password');field('recovery_key','Recovery Key','password');echo tpsSecurityWidgetFor('password_recovery');action('reset_begin','Recupera accesso');?></details><details><summary><?=te('Hai perso anche password e Recovery Key?')?></summary><p>Recupero straordinario con Master Recovery Key e accesso a cPanel.</p><?php formStart();echo tpsSecurityWidgetFor('password_recovery');action('master_begin','Avvia recupero straordinario');?></details><p><a href="./recovery-guide.php"><?=te('Guida al recupero straordinario')?></a></p>
<?php elseif($view==='dashboard'):?><p class="status">Accesso verificato con MFA · <?=e(webCoreEnvironmentLabel(WEB_CORE_ENVIRONMENT))?></p><p>SEO, analytics, SMTP, editor e backup: moduli non ancora attivi.</p><?php formStart();action('logout','Esci');?>
<?php elseif($view==='unavailable'):?><p>Non ripetere la configurazione iniziale. Riprova più tardi.</p><?php else:?><p><?=te('Per attivare il backend carica nella cartella principale del sito, via FTP o dal File Manager di cPanel, il file activation-key.txt con una chiave di 16 caratteri scelta da te (lettere e numeri). Poi ricarica questa pagina e inserisci la stessa chiave.')?></p><?php endif;?>
</article></main><footer><?=e(webCoreSiteDefinition()['owner'])?> · <?=e(webCoreProjectName())?></footer></body></html>