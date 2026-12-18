<?php
// Esegue backend/pudo/api.php da riga di comando come una GET su staging (per i test). Uso: php api-cli.php 'action=nearest&cc=IT&lat=..'
parse_str($argv[1] ?? '', $_GET);
$_SERVER['REQUEST_METHOD'] = 'GET'; $_SERVER['HTTPS'] = 'on';
require __DIR__.'/../../../backend/site-config.php';
$_SERVER['HTTP_HOST'] = webCoreSiteDefinition()['environments']['staging']['host'];
require __DIR__.'/../../../backend/pudo/api.php';
