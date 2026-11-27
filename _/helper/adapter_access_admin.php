<?php
require_once __DIR__.'/config.php';
requireModule('adapter_services');
if (!isAdmin()) { http_response_code(403); exit('Nur Administratoren dürfen Freischaltungen verwalten.'); }
require_once __DIR__.'/adapter_access.php';
$error=''; $notice=''; $rows=[];
try {
    $db=getDb();
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (!verifyCsrf()) { http_response_code(403); exit('Ungültiges Formular-Token.'); }
        $email=adapterAccessEmail((string)($_POST['email']??''));
        $reason=trim((string)($_POST['reason']??''));
        $action=$_POST['action']??'';
        if (!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>254 || strlen($reason)>500 || !in_array($action,['allow','revoke'],true)) {
            $error='Bitte eine gültige E-Mail-Adresse und einen Grund mit höchstens 500 Bytes eingeben.';
        } else {
            $q=$db->prepare('INSERT INTO adapter_access_allowlist (email,enabled,reason,updated_by,updated_at) VALUES (?,?,?,?,CURRENT_TIMESTAMP) ON DUPLICATE KEY UPDATE enabled=VALUES(enabled),reason=VALUES(reason),updated_by=VALUES(updated_by),updated_at=CURRENT_TIMESTAMP');
            $q->execute([$email,$action==='allow'?1:0,$reason,(string)($_SESSION['admin_user']??'Admin')]);
            header('Location: adapter_access_admin.php?saved=1'); exit;
        }
    }
    $rows=$db->query('SELECT email,enabled,reason,updated_by,updated_at FROM adapter_access_allowlist ORDER BY enabled DESC,email')->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('Adapter access administration: '.get_class($e));
    $error='Freischaltungsliste nicht verfügbar. Bitte Datenbankverbindung und Migration 003 prüfen.';
}
require_once __DIR__.'/layout.php';
layoutStart('E-Mail-Freischaltungen','adapter_services');
?>
<div class="card"><div class="card-body">
<h1 class="h4">E-Mail-Freischaltungen</h1>
<p>Diese Adressen dürfen die Mitgliedschaftsprüfung ohne NAV-/BC-Eintrag bestehen. Ein vorhandenes Benutzerkonto und ein gültiges Passwort bleiben erforderlich. Gesperrte Konten werden nicht entsperrt.</p>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif ?>
<?php if (isset($_GET['saved']) && !$error): ?><div class="alert alert-success">Freischaltung gespeichert.</div><?php endif ?>
<form method="post" class="row g-3 mb-4">
<input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
<input type="hidden" name="action" value="allow">
<div class="col-md-5"><label class="form-label" for="email">E-Mail-Adresse</label><input id="email" name="email" type="email" maxlength="254" required class="form-control" value="<?= e($_POST['email']??'') ?>"></div>
<div class="col-md-5"><label class="form-label" for="reason">Grund / Notiz</label><input id="reason" name="reason" maxlength="500" class="form-control" value="<?= e($_POST['reason']??'') ?>"></div>
<div class="col-md-2 d-flex align-items-end"><button class="btn btn-primary">Freischalten</button></div>
</form>
<div class="table-responsive"><table class="table"><thead><tr><th>E-Mail-Adresse</th><th>Status</th><th>Grund</th><th>Geändert von / am</th><th>Aktion</th></tr></thead><tbody>
<?php foreach ($rows as $row): ?><tr><td><?= e($row['email']) ?></td><td><?= $row['enabled']?'Freigeschaltet':'Widerrufen' ?></td><td><?= e($row['reason']) ?></td><td><?= e($row['updated_by']) ?><br><?= e($row['updated_at']) ?></td><td>
<form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="email" value="<?= e($row['email']) ?>"><input type="hidden" name="reason" value="<?= e($row['reason']) ?>"><input type="hidden" name="action" value="<?= $row['enabled']?'revoke':'allow' ?>"><button class="btn btn-sm btn-outline-secondary"><?= $row['enabled']?'Widerrufen':'Freischalten' ?></button></form>
</td></tr><?php endforeach ?>
</tbody></table></div>
<p class="text-muted">Ein Widerruf entfernt die Ausnahme. Reguläre Mitgliedschaftsrechte bleiben bestehen.</p>
</div></div>
<?php layoutEnd(); ?>
