<?php
declare(strict_types=1);
// Modulo newsletter del tema: con il campo nascosto name="action" la proprietà form.action restituisce il campo e non
// l'indirizzo. L'invio deve leggere l'attributo (difetto trovato il 07/12/2026: nessuna iscrizione possibile dal sito).
$src = (string)file_get_contents(__DIR__ . '/../tps/themes/tps-base/components/NewsletterForm.astro');
if (str_contains($src, 'name="action"') && preg_match('/fetch\(\s*f\.action\b/', $src)) throw new RuntimeException('FAIL: il modulo invia a f.action');
if (!str_contains($src, "fetch(f.getAttribute('action')")) throw new RuntimeException("FAIL: il modulo deve inviare a f.getAttribute('action')");
echo "Modulo newsletter: invio all'indirizzo del modulo (non al campo action) — OK\n";

// Riquadro a fine articolo (tema 0.6.4): uno solo, dentro la pagina, nascosto finché il servizio non risponde, mai un popup.
$theme = __DIR__ . '/../tps/themes/tps-base/';
$post = (string)file_get_contents($theme . 'views/Post.astro');
$box = (string)file_get_contents($theme . 'components/NewsletterBox.astro');
if (substr_count($post, '<NewsletterBox ') !== 1 || strpos($post, '<NewsletterBox ') < strpos($post, '</article>')) throw new RuntimeException("FAIL: un solo riquadro, dopo l'articolo");
if (!preg_match('/<section [^>]*data-nl-box data-nl-once hidden>/', $box)) throw new RuntimeException('FAIL: il riquadro deve nascere nascosto');
if (preg_match('/position:\s*(fixed|sticky)|<dialog|role="dialog"/', $box)) throw new RuntimeException('FAIL: il riquadro non è un popup');
if (!preg_match("/CustomEvent\('tps:newsletter', \{ detail: \{ form: [^}]*input\[name=source\]/", $src)) throw new RuntimeException("FAIL: l'evento deve contenere solo il punto del sito");
echo "Riquadro newsletter a fine articolo — OK\n";
