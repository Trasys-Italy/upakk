<?php
// Identità pubblica del progetto (nessun segreto: il repository è pubblico).
// Percorsi privati, credenziali DB, chiavi e token stanno SOLO nella directory privata
// fuori dal webroot (vedi docs/configurazione.md).
return [
 'project' => 'UPAKK',
 // Marchio come si scrive nei testi (pannello, email, backup) e ragione sociale di chi paga (es. annunci): facoltativi.
 'brand' => 'uPakk',
 'legal_name' => 'Aloisio Elettronica e Tlc sas',
 'langs' => 'it,en,pl', // lingue pubblicate (facoltativo): hreflang attesi dal controllo di salute del SEO Manager
 // Moduli di questo sito collegati all'AntiSpam (facoltativo, senza = tutti): gli altri servizi non si possono accendere dal pannello.
 'antispam_services' => ['login', 'password_recovery', 'registration', 'newsletter'],
 'slug' => 'upakk',
 'owner' => 'uPakk – Aloisio sas',
 'domain' => 'upakk.com',
 'version' => '0.1.0',
 'session_prefix' => 'UPK',
 // Nome della directory privata sotto la home dell'hosting: <home>/<private_dir>/<ambiente>
 // Sovrascrivibile con la variabile d'ambiente TWC_PRIVATE_DIR (percorso assoluto completo).
 'private_dir' => 'upakk-private',
 // Pubblicazione in produzione dal pannello tecnico dello staging (backend/release/, .github/workflows/tps-release.yml):
 // repository e branch collaudato sullo staging; il workflow comune legge da qui anche i domini degli ambienti.
 'release' => ['repository' => 'edomea/upakk', 'branch' => 'main', 'workflow' => 'tps-release.yml'],
 'environments' => [
  'staging' => [
   'host' => 'staging.upakk.com',
   'enabled' => true,
   // Il nome del database deve rispettare il pattern: impedisce a uno staging di puntare al DB di produzione.
   'db_name_pattern' => '/^[a-z0-9]+_upk_stage$/D',
  ],
  'production' => [
   // Portale www.upakk.com (decisione del titolare 02/12/2026: Core e plugin del portale direttamente in produzione).
   'host' => 'www.upakk.com',
   'enabled' => true,
   'db_name_pattern' => '/^[a-z0-9]+_upk_prod$/D',
   // Sezioni non attive sul portale: l'e-commerce resta in sviluppo sullo staging e i suoi file non vengono pubblicati.
   'sections_off' => ['commerce', 'logistics', 'products', 'stock'],
  ],
 ],
];
