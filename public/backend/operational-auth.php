<?php
declare(strict_types=1);
function operationalSchema(PDO $pdo):void{
 $pdo->exec("CREATE TABLE IF NOT EXISTS twc_operational_auth (account_id BIGINT UNSIGNED PRIMARY KEY,password_hash VARCHAR(255) NOT NULL,totp_cipher TEXT NOT NULL,last_step BIGINT NOT NULL,recovery_hash VARCHAR(255) NOT NULL,activated_at DATETIME NOT NULL,FOREIGN KEY(account_id) REFERENCES twc_pending_accounts(id) ON DELETE CASCADE) ENGINE=InnoDB");
}
function invitationLookup(PDO $pdo,string $hash,bool $lock=false):?array{
 $q=$pdo->prepare("SELECT p.id,p.username,p.email,p.role_id FROM twc_pending_accounts p JOIN twc_account_invites i ON i.account_id=p.id LEFT JOIN twc_operational_auth a ON a.account_id=p.id LEFT JOIN twc_staff_state s ON s.account_id=p.id WHERE COALESCE(s.status,'active')='active' AND i.token_hash=? AND i.delivery='accepted' AND i.expires_at>UTC_TIMESTAMP() AND a.account_id IS NULL".($lock?' FOR UPDATE':''));
 $q->execute([$hash]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}
function operationalFind(PDO $pdo,int $id):?array{
 $q=$pdo->prepare("SELECT p.id,p.username,p.email,p.role_id,a.password_hash,a.totp_cipher,a.last_step,a.recovery_hash,COALESCE(s.status,'active') status,COALESCE(s.generation,0) generation FROM twc_pending_accounts p JOIN twc_operational_auth a ON a.account_id=p.id LEFT JOIN twc_staff_state s ON s.account_id=p.id WHERE p.id=?");$q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}
function operationalFingerprint(array $a):string{return hash('sha256',json_encode([$a['id'],$a['username'],$a['email'],$a['role_id'],$a['password_hash'],$a['totp_cipher'],$a['recovery_hash'],(int)($a['generation']??0)],JSON_THROW_ON_ERROR));}
function operationalSessionValid(array $a,array $s):bool{return staffEnabled($a)&&($a['role_id']==='operational_admin'||ordinaryRole($a['role_id']))&&is_string($s['operational_fingerprint']??null)&&hash_equals(operationalFingerprint($a),$s['operational_fingerprint']);}
function activationFormStart():void{echo '<form method="post" action="./"><input type="hidden" name="csrf" value="'.e($_SESSION['csrf']).'">';}
/** Sezioni del pannello operativo che i plugin possono fornire (Runtime 1.1). Post, Pagine e Media sono del Core (editor, regole TPS v1.2). */
const TWC_OP_PLUGIN_SECTIONS=['seo','analytics','newsletter','social','crm'];
/** Sezioni del Core in cui i plugin aggiungono riquadri sotto quelli del Core (Runtime 1.8). */
const TWC_OP_PANEL_SECTIONS=['logistics'];
/** Runtime dei plugin per il pannello operativo (stessi controlli del pannello tecnico: integrità, quarantena, migrazioni). */
function twcOperationalRuntime(PDO $pdo,string $dir):?TwcRuntime{
 static $rt=false;if($rt!==false)return $rt;
 require_once __DIR__.'/plugin-runtime.php';
 try{$rt=new TwcRuntime($dir,__DIR__.'/plugins',$pdo,(string)webCoreSiteDefinition()['version'],TWC_CORE_ACTIONS);foreach($rt->boot() as $id=>$p)error_log('TPS runtime (operativo) '.$id.': '.$p);}
 catch(Throwable $e){error_log('TPS runtime (operativo) '.get_class($e));$rt=null;}
 return $rt;
}
function twcOperationalUser(array $a):array{
 return ['id'=>(int)$a['id'],'username'=>(string)$a['username'],'role'=>(string)$a['role_id'],'csrf'=>(string)($_SESSION['csrf']??''),'can'=>static fn(string $p):bool=>roleAllows((string)$a['role_id'],$p)];
}
/** HTML della sezione operativa fornita da un plugin (null = nessun plugin: resta il segnaposto del Core). */
function twcOperationalPanel(PDO $pdo,string $dir,array $a,string $section):?string{
 $rt=twcOperationalRuntime($pdo,$dir);$sec=$rt?->opSections[$section]??null;if(!$sec)return null;
 try{$html=(string)$rt->run($sec['plugin'],$sec['render'],$_GET,twcOperationalUser($a));}
 catch(Throwable $e){error_log('TPS plugin '.$sec['plugin'].' sezione operativa: '.get_class($e).' '.$e->getMessage());$html='<section class="panel"><p role="alert">'.htmlspecialchars('Sezione non disponibile: '.mb_substr($e->getMessage(),0,200),ENT_QUOTES,'UTF-8').'</p></section>';}
 $notice=$_SESSION['op_plugin_notice']??null;unset($_SESSION['op_plugin_notice']);
 return ($notice?'<p role="status" class="panel">'.htmlspecialchars((string)$notice,ENT_QUOTES,'UTF-8').'</p>':'').$html;
}
/** Runtime 1.8: riquadri dei plugin attivi per una sezione del Core, con l'avviso dell'ultima azione. Errori isolati per plugin. */
function twcOperationalPanels(PDO $pdo,string $dir,array $a,string $section):string{
 $rt=twcOperationalRuntime($pdo,$dir);$html='';
 foreach($rt?->opPanels[$section]??[] as $p){
  try{$html.=(string)$rt->run($p['plugin'],$p['render'],$_GET,twcOperationalUser($a));}
  catch(Throwable $e){error_log('TPS plugin '.$p['plugin'].' riquadro: '.get_class($e).' '.$e->getMessage());$html.='<section class="panel"><h2>'.htmlspecialchars($p['label'],ENT_QUOTES,'UTF-8').'</h2><p role="alert">'.htmlspecialchars('Riquadro non disponibile: '.mb_substr($e->getMessage(),0,200),ENT_QUOTES,'UTF-8').'</p></section>';}
 }
 $notice=$_SESSION['op_plugin_notice']??null;unset($_SESSION['op_plugin_notice']);
 return ($notice?'<p role="status" class="panel">'.htmlspecialchars((string)$notice,ENT_QUOTES,'UTF-8').'</p>':'').$html;
}
/** Runtime 1.3: conferma password + codice Authenticator dell'utente collegato (codice non riutilizzabile, tentativi limitati). */
function twcOperationalReauth(PDO $pdo,string $dir,array $a):bool{
 limitAttempt($dir);$pw=$_POST['current_password']??null;$otp=$_POST['otp']??null;
 $step=is_string($pw)&&strlen($pw)<=256&&is_string($otp)&&password_verify($pw,$a['password_hash'])?otpStep(unseal($a['totp_cipher'],keyRead($dir)),$otp,(int)$a['last_step']):null;
 if($step===null)return false;
 $q=$pdo->prepare('UPDATE twc_operational_auth SET last_step=? WHERE account_id=? AND last_step<? AND BINARY password_hash=BINARY ? AND BINARY totp_cipher=BINARY ?');$q->execute([$step,$a['id'],$step,$a['password_hash'],$a['totp_cipher']]);
 return $q->rowCount()===1;
}
/** Runtime 1.5: invia un file generato da un'azione operativa (nome sicuro, tipi ammessi, niente cache, niente sniffing). */
function twcOperationalDownload(array $d):never{
 $name=(string)($d['name']??'');$type=(string)($d['type']??'');$body=(string)($d['body']??'');
 if(!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,100}\.(csv|pdf)$/D',$name)||!in_array($type,['text/csv; charset=utf-8','application/pdf'],true)||strlen($body)>20971520){http_response_code(500);exit('File non valido.');}
 header('Content-Type: '.$type);header('Content-Disposition: attachment; filename="'.$name.'"');header('Content-Length: '.strlen($body));
 header('Cache-Control: no-store, private');header('X-Content-Type-Options: nosniff');echo $body;exit;
}
/** Esegue un'azione operativa di un plugin e torna alla sua sezione. */
function twcOperationalAction(PDO $pdo,string $dir,array $a,string $act):never{
 $rt=twcOperationalRuntime($pdo,$dir);$op=$rt?->opActions[$act]??null;
 if(!$op){http_response_code(403);exit('Operazione non disponibile.');}
 $ok=false;foreach($op['permissions'] as $p)if(roleAllows((string)$a['role_id'],$p)){$ok=true;break;}
 if(!$ok){auditEvent($pdo,$act,'failure');http_response_code(403);exit('Operazione non autorizzata.');}
 $section=in_array($_POST['section']??'',array_merge(TWC_OP_PLUGIN_SECTIONS,TWC_OP_PANEL_SECTIONS),true)?$_POST['section']:'home';$query='';
 // Runtime 1.3: azioni delicate (collegare account, approvare spese, esportare dati) con password + codice Authenticator.
 if(!empty($op['reauth'])&&!twcOperationalReauth($pdo,$dir,$a)){auditEvent($pdo,$act,'failure');$_SESSION['auth_error']=true;$_SESSION['op_plugin_notice']='Autenticazione errata: operazione non eseguita.';header('Location: ./?section='.$section,true,303);exit;}
 try{$r=(array)$rt->run($op['plugin'],$op['handler'],$_POST,$_FILES,twcOperationalUser($a));$notice=(string)($r['notice']??'Fatto.');$query=(string)($r['query']??'');auditEvent($pdo,$act,'success');
 // Runtime 1.5: un'azione può restituire un file da scaricare (export CSV/PDF), mai mostrato nel browser.
 if(isset($r['download'])&&is_array($r['download']))twcOperationalDownload($r['download']);}
 catch(Throwable $e){error_log('TPS plugin '.$op['plugin'].' azione '.$act.': '.get_class($e));$notice='Operazione non riuscita: '.mb_substr($e->getMessage(),0,300);auditEvent($pdo,$act,'failure');}
 if(!preg_match('/^[A-Za-z0-9_=&.%-]{0,300}$/D',$query))$query='';
 $_SESSION['op_plugin_notice']=$notice;header('Location: ./?section='.$section.($query!==''?'&'.$query:''),true,303);exit;
}
function operationalDispatch(PDO $pdo,string $dir,array $admin):void{
 $method=$_SERVER['REQUEST_METHOD']??'GET';$act=$_POST['action']??null;
 $safe=function():void{header('Location: ./',true,303);exit;};
 $reset=function()use($pdo):void{if(isset($_SESSION['operational_id']))staffSessionDrop($pdo,(int)$_SESSION['operational_id'],$_SESSION['staff_session']??null);$_SESSION=[];if(!session_regenerate_id(true))throw new RuntimeException('session rotate');$_SESSION=['csrf'=>bin2hex(random_bytes(32)),'started'=>time(),'seen'=>time()];};
 if($method==='GET'&&isset($_GET['invite'])){
  $token=$_GET['invite'];$hash=is_string($token)&&preg_match('/^[a-f0-9]{64}$/D',$token)?hash('sha256',$token):'';
  $a=$hash!==''?invitationLookup($pdo,$hash):null;
  if(!$a){$message='Invito non valido, revocato, gia utilizzato o scaduto. Richiedi un nuovo invito.';require __DIR__.'/activation-error.php';exit;}
  // Render directly: a cross-site email navigation can lose Strict cookies on redirects.
  // Only a valid invitation may switch an existing authenticated session.
  if(isset($_SESSION['registry_id'])){$q=$pdo->prepare('DELETE FROM twc_security_sessions WHERE id=?');$q->execute([$_SESSION['registry_id']]);}
  $reset();
  $pending=['hash'=>$hash,'until'=>time()+600,'secret'=>bin2hex(random_bytes(20))];
  $_SESSION['activation']=$pending;$message='';
  require __DIR__.'/activation-view.php';exit;
 }
 if(isset($_SESSION['operational_id'])){
  $a=operationalFind($pdo,(int)$_SESSION['operational_id']);
  if(!$a||!operationalSessionValid($a,$_SESSION)||!staffSessionCheck($pdo,$a,$_SESSION['staff_session']??null)){if(isset($_GET['editor_api'])){http_response_code(401);header('Content-Type: application/json');exit('{"error":"sessione scaduta: accedi di nuovo"}');}$reset();$safe();}
  // Editor dei contenuti del Core (Decap CMS): API JSON con CSRF in header. Vedi backend/content/editor-http.php.
  if(isset($_GET['editor_api'])){if(!webCoreSectionEnabled('posts')&&!webCoreSectionEnabled('pages')){http_response_code(404);exit;}require_once __DIR__.'/content/editor-http.php';contentEditorApi($pdo,$dir,$a);}
  if(isset($_GET['editor_preview'])&&is_string($_GET['editor_preview'])){if(!webCoreSectionEnabled('posts')&&!webCoreSectionEnabled('pages')){http_response_code(404);exit;}require_once __DIR__.'/content/editor-http.php';contentEditorPreviewPage($dir,$a,$_GET['editor_preview']);}
  if($method==='POST'){
   // Runtime 1.1: azioni operative dei plugin (p_*), con CSRF e permessi del ruolo.
   // Migrazione Staging → Live (backend/content/promote-http.php), con CSRF e permesso content.promote.
   // 10/12/2026 (decisione del titolare): la sincronizzazione dei contenuti Staging → www è spenta anche nel pannello operativo.
   if(is_string($act)&&$act==='promote_push'){http_response_code(410);exit('Sincronizzazione dei contenuti spenta: i contenuti si scrivono su www.');}
   if(is_string($act)&&str_starts_with($act,'p_')){if(!is_string($_POST['csrf']??null)||!hash_equals($_SESSION['csrf'],$_POST['csrf'])){http_response_code(403);exit('Operazione non autorizzata.');}twcOperationalAction($pdo,$dir,$a,$act);}
   if(!is_string($_POST['csrf']??null)||!hash_equals($_SESSION['csrf'],$_POST['csrf'])||!in_array($act,['logout','operational_password','operational_mfa_begin','operational_mfa_finish','operational_mfa_cancel','operational_nickname','staff_create','staff_resend','staff_state','staff_revoke','staff_revoke_self','staff_edit','staff_delete','staff_cancel_invite','pudo_season_save','catalog_ai_lookup','catalog_ai_translate','catalog_product_save','catalog_category_save','catalog_recipe_save','catalog_publish','catalog_unpublish','catalog_lot_add','catalog_lot_update','review_approve','review_changes','review_key_generate','review_key_revoke','review_settings_save'],true)){http_response_code(403);exit('Operazione non autorizzata.');}
   if(is_string($act)&&str_starts_with($act,'catalog_')){require_once __DIR__.'/catalog/catalog-actions.php';catalogDispatch($pdo,$dir,$a,$act);}
   if(in_array($act,['staff_create','staff_resend','staff_state','staff_revoke','staff_edit','staff_delete','staff_cancel_invite'],true))staffManage($pdo,$dir,$a,$admin);
   if(is_string($act)&&($act==='pudo_season_save'||str_starts_with($act,'catalog_'))&&!webCoreSectionEnabled('commerce')){http_response_code(403);exit('Operazione non disponibile in questo ambiente.');}
   if(is_string($act)&&str_starts_with($act,'review_')){
    // Bozze da approvare (26/12/2026): comandi in fondo alla bozza; Approva = pubblicazione immediata.
    if(!webCoreSectionEnabled('review')||!operationalSectionAllowed($a['role_id'],'review')){http_response_code(403);exit('Operazione non autorizzata.');}
    require_once __DIR__.'/content/content-review.php';
    $review=new TpsContentReview($pdo,contentStore($pdo),$dir);
    $baseUrl='https://'.(string)($_SERVER['HTTP_HOST']??'');
    $id=(int)($_POST['id']??0);
    try{
     if($act==='review_approve'){
      if(($_POST['confirm']??'')!=='1')throw new InvalidArgumentException('conferma mancante');
      $out=$review->approve($id,(string)$a['username'],$baseUrl);
      auditEvent($pdo,'review_approve_'.$id,'success');
      $_SESSION['op_notice']='Bozza approvata e pubblicata: '.$out['public_url'].($out['notified']?' — Muse avvisata per la distribuzione social.':' — i social li gestisce Muse tramite la newsletter.');
     }elseif($act==='review_changes'){
      $review->requestChanges($id,(string)$a['username'],(string)($_POST['note']??''));
      auditEvent($pdo,'review_changes_'.$id,'success');
      $_SESSION['op_notice']='Modifiche richieste: nota salvata sulla bozza e inviata a Muse.';
     }elseif(in_array($act,['review_key_generate','review_key_revoke','review_settings_save'],true)){
      if(!roleAllows($a['role_id'],'settings.operational')&&!roleAllows($a['role_id'],'posts.publish')&&!roleAllows($a['role_id'],'posts.manage')){http_response_code(403);exit('Operazione non autorizzata.');}
      if($act==='review_key_generate'){limitAttempt($dir);$_SESSION['review_key_once']=TpsContentReview::generateKey($dir);auditEvent($pdo,'review_key_generate','success');$_SESSION['op_notice']='Nuova chiave API bozze generata.';}
      elseif($act==='review_key_revoke'){TpsContentReview::revokeKeys($dir);auditEvent($pdo,'review_key_revoke','success');$_SESSION['op_notice']='Chiavi API bozze revocate.';}
      else{
       $s=TpsContentReview::loadSettings($dir);
       foreach(['notify_email','muse_email'] as $f){$v=trim((string)($_POST[$f]??''));if(!filter_var($v,FILTER_VALIDATE_EMAIL))throw new InvalidArgumentException('indirizzo email non valido');$s[$f]=$v;}
       $s['auto_approve']=($_POST['auto_approve']??'')==='1';$s['muse_social_notify']=($_POST['muse_social_notify']??'')==='1';
       TpsContentReview::saveSettings($dir,$s);auditEvent($pdo,'review_settings_save_auto'.($s['auto_approve']?'1':'0').'_social'.($s['muse_social_notify']?'1':'0'),'success');$_SESSION['op_notice']='Impostazioni bozze salvate. Auto-approvazione: '.($s['auto_approve']?'attiva':'spenta').'.';
      }
     }
    }catch(InvalidArgumentException|DomainException $ex){auditEvent($pdo,'review_action','failure');$_SESSION['op_notice']=$ex->getMessage();}
    header('Location: ./?section=review'.($id>0&&in_array($act,['review_approve','review_changes'],true)?'&id='.$id:''),true,303);exit;
   }
   if($act==='pudo_season_save'){
    // Blocco estivo locker (Logistica): solo chi gestisce e-commerce o logistica; ogni modifica va nel registro.
    $back=in_array($_POST['back']??'',['commerce','logistics'],true)?$_POST['back']:'commerce';
    if(!roleAllows($a['role_id'],'commerce.manage')&&!roleAllows($a['role_id'],'logistics.manage')){http_response_code(403);exit('Operazione non autorizzata.');}
    require_once __DIR__.'/pudo/pudo-core.php';
    $day=fn(string $p):string=>sprintf('%02d-%02d',(int)($_POST[$p.'_m']??0),(int)($_POST[$p.'_d']??0));
    try{pudoSeasonSave(WEB_CORE_ENVIRONMENT,(string)($_POST['cc']??''),$day('start'),$day('end'),(string)($_POST['mode']??''),(string)$a['username']);auditEvent($pdo,'pudo_season_save','success');$_SESSION['op_notice']='Impostazioni dei locker salvate.';}
    catch(InvalidArgumentException $ex){auditEvent($pdo,'pudo_season_save','failure');$_SESSION['op_notice']='Impostazioni non valide: controlla le date (giorno e mese, inizio diverso dalla fine).';}
    header('Location: ./?section='.$back,true,303);exit;
   }
   if($act==='staff_revoke_self'){
    limitAttempt($dir);$pw=$_POST['current_password']??null;$otp=$_POST['otp']??null;
    $step=is_string($pw)&&strlen($pw)<=256&&is_string($otp)&&password_verify($pw,$a['password_hash'])?otpStep(unseal($a['totp_cipher'],keyRead($dir)),$otp,(int)$a['last_step']):null;
    $done=false;if($step!==null){$pdo->beginTransaction();try{$q=$pdo->prepare('UPDATE twc_operational_auth SET last_step=? WHERE account_id=? AND last_step<? AND BINARY password_hash=BINARY ? AND BINARY totp_cipher=BINARY ?');$q->execute([$step,$a['id'],$step,$a['password_hash'],$a['totp_cipher']]);if($q->rowCount()!==1)throw new RuntimeException('authentication');$q=$pdo->prepare('DELETE FROM twc_staff_sessions WHERE account_id=? AND id<>?');$q->execute([$a['id'],$_SESSION['staff_session']]);$pdo->commit();$done=true;}catch(Throwable $ex){if($pdo->inTransaction())$pdo->rollBack();}}
    if(!$done)$_SESSION['auth_error']=true;$_SESSION['op_notice']=$done?'Altre sessioni revocate.':'Autenticazione errata.';auditEvent($pdo,'staff_self_revoke',$done?'success':'failure');header('Location: ./?section=profile',true,303);exit;
   }
   if($act==='operational_nickname'){
    try{$nickname=nicknameInput($_POST['nickname']??null);nicknameSave($pdo,'operational',(int)$a['id'],$nickname);unset($_SESSION['op_mfa']);auditEvent($pdo,'operational_nickname','success');$_SESSION['op_notice']='Nickname aggiornato.';}catch(InvalidArgumentException $ex){$_SESSION['op_notice']='Nickname non valido: massimo 24 caratteri, lettere, numeri, spazi, punto, trattino o underscore.';}header('Location: ./?section=profile',true,303);exit;
   }
   if(in_array($act,['operational_mfa_begin','operational_mfa_finish','operational_mfa_cancel'],true)){
    $notice='Configurazione annullata.';
    if($act==='operational_mfa_cancel'){unset($_SESSION['op_mfa']);}
    else{
     limitAttempt($dir);
     if($act==='operational_mfa_begin'){
      $pw=$_POST['current_password']??null;$otp=$_POST['otp']??null;
      $step=is_string($pw)&&strlen($pw)<=256&&is_string($otp)&&password_verify($pw,$a['password_hash'])?otpStep(unseal($a['totp_cipher'],keyRead($dir)),$otp,(int)$a['last_step']):null;
      $notice='Autenticazione errata.';$_SESSION['auth_error']=true;
      if($step!==null){
       $q=$pdo->prepare('UPDATE twc_operational_auth SET last_step=? WHERE account_id=? AND last_step<? AND BINARY password_hash=BINARY ? AND BINARY totp_cipher=BINARY ?');$q->execute([$step,$a['id'],$step,$a['password_hash'],$a['totp_cipher']]);
       if($q->rowCount()===1){$_SESSION['op_mfa']=['secret'=>bin2hex(random_bytes(20)),'until'=>time()+600,'fingerprint'=>operationalFingerprint($a)];unset($_SESSION['auth_error']);$notice='Scansiona il nuovo QR Code. Il vecchio Authenticator resta valido fino alla conferma.';}
      }
     }else{
      $pending=$_SESSION['op_mfa']??null;$otp=$_POST['new_otp']??null;
      $notice='Autenticazione errata o configurazione scaduta.';$_SESSION['auth_error']=true;
      if(is_array($pending)&&$pending['until']>=time()&&hash_equals(operationalFingerprint($a),$pending['fingerprint'])&&is_string($otp)){
       $step=otpStep(hex2bin($pending['secret']),$otp);
       if($step!==null){
        $q=$pdo->prepare('UPDATE twc_operational_auth SET totp_cipher=?,last_step=? WHERE account_id=? AND BINARY password_hash=BINARY ? AND BINARY totp_cipher=BINARY ?');$q->execute([seal(hex2bin($pending['secret']),keyRead($dir)),$step,$a['id'],$a['password_hash'],$a['totp_cipher']]);
        if($q->rowCount()===1){auditEvent($pdo,'operational_mfa_change','success');$reset();$_SESSION['profile_notice']=true;$safe();}
       }
      }else{unset($_SESSION['op_mfa']);}
     }
    }
    $_SESSION['op_notice']=$notice;header('Location: ./?section=profile',true,303);exit;
   }
   if($act==='operational_password'){
    limitAttempt($dir);$pw=$_POST['current_password']??null;$new=$_POST['new_password']??null;$otp=$_POST['otp']??null;
    $step=is_string($pw)&&strlen($pw)<=256&&is_string($new)&&strlen($new)<=256&&mb_strlen($new)>=15&&$new===($_POST['confirm_password']??null)&&is_string($otp)&&password_verify($pw,$a['password_hash'])?otpStep(unseal($a['totp_cipher'],keyRead($dir)),$otp,(int)$a['last_step']):null;
    if($step!==null){$q=$pdo->prepare('UPDATE twc_operational_auth SET password_hash=?,last_step=? WHERE account_id=? AND last_step<? AND BINARY password_hash=BINARY ? AND BINARY totp_cipher=BINARY ?');$q->execute([password_hash($new,PASSWORD_ARGON2ID),$step,$a['id'],$step,$a['password_hash'],$a['totp_cipher']]);if($q->rowCount()===1){auditEvent($pdo,'operational_password','success');$reset();$_SESSION['profile_notice']=true;$safe();}}
    auditEvent($pdo,'operational_password','failure');$_SESSION['auth_error']=true;$_SESSION['op_notice']='Autenticazione errata.';header('Location: ./?section=profile',true,303);exit;
   }
   $reset();$safe();
  }
  $section=$_GET['section']??'home';
  if(!is_string($section)||!in_array($section,array_merge(['home','posts','review','pages','media','ai','commerce','logistics','products','stock','profile','users','promote'],TWC_OP_PLUGIN_SECTIONS),true)||!webCoreSectionEnabled($section)||!operationalSectionAllowed($a['role_id'],$section)){http_response_code(403);exit('Sezione non autorizzata.');}
  // Post, Pagine e Media: editor dei contenuti del Core (pagina a tutto schermo di Decap CMS).
  if(in_array($section,['posts','pages','media'],true)){require_once __DIR__.'/content/editor-http.php';contentEditorPage($pdo,$dir,$a,$section);}
  if(isset($_SESSION['op_mfa'])&&($_SESSION['op_mfa']['until']??0)<time())unset($_SESSION['op_mfa']);
  $staffRows=[];$staffReady=false;if($section==='users'&&($staffReady=staffAvailable($pdo)))$staffRows=$pdo->query("SELECT p.id,p.username,p.email,p.role_id,a.activated_at,i.delivery,i.expires_at,COALESCE(s.status,'active') status,COALESCE(f.first_name,'') first_name,COALESCE(f.last_name,'') last_name,COALESCE(n.nickname,'') nickname FROM twc_pending_accounts p LEFT JOIN twc_operational_auth a ON a.account_id=p.id LEFT JOIN twc_account_invites i ON i.account_id=p.id LEFT JOIN twc_staff_state s ON s.account_id=p.id LEFT JOIN twc_staff_profiles f ON f.account_id=p.id LEFT JOIN twc_user_nicknames n ON n.identity_type='operational' AND n.identity_id=p.id WHERE p.role_id<>'operational_admin' ORDER BY p.id")->fetchAll(PDO::FETCH_ASSOC);
  $ownSessions=$section==='profile'?staffSessionList($pdo,$a):[];$staffHistory=[];$targetSessions=[];$revokeHistory=[];
  if($section==='users'&&$staffReady){$id=filter_var($_GET['manage']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if($id){$target=operationalFind($pdo,$id);if($target&&ordinaryRole($target['role_id']))$targetSessions=staffSessionList($pdo,$target);$q=$pdo->prepare('SELECT h.*,p.username actor_name FROM twc_staff_history h JOIN twc_pending_accounts p ON p.id=h.actor_id WHERE h.target_id=? ORDER BY h.id DESC LIMIT 50');$q->execute([$id]);$staffHistory=$q->fetchAll(PDO::FETCH_ASSOC);$q=$pdo->prepare('SELECT h.changed_at,p.username actor_name FROM twc_staff_session_audit h JOIN twc_pending_accounts p ON p.id=h.actor_id WHERE h.target_id=? ORDER BY h.id DESC LIMIT 50');$q->execute([$id]);$revokeHistory=$q->fetchAll(PDO::FETCH_ASSOC);}}
  $lockerSeason=[];if($section==='commerce'||$section==='logistics'){require_once __DIR__.'/pudo/pudo-core.php';$lockerSeason=pudoSeasonView(WEB_CORE_ENVIRONMENT);}
  $catalogView=null;if($section==='products'||$section==='stock'){require_once __DIR__.'/catalog/catalog-actions.php';$catalogView=catalogViewData($pdo,$dir,$section,$_GET,$a);}
  // Runtime 1.8: riquadri dei plugin nella sezione Logistica (spedizioni: plugin tps-shipping).
  $opPanelsHtml=in_array($section,TWC_OP_PANEL_SECTIONS,true)?twcOperationalPanels($pdo,$dir,$a,$section):'';
  $commerceOrders=[];if($section==='commerce'){require_once __DIR__.'/commerce/commerce-core.php';commerceSchema($pdo);$commerceOrders=commerceOrderList($pdo,keyRead($dir));}
  $pluginPanel=in_array($section,TWC_OP_PLUGIN_SECTIONS,true)?twcOperationalPanel($pdo,$dir,$a,$section):null;
  if($section==='promote')$section='home'; // sezione "Pubblica su www" / "Da staging" spenta il 10/12/2026
  $reviewRows=[];$reviewDetail=null;$reviewSettings=null;
  if($section==='review'){
   require_once __DIR__.'/content/content-review.php';
   $review=new TpsContentReview($pdo,contentStore($pdo),$dir);
   $reviewSettings=TpsContentReview::loadSettings($dir);
   $rid=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
   if($rid){
    $decision=$review->decision((int)$rid);
    $item=$decision?contentStore($pdo)->get($decision['type'],$decision['slug']):null;
    if($decision&&$item){
     $previewUrl=null;
     try{
      require_once __DIR__.'/content/editor-http.php';
      $editor=contentEditorFor($pdo,$dir,$a);
      $values=$item['data'];unset($values['draft']);$values['body']=$item['body'];
      $raw=json_encode([contentConfig()['languages']['source']=>$values],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
      $previewUrl=$editor->preview($decision['type'],$decision['slug'],$raw,contentConfig()['languages']['source'])['url']??null;
     }catch(Throwable){$previewUrl=null;}
     $reviewDetail=['decision'=>$decision,'item'=>$item,'preview_url'=>$previewUrl];
    }
   }
   if($reviewDetail===null)$reviewRows=$review->pending();
  }
  $a['nickname']=nicknameRead($pdo,'operational',(int)$a['id']);require __DIR__.'/operational-view.php';exit;
 }
 if(($_SESSION['auth']??false)===true)return;
 if(!isset($_SESSION['activation']))staffRecoveryDispatch($pdo,$dir,$admin,$reset,$safe);
 $pending=$_SESSION['activation']??null;
 if(is_array($pending)){
  $a=invitationLookup($pdo,$pending['hash']);
  if(!$a||$pending['until']<time()){unset($_SESSION['activation']);$message='Sessione di attivazione scaduta o invito non valido. Riapri il link originale se ancora valido.';require __DIR__.'/activation-error.php';exit;}
  $message='';
  if($method==='POST'){
   if(!is_string($_POST['csrf']??null)||!hash_equals($_SESSION['csrf'],$_POST['csrf'])){http_response_code(403);exit;}
   if($act==='activation_cancel'){unset($_SESSION['activation']);$safe();}
   if($act==='activation_verify'&&!isset($pending['key'])){
    limitAttempt($dir);$pw=$_POST['new_password']??null;$otp=$_POST['otp']??null;
    $step=is_string($otp)?otpStep(hex2bin($pending['secret']),$otp):null;
    if(is_string($pw)&&strlen($pw)<=256&&mb_strlen($pw)>=15&&$pw===($_POST['confirm_password']??null)&&$step!==null){
     $_SESSION['activation']['password_hash']=password_hash($pw,PASSWORD_ARGON2ID);$_SESSION['activation']['step']=$step;$_SESSION['activation']['key']=bin2hex(random_bytes(32));$safe();
    }$_SESSION['auth_error']=true;$message='Autenticazione errata.';
   }elseif($act==='activation_download'&&isset($pending['key'])){
    $_SESSION['activation']['downloaded']=true;header('Content-Type: text/plain; charset=UTF-8');header('Content-Disposition: attachment; filename="Recovery-Key.txt"');echo "Utente: ".$a['username']."\nRecovery Key: ".$pending['key']."\nConservare offline.";exit;
   }elseif($act==='activation_commit'&&isset($pending['key'])&&($pending['downloaded']??false)&&($_POST['saved']??null)==='yes'){
    $pdo->beginTransaction();
    try{
     $q=$pdo->prepare('SELECT id FROM twc_pending_accounts WHERE id=? FOR UPDATE');$q->execute([$a['id']]);
     if(!invitationLookup($pdo,$pending['hash'],true))throw new RuntimeException('invite expired');
     $q=$pdo->prepare('INSERT INTO twc_operational_auth (account_id,password_hash,totp_cipher,last_step,recovery_hash,activated_at) VALUES (?,?,?,?,?,UTC_TIMESTAMP())');$q->execute([$a['id'],$pending['password_hash'],seal(hex2bin($pending['secret']),keyRead($dir)),$pending['step'],password_hash($pending['key'],PASSWORD_ARGON2ID)]);
     $q=$pdo->prepare('DELETE FROM twc_account_invites WHERE account_id=?');$q->execute([$a['id']]);$pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    auditEvent($pdo,'operational_activation','success');$reset();$_SESSION['profile_notice']=true;$safe();
   }else{$message='Completa i passaggi richiesti.';}
  }
  require __DIR__.'/activation-view.php';exit;
 }
 if($method==='POST'&&$act==='login'&&is_string($_POST['username']??null)&&!hash_equals($admin['username'],$_POST['username'])){
  if(!is_string($_POST['csrf']??null)||!hash_equals($_SESSION['csrf'],$_POST['csrf'])){http_response_code(403);exit;}
  $q=$pdo->prepare('SELECT id FROM twc_pending_accounts WHERE BINARY username=BINARY ?');$q->execute([$_POST['username']]);$id=$q->fetchColumn();$a=$id?operationalFind($pdo,(int)$id):null;
  if(!$a)return;
  limitAttempt($dir);$pw=$_POST['password']??null;$otp=$_POST['otp']??null;
  $step=is_string($pw)&&strlen($pw)<=256&&is_string($otp)&&password_verify($pw,$a['password_hash'])?otpStep(unseal($a['totp_cipher'],keyRead($dir)),$otp,(int)$a['last_step']):null;
  if($step!==null&&staffEnabled($a)&&($a['role_id']==='operational_admin'||ordinaryRole($a['role_id']))){
   $q=$pdo->prepare('UPDATE twc_operational_auth SET last_step=? WHERE account_id=? AND last_step<? AND BINARY password_hash=BINARY ? AND BINARY totp_cipher=BINARY ?');$q->execute([$step,$a['id'],$step,$a['password_hash'],$a['totp_cipher']]);
   if($q->rowCount()===1){$reset();$_SESSION['operational_id']=(int)$a['id'];$_SESSION['operational_fingerprint']=operationalFingerprint($a);$_SESSION['staff_session']=staffSessionRegister($pdo,$a);auditEvent($pdo,'operational_login','success');$safe();}
  }
  auditEvent($pdo,'operational_login','failure');$_SESSION['auth_error']=true;$_SESSION['activation_error']='Autenticazione errata.';$safe();
 }
}
