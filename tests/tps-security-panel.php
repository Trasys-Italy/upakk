<?php
declare(strict_types=1);
// Pannello TPS Security nella sezione Sicurezza: stati, nessun secret in pagina, permessi.
require __DIR__.'/../backend/rbac-core.php';require __DIR__.'/../backend/i18n.php';
require __DIR__.'/../tps/plugins/tps-security/src/TpsSecurity.php';
function e(string $s):string{return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function formStart():void{echo '<form method="post">';}
function field(string $name,string $label,string $type='text',string $auto='off'):void{echo '<label>'.e($label).'<input name="'.e($name).'" type="'.e($type).'"></label>';}
function action(string $name,string $label):void{echo '<button name="action" value="'.e($name).'">'.e($label).'</button></form>';}
$d=sys_get_temp_dir().'/tps-panel-'.bin2hex(random_bytes(4));mkdir($d,0700);$d=realpath($d);file_put_contents($d.'/app.key',base64_encode(random_bytes(32)));chmod($d.'/app.key',0600);
$http=fn($u,$f)=>['status'=>200,'body'=>json_encode(['success'=>true,'hostname'=>'www.upakk.com','action'=>'tps_security_test'])];
session_start();$_SESSION=['auth'=>true,'csrf'=>'x'];$view='dashboard';
$render=function(?TpsSecurity $tpsSecurity)use($view){ob_start();require __DIR__.'/../tps/plugins/tps-security/src/admin-view.php';return ob_get_clean();};
$h=$render(null);if(!str_contains($h,'role="alert"'))throw new RuntimeException('unavailable state');
$s=TpsSecurity::forInstall($d,['www.upakk.com'],$http);
$h=$render($s);if(substr_count($h,'<form')!==1||substr_count($h,'name="otp"')!==1||!str_contains($h,'value="tps_security_save"')||!str_contains($h,'name="service_login"')||str_contains($h,' checked'))throw new RuntimeException('setup state');
if(!str_contains($h,'href="https://dash.cloudflare.com/?to=/:account/turnstile" target="_blank" rel="noopener noreferrer"'))throw new RuntimeException('Cloudflare link missing');
$secret='0x4AAAAAAAB_cdEfGhIjKlMnOpQrStUvWxYz012345';$s->saveKeys('0x4AAAAAAAB_cdEfGhIjKlMn',$secret,['www.upakk.com','www.altro-template.example']);
$s->activate(['smtp'=>true,'login'=>true],'t1','');
$h=$render($s);
foreach(['value="tps_security_save"','data-sitekey="0x4AAAAAAAB_cdEfGhIjKlMn"','www.altro-template.example','name="service_smtp" value="1" checked','Recupero password'] as $t)if(!str_contains($h,$t))throw new RuntimeException('ready state lacks '.$t);
if(str_contains($h,$secret))throw new RuntimeException('secret in page');
if(!function_exists('webCoreSiteDefinition')){function webCoreSiteDefinition():array{return ['antispam_services'=>['login','newsletter']];}}
$h=$render($s);if(!str_contains($h,'name="service_smtp" value="1" disabled')||!str_contains($h,'name="service_login" value="1" checked'))throw new RuntimeException('unconnected services must be disabled');
require_once __DIR__.'/../tps/plugins/tps-security/src/admin.php';
tpsSecurityAdminHandle($s,'tps_security_save',['site_key'=>'0x4AAAAAAAB_cdEfGhIjKlMn','domains'=>"www.upakk.com\nwww.altro-template.example",'service_login'=>'1','service_smtp'=>'1'],'');
if(!$s->enabled('login')||$s->enabled('smtp'))throw new RuntimeException('unconnected services must not be enabled');
foreach(['tps_security_save'] as $a)if(backendActionPermission($a)!=='security.manage')throw new RuntimeException('permission '.$a);
if(roleAllows('operational_admin','security.manage'))throw new RuntimeException('operational admin must not manage security');
foreach(glob($d.'/{,.}*',GLOB_BRACE) as $f)if(is_file($f))unlink($f);rmdir($d);
echo "TPS Security panel states, secret hygiene and permissions passed\n";
