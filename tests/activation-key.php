<?php
declare(strict_types=1);
// File activation-key.txt: formato della chiave, acquisizione (solo impronta, file cancellato), rifiuti; regola .htaccess.
require __DIR__.'/../backend/activation-key.php';
function ok(bool $v,string $why):void{if(!$v)throw new RuntimeException('FAIL: '.$why);}
$k='Cir0Marina2026Kr';
foreach([$k,"$k\r\n","\xEF\xBB\xBF$k\n","  $k  "] as $raw)ok(activationKeyParse($raw)===$k,'chiave valida: '.json_encode($raw));
foreach(['','Cir0Marina2026K',$k.'x','Cir0 Marina 026K','Cir0Marina2026K!','1111111111111111',"$k\n$k"] as $raw)ok(activationKeyParse($raw)===null,'chiave da rifiutare: '.$raw);
$t=realpath(sys_get_temp_dir()).'/tps-akey-'.bin2hex(random_bytes(4));mkdir("$t/www",0755,true);mkdir("$t/priv",0700);$f="$t/www/activation-key.txt";$tok="$t/priv/activation.token";
try{
 ok(activationKeyImport("$t/www","$t/priv")==='none'&&!is_file($tok),'file assente');
 file_put_contents($f,'corta');ok(activationKeyImport("$t/www","$t/priv")==='invalid'&&!is_file($f)&&!is_file($tok),'formato sbagliato: nessuna attivazione, file cancellato');
 file_put_contents($f,$k);ok(activationKeyImport("$t/www","$t/priv",true)==='none'&&!is_file($f)&&!is_file($tok),'amministratore presente: file cancellato e ignorato');
 file_put_contents($f,$k);touch($f,time()-90000);ok(activationKeyImport("$t/www","$t/priv")==='expired'&&!is_file($f)&&!is_file($tok),'file di oltre 24 ore rifiutato');
 file_put_contents($f,"$k\r\n");ok(activationKeyImport("$t/www","$t/priv")==='imported','acquisita');
 ok(!file_exists($f),'file pubblico cancellato');
 ok(file_get_contents($tok)==='sha256:'.hash('sha256',$k)&&(fileperms($tok)&0777)===0600,'nella cartella privata solo l\'impronta, 0600');
 ok(count(glob("$t/priv/*"))===1,'nessun file temporaneo residuo');
 file_put_contents("$t/altro",$k);symlink("$t/altro",$f);ok(activationKeyImport("$t/www","$t/priv")==='invalid'&&is_file("$t/altro")&&!is_link($f),'collegamento simbolico rifiutato');
}finally{exec('rm -rf '.escapeshellarg($t));}
$ht=(string)file_get_contents(__DIR__.'/../public/.htaccess');ok(preg_match('~<Files "activation-key\.txt">\s*Require all denied\s*</Files>~',$ht)===1,'.htaccess: file non leggibile dal web');
foreach(['scripts/release-package.sh','.github/workflows/deploy-staging.yml'] as $p)ok(str_contains((string)file_get_contents(__DIR__.'/../'.$p),'--exclude=/activation-key.txt'),$p.': il deploy non cancella la chiave appena caricata');
echo "Chiave di attivazione da file: formato, acquisizione, cancellazione e rifiuti — OK\n";
