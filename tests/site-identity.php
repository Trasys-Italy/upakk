<?php
declare(strict_types=1);
// Core e plugin comuni senza riferimenti a uPakk; un pacchetto di un altro sito con residui viene fermato.
require __DIR__.'/../scripts/check-site-identity.php';
function ok(bool $v,string $why):void{if(!$v)throw new RuntimeException('FAIL: '.$why);}
$repo=dirname(__DIR__);
$f=siteIdentityCommon($repo);ok($f===[],"parti comuni:\n".implode("\n",$f));
$t=realpath(sys_get_temp_dir()).'/tps-ident-'.bin2hex(random_bytes(4));mkdir("$t/backend",0755,true);
$site=['project'=>'ESEMPIO','brand'=>'Esempio','slug'=>'esempio','owner'=>'Esempio srl','domain'=>'esempio.it','version'=>'0.1.0','session_prefix'=>'ESE','private_dir'=>'esempio-private','environments'=>['production'=>['host'=>'www.esempio.it','enabled'=>true,'db_name_pattern'=>'/^[a-z0-9]+_ese_prod$/D']]];
$write=function(array $s)use($t):array{$f="$t/backend/site.php";if(is_file($f))unlink($f);file_put_contents($f,'<?php return '.var_export($s,true).';');return $s;};
$run=function()use($t,$repo):int{exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg("$repo/scripts/check-site-identity.php").' --pacchetto '.escapeshellarg($t).' 2>&1',$o,$rc);return $rc;};
try{
 $write($site);file_put_contents("$t/index.html",'<h1>Esempio</h1>');file_put_contents("$t/backend/a.php","<?php // sorgente edomea/upakk\necho 'ok';");
 ok($run()===0,'sito pulito (i commenti PHP non contano)');
 file_put_contents("$t/index.html",'<a href="https://www.upakk.com/">x</a>');ok($run()===1,'residuo in una pagina');file_put_contents("$t/index.html",'x');
 file_put_contents("$t/backend/a.php","<?php echo 'uPakk';");ok($run()===1,'residuo in una stringa PHP');unlink("$t/backend/a.php");
 touch("$t/og-upakk.png");ok($run()===1,'residuo nel nome di un file');unlink("$t/og-upakk.png");
 $write(['session_prefix'=>'UPK']+$site);ok($run()===1,'prefisso di sessione di uPakk');
 $s=$site;$s['environments']['production']['db_name_pattern']='/^[a-z0-9]+_upk_prod$/D';$write($s);ok($run()===1,'database di uPakk');
 $write(['domain'=>'upakk.com','slug'=>'upakk']+$site);ok($run()===0,'pacchetto di uPakk: controllo non necessario');
 $write(['slug'=>'upakk']+$site);ok($run()===1,'slug di uPakk su un altro dominio');
}finally{exec('rm -rf '.escapeshellarg($t));}
echo "Identità del sito: parti comuni pulite, residui di uPakk fermati nei pacchetti degli altri siti — OK\n";
