<?php
declare(strict_types=1);
/** Identità del sito (backend/site.php): marchio per lo User-Agent, slug per gli ID. */
function tpsShipSite(): array {
 $s = function_exists('webCoreSiteDefinition') ? webCoreSiteDefinition() : [];
 return ['brand' => (string)($s['brand'] ?? $s['project'] ?? 'TPS'), 'slug' => (string)($s['slug'] ?? 'tps'), 'domain' => (string)($s['domain'] ?? '')];
}
function tpsShipUserAgent(string $part): string {
 $s = tpsShipSite();
 return preg_replace('/[^A-Za-z0-9-]/', '', $s['brand']).'-'.$part.'/1.0'.($s['domain'] !== '' ? ' (+https://'.$s['domain'].')' : '');
}
