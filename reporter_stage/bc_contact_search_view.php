<?php if (!isset($bc['records']) || !function_exists('e')) return; ?>
<div class="card mb-3 border-primary-subtle"><div class="card-header"><strong>Business Central (Live)</strong> <span class="badge bg-primary"><?= count($bc['records']) ?><?= !empty($bc['partial']) ? ' bisherige Treffer' : ' Treffer' ?></span></div>
<div class="card-body">
<?php if (!$bc['ok']): ?><p class="text-warning">BC-Suche derzeit nicht verfügbar. Lokale Suchergebnisse stehen weiterhin zur Verfügung.</p>
<?php elseif ($bc['partial']): ?><p class="text-warning">Die BC-Suche ist unvollständig. Das Ergebnis ist kein verlässlicher Nachweis, dass keine weiteren Kontakte vorhanden sind.</p>
<?php elseif (!$bc['records']): ?><p class="text-muted">Keine BC-Treffer.</p><?php endif; ?>
<?php if (!empty($bc['issues'])): ?><ul class="small text-warning"><?php foreach (array_unique($bc['issues']) as $issue): ?><li><?= e($issue) ?></li><?php endforeach; ?></ul><?php endif; ?>
<?php if ($bc['records']): ?><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Nummer</th><th>Name</th><th>E-Mail</th><th>PLZ / Ort</th><th></th></tr></thead><tbody>
<?php foreach ($bc['records'] as $contact): $profile=bcMapContactToUser($contact); ?>
<tr><td><?= e($profile['id']) ?></td><td><?= e($profile['name']) ?></td><td><?= e($profile['email']) ?></td><td><?= e(trim(($profile['zipcode']??'').' '.($profile['city']??''))) ?></td><td>
<?php if ($profile['id'] || $profile['email']): ?><a class="btn btn-sm btn-outline-primary" href="index.php?<?= e(http_build_query(['action'=>'view','id'=>$profile['id']??'','email'=>$profile['email']??''])) ?>">Kontakt öffnen</a><?php endif; ?>
</td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</div></div>
