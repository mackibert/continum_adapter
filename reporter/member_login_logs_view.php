<?php
// Included only from the authenticated member detail page.
if (!defined('DHS_MEMBER_LOGIN_LOG_VIEW') || !hasModule('mitglieder')) return;
require_once __DIR__.'/member_login_logs.php';
$memberEmail=(string)($user['email']??'');
$memberLoginEntries=memberLoginLogs(env('USER_LOG_DIR'), $memberEmail);
try {
    $memberLoginEntries=array_merge($memberLoginEntries, memberLoginAuditEntries(getDb(), $memberEmail));
} catch (Throwable) {}
usort($memberLoginEntries, static fn(array $a,array $b): int =>
    (strtotime((string)($b['time']??''))?:0) <=> (strtotime((string)($a['time']??''))?:0)
);
$memberLoginEntries=array_slice($memberLoginEntries,0,200);
if ($memberLoginEntries): ?>
<details class="card mb-4">
    <summary class="card-header py-3"><i class="bi bi-box-arrow-in-right me-2"></i>Login-Protokolle <span class="badge bg-secondary"><?= count($memberLoginEntries) ?></span></summary>
    <div class="card-body">
        <p class="text-muted">Neueste Einträge zuerst · Dateiprotokolle in UTC, Adapter-Audit in Datenbankzeit · maximal 200 Ereignisse.</p>
        <div class="table-responsive"><table class="table table-sm align-middle">
            <thead><tr><th>Zeit</th><th>Komponente / Versuch</th><th>Schritt / Ergebnis</th><th>Diagnose</th></tr></thead>
            <tbody><?php foreach ($memberLoginEntries as $entry): ?>
                <tr><td class="text-nowrap"><?= e($entry['time']) ?></td>
                <td><?= e($entry['component']) ?><br><small class="font-monospace"><?= e($entry['attempt']) ?></small></td>
                <td><?= e($entry['step']) ?></td><td><pre class="mb-0 text-wrap"><?= e(json_encode($entry['data'],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)) ?></pre></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
    </div>
</details>
<?php endif; ?>
