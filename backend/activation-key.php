<?php
declare(strict_types=1);
// Attivazione del backend con un file (procedura del titolare, 17/12/2026): si carica activation-key.txt, con una chiave di
// 16 caratteri (lettere e numeri), nella cartella principale del sito via FTP o File Manager di cPanel e si riporta la stessa
// chiave nella pagina /backend/. La cartella è pubblica: il file non è servito dal web (.htaccess) e alla prima apertura del
// pannello il Core lo cancella, tenendo solo l'impronta SHA-256 nella cartella privata (activation.token, 24 ore, una volta).
const TWC_ACTIVATION_KEY_FILE='activation-key.txt';

/** Chiave letta dal file (tollera BOM, spazi e a capo degli editor di testo); null se non ha il formato richiesto. */
function activationKeyParse(string $raw):?string{
 $k=trim(preg_replace('/^\xEF\xBB\xBF/','',$raw));
 // almeno 8 caratteri diversi: scarta chiavi come 1111111111111111
 return preg_match('/^[A-Za-z0-9]{16}$/D',$k)&&strlen(count_chars($k,3))>=8?$k:null;
}

/**
 * Acquisisce il file dalla cartella del sito. Da chiamare solo se non esiste ancora un Amministratore Tecnico.
 * @return string none = file assente; imported = chiave acquisita e file cancellato; invalid = formato sbagliato;
 *                undeletable = il file non si può cancellare: la chiave non viene accettata finché resta pubblica
 */
function activationKeyImport(string $docroot,string $dir):string{
 $f=rtrim($docroot,'/').'/'.TWC_ACTIVATION_KEY_FILE;clearstatcache(true,$f);
 if(!is_file($f)&&!is_link($f))return 'none';
 if(is_link($f)||filesize($f)>256)return 'invalid';
 $raw=@file_get_contents($f);$key=is_string($raw)?activationKeyParse($raw):null;
 if($key===null)return 'invalid';
 if(!@unlink($f))return 'undeletable';
 $tmp=$dir.'/activation.token.'.bin2hex(random_bytes(6));
 if(file_put_contents($tmp,'sha256:'.hash('sha256',$key),LOCK_EX)===false||!chmod($tmp,0600)||!rename($tmp,$dir.'/activation.token')){@unlink($tmp);throw new RuntimeException('activation key');}
 clearstatcache(true,$dir.'/activation.token');
 return 'imported';
}
