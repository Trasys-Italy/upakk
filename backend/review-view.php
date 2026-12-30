<?php
declare(strict_types=1);
/**
 * TPS Core — sezione "Bozze da approvare" del pannello operativo.
 * Elenco bozze depositate da Muse; pagina di lettura con anteprima e, IN FONDO alla bozza,
 * i comandi Approva (pubblicazione immediata) e Richiedi modifiche (nota).
 * Inclusa da operational-view.php con $a, $reviewRows, $reviewDetail, $reviewSettings pronti.
 */
if (!isset($a) || !operationalSessionValid($a, $_SESSION)) { http_response_code(403); exit; }
$reviewDetail = $reviewDetail ?? null;
$reviewRows = $reviewRows ?? [];
$reviewSettings = ($reviewSettings ?? []) + ['keys' => [], 'notify_email' => '', 'muse_email' => '', 'auto_approve' => true, 'muse_social_notify' => false];
$reviewBase = $reviewBase ?? '?section=review&';
$canManageReviewKeys = !isset($reviewBaseIsPreview) && (roleAllows($a['role_id'], 'settings.operational') || roleAllows($a['role_id'], 'posts.publish') || roleAllows($a['role_id'], 'posts.manage'));
?>
<?php if (isset($_SESSION['op_notice'])): ?><p role="status" class="panel"><?= te($_SESSION['op_notice']) ?></p><?php unset($_SESSION['op_notice']); endif; ?>
<?php if (!empty($_SESSION['review_key_once'])): ?>
<section class="panel"><h2>Chiave API bozze (mostrata una sola volta)</h2>
<p>Copiala ora e consegnala a Muse in modo sicuro: lato server resta solo l'impronta.</p>
<p><code><?= e((string)$_SESSION['review_key_once']) ?></code></p></section>
<?php unset($_SESSION['review_key_once']); endif; ?>

<?php if ($reviewDetail === null): ?>
<section class="panel"><h2>Bozze da approvare</h2>
<?php if (!$reviewRows): ?><p>Nessuna bozza in attesa di approvazione.</p>
<?php else: ?><div class="table-wrap"><table><thead><tr><th>Titolo</th><th>Tipo</th><th>Punteggio</th><th>Depositata</th><th></th></tr></thead><tbody>
<?php foreach ($reviewRows as $r): ?><tr>
<td><?= e($r['title']) ?><br><small><?= e($r['description']) ?></small></td>
<td><?= e($r['type']) ?></td>
<td><?= $r['score'] === null ? '—' : e((string)$r['score']) . '/100' ?></td>
<td><?= e($r['created_at']) ?> UTC</td>
<td><a href="<?= e($reviewBase) ?>id=<?= (int)$r['id'] ?>">Leggi la bozza</a></td>
</tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>
<?php if ($canManageReviewKeys): ?>
<section class="panel"><h2>Impostazioni bozze</h2>
<p>Chiave API per il deposito bozze da Muse: <?= $reviewSettings['keys'] ? 'attiva (' . count($reviewSettings['keys']) . ' chiave/i valide)' : 'non ancora generata' ?>.</p>
<?php formStart(); ?><input type="hidden" name="back" value="review"><?php action('review_key_generate', 'Genera nuova chiave API'); ?>
<?php if ($reviewSettings['keys']): formStart(); ?><input type="hidden" name="back" value="review"><?php action('review_key_revoke', 'Revoca le chiavi API'); endif; ?>
<?php formStart(); ?>
<label>Email avviso bozza depositata <input type="email" name="notify_email" value="<?= e($reviewSettings['notify_email']) ?>" required></label>
<label>Email notifiche a Muse <input type="email" name="muse_email" value="<?= e($reviewSettings['muse_email']) ?>" required></label>
<label><input type="checkbox" name="auto_approve" value="1"<?= $reviewSettings['auto_approve'] ? ' checked' : '' ?>> Auto-approvazione: le bozze depositate si pubblicano subito (consigliato: attiva). Spenta, ogni bozza attende Approva.</label>
<label><input type="checkbox" name="muse_social_notify" value="1"<?= $reviewSettings['muse_social_notify'] ? ' checked' : '' ?>> Avviso diretto a Muse per i social a ogni approvazione (di norma spento: i social li fa Muse tramite l'iscrizione alla newsletter).</label>
<?php action('review_settings_save', 'Salva impostazioni'); ?>
</section>
<?php endif; ?>

<?php else: $d = $reviewDetail['decision']; $item = $reviewDetail['item']; ?>
<section class="panel"><p><a href="<?= e(rtrim($reviewBase, '&?')) ?>">&larr; Tutte le bozze da approvare</a></p>
<h2><?= e((string)($item['data']['title'] ?? $d['slug'])) ?></h2>
<p>Tipo: <?= e($d['type']) ?> · Indirizzo previsto: <code><?= e((string)$d['public_path']) ?></code>
<?= $d['score'] === null ? '' : ' · Punteggio qualità: ' . e((string)$d['score']) . '/100' ?>
· Depositata: <?= e($d['created_at']) ?> UTC · Stato: <?= e($d['status']) ?></p>
<?php if (!empty($item['data']['description'])): ?><p><em><?= e((string)$item['data']['description']) ?></em></p><?php endif; ?>
<?php if (!empty($d['cover_url'])): ?><p><img src="<?= e((string)$d['cover_url']) ?>" alt="" style="max-width:100%;height:auto"></p><?php endif; ?>
<?php if (!empty($reviewDetail['preview_url'])): ?>
<p><a href="<?= e((string)$reviewDetail['preview_url']) ?>" target="_blank" rel="noopener">Apri l'anteprima vera come apparirà sul sito</a> (nuova scheda, solo per te).</p>
<?php else: ?><p><em>Anteprima vera non disponibile (serve una pubblicazione del sito): sotto il testo completo della bozza.</em></p><?php endif; ?>
<h3>Testo della bozza</h3>
<pre style="white-space:pre-wrap"><?= e((string)$item['body']) ?></pre>
</section>

<?php if ($d['status'] === 'pending'): ?>
<section class="panel"><h2>Decisione</h2>
<p>Hai letto la bozza: <strong>Approva</strong> la pubblica subito sul web e avvisa Muse per la distribuzione immediata su Facebook, Instagram e newsletter. <strong>Richiedi modifiche</strong> la lascia non pubblicata e invia la tua nota a Muse.</p>
<?php formStart(); ?>
<input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
<label><input type="checkbox" name="confirm" value="1" required> Confermo: pubblica subito «<?= e((string)($item['data']['title'] ?? $d['slug'])) ?>» su <?= e((string)$d['public_path']) ?></label>
<?php action('review_approve', 'Approva e pubblica subito'); ?>
<?php formStart(); ?>
<input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
<label>Modifiche richieste (obbligatorio)<textarea name="note" rows="5" required maxlength="4000" placeholder="Scrivi qui cosa deve cambiare Muse"></textarea></label>
<?php action('review_changes', 'Richiedi modifiche'); ?>
</section>
<?php else: ?>
<section class="panel"><h2>Decisione registrata</h2>
<p>Stato: <?= e($d['status']) ?> · da <?= e((string)$d['decided_by']) ?> il <?= e((string)$d['decided_at']) ?> UTC</p>
<?php if (!empty($d['note'])): ?><p>Nota: <?= e((string)$d['note']) ?></p><?php endif; ?>
</section>
<?php endif; endif; ?>
