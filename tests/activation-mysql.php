<?php
declare(strict_types=1);
// Attivazione del backend nella pagina vera (/backend/) con database: file activation-key.txt → chiave → Amministratore Tecnico.
function ok(bool $v,string $why):void{if(!$v)throw new RuntimeException('FAIL: '.$why);}
$root=new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4','root','ci-only-root',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$dbn='acct_upk_stage';$root->exec("DROP DATABASE IF EXISTS $dbn");$root->exec("CREATE DATABASE $dbn");
$t=realpath(sys_get_temp_dir()).'/tps-act-'.bin2hex(random_bytes(4));$www="$t/www";$priv="$t/priv/staging";mkdir($www,0755,true);mkdir($priv,0700,true);chmod("$t/priv",0700);
exec('cp -a '.escapeshellarg(dirname(__DIR__).'/backend').' '.escapeshellarg("$www/backend"));
// il Core ammette solo "localhost" (socket); il MySQL di prova risponde in TCP
$sc="$www/backend/site-config.php";$src=str_replace(['mysql:host=localhost','mysql:host=\'.($db[\'host\'] ?? \'localhost\')'],'mysql:host=127.0.0.1',(string)file_get_contents($sc));file_put_contents($sc,preg_replace('/(new PDO\(\s*[\'"]mysql:host=)localhost/','${1}127.0.0.1',$src));
file_put_contents("$priv/config.php",'<?php return '.var_export(['environment'=>'staging','database'=>['name'=>$dbn,'user'=>'root','password'=>'ci-only-root','host'=>'localhost','port'=>3306]],true).';');chmod("$priv/config.php",0600);
file_put_contents("$t/router.php",'<?php $_SERVER["HTTPS"]="on";$_SERVER["HTTP_HOST"]="staging.upakk.com";if(parse_url($_SERVER["REQUEST_URI"],PHP_URL_PATH)!=="/backend/"){http_response_code(404);exit;}chdir('.var_export("$www/backend",true).');require '.var_export("$www/backend/index.php",true).';');
$port=random_int(20000,40000);$env=['TWC_PRIVATE_DIR'=>$priv,'PATH'=>getenv('PATH')];
$srv=proc_open([PHP_BINARY,'-S',"127.0.0.1:$port",'-t',$www,"$t/router.php"],[1=>['file',"$t/log",'a'],2=>['file',"$t/log",'a']],$p,null,$env);
$jar=[];$http=function(?array $post=null)use($port,&$jar):string{
 for($i=0;$i<4;$i++){$c=curl_init("http://127.0.0.1:$port/backend/");$loc=false;
  curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>30,CURLOPT_HTTPHEADER=>['Accept-Language: it','Cookie: '.implode('; ',array_map(fn($k,$v)=>"$k=$v",array_keys($jar),$jar))],CURLOPT_HEADERFUNCTION=>function($c,$h)use(&$jar,&$loc){if(preg_match('/^Set-Cookie:\s*([^=]+)=([^;]*)/i',$h,$m))$jar[$m[1]]=$m[2];if(stripos($h,'Location:')===0)$loc=true;return strlen($h);}]);
  if($post!==null){curl_setopt($c,CURLOPT_POSTFIELDS,http_build_query($post));}
  $b=(string)curl_exec($c);if(!$loc)return $b;$post=null;}
 return $b;};
$csrf=fn(string $h)=>preg_match('/name="csrf" value="([a-f0-9]+)"/',$h,$m)?$m[1]:'';
$totp=function(string $b32):string{$bits='';foreach(str_split($b32) as $c)$bits.=str_pad(decbin(strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567',$c)),5,'0',STR_PAD_LEFT);$s='';foreach(str_split($bits,8) as $x)if(strlen($x)===8)$s.=chr(bindec($x));$h=hash_hmac('sha1',pack('N2',0,intdiv(time(),30)),$s,true);$o=ord($h[19])&15;return str_pad((string)((unpack('N',substr($h,$o,4))[1]&0x7fffffff)%1000000),6,'0',STR_PAD_LEFT);};
$file="$www/activation-key.txt";$key='Cir0Marina2026Kr';
try{
 for($i=0;$i<50&&!@fsockopen('127.0.0.1',$port);$i++)usleep(100000);
 $h=$http();ok(str_contains($h,'Prima configurazione')&&str_contains($h,'activation-key.txt')&&!str_contains($h,'name="token"'),'senza file: istruzioni, nessun modulo. '.strip_tags(substr($h,-600)).file_get_contents("$t/log"));
 file_put_contents($file,'troppo-corta');$h=$http();ok(str_contains($h,'non è valido')&&!str_contains($h,'name="token"'),'file non valido');
 file_put_contents($file,"$key\r\n");$h=$http();ok(str_contains($h,'name="token"')&&!str_contains($h,$key),'file valido: si chiede la chiave');ok(!file_exists($file),'file cancellato dalla cartella pubblica');
 $h=$http(['csrf'=>$csrf($h),'action'=>'token','token'=>'Cir0Marina2026KX']);ok(!str_contains($h,'totp-secret'),'chiave diversa rifiutata');
 $h=$http();$h=$http(['csrf'=>$csrf($h),'action'=>'token','token'=>$key]);ok(preg_match('/id="totp-secret">([A-Z2-7]+)</',$h,$m)===1,'chiave accettata: creazione dell\'amministratore');
 $h=$http(['csrf'=>$csrf($h),'action'=>'enroll','username'=>'tecnico','email'=>'t@example.test','password'=>'password-di-prova-lunga','confirm'=>'password-di-prova-lunga','otp'=>$totp($m[1])]);
 ok(str_contains($h,'Chiavi di recupero'),'amministratore creato');ok(!is_file("$priv/activation.token"),'chiave consumata');
 ok((int)$root->query("SELECT COUNT(*) FROM $dbn.twc_admin")->fetchColumn()===1,'un amministratore nel database');
 $jar=[];file_put_contents($file,'AltraChiave12345');$h=$http();ok(str_contains($h,'Accesso riservato')&&!str_contains($h,'name="token"')&&!is_file("$priv/activation.token")&&!file_exists($file),'a backend attivo una nuova chiave non ha effetto');
 echo "Attivazione del backend da file nella pagina vera: OK\n";
}finally{proc_terminate($srv);exec('rm -rf '.escapeshellarg($t));$root->exec("DROP DATABASE IF EXISTS $dbn");}
