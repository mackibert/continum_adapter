<?php
require_once __DIR__.'/config.php';
requireModule('mitglieder');
require_once __DIR__.'/adapter_access.php';
require_once __DIR__.'/lib/adapter_activation.php';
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
            $returnMember=null;
            if (isset($_POST['member_uid'])) {
                $memberQuery=$db->prepare('SELECT uid,id,email FROM user WHERE uid = ?');
                $memberQuery->execute([(int)$_POST['member_uid']]);
                $returnMember=$memberQuery->fetch(PDO::FETCH_ASSOC);
                if (!$returnMember || adapterAccessEmail((string)$returnMember['email'])!==$email) {
                    http_response_code(400); exit('Kontakt und E-Mail-Adresse stimmen nicht überein. Bitte die Kontaktseite neu laden.');
                }
            }
            $mailSent=true;
            $mailFailure='';
            if ($action==='allow') {
                $db->beginTransaction();
                require_once __DIR__.'/bc_member_lookup.php';
                adapterAccessEnsureUser($db, $email, static function($address) use ($db) {
                    return adapterAccessProfile($db, $address, 'bcmlLookup', 'bcMapContactToUser');
                });
                $password=adapterActivationPrepare($db,$email,$reason,(string)($_SESSION['admin_user']??'Admin'));
                $db->commit();
                $mailSent=adapterActivationSend($email,$password,null,$mailFailure);
                unset($password);
            } else {
            $q=$db->prepare('INSERT INTO adapter_access_allowlist (email,enabled,reason,updated_by,updated_at) VALUES (?,?,?,?,CURRENT_TIMESTAMP) ON DUPLICATE KEY UPDATE enabled=VALUES(enabled),reason=VALUES(reason),updated_by=VALUES(updated_by),updated_at=CURRENT_TIMESTAMP');
            $q->execute([$email,0,$reason,(string)($_SESSION['admin_user']??'Admin')]);
            }
            $message=$action==='allow'
                ? ($mailSent ? 'E-Mail-Adresse freigeschaltet. Neues Passwort wurde per E-Mail versendet.' : 'Freischaltung und neues Passwort gespeichert, aber E-Mail-Versand fehlgeschlagen. '.$mailFailure.' Nicht erneut freischalten, bevor die Ursache geprüft wurde.')
                : 'Freischaltung widerrufen.';
            if ($returnMember) {
                setFlash($mailSent?'success':'warning', $message);
                header('Location: index.php?'.http_build_query(['action'=>'view','uid'=>$returnMember['uid'],'id'=>$returnMember['id'],'email'=>$returnMember['email']]));
                exit;
            }
            setFlash($mailSent?'success':'warning', $message);
            header('Location: adapter_access_admin.php'); exit;
        }
    }
    $rows=$db->query('SELECT email,enabled,reason,updated_by,updated_at FROM adapter_access_allowlist ORDER BY enabled DESC,email')->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    error_log('Adapter access administration: '.get_class($e));
    $error='Freischaltungsliste nicht verfügbar. Bitte Datenbankverbindung und Migration 003 prüfen.';
}
// Read-only checks also work after a failed send without resetting another password.
$mailSetupIssues=[];
$templatePath=__DIR__.'/mail_templates/freischaltung.html';
if (!is_readable($templatePath) || filesize($templatePath)===0) $mailSetupIssues[]='DHS-Mailvorlage mail_templates/freischaltung.html fehlt, ist leer oder nicht lesbar.';
foreach (['SMTP_HOST','SMTP_FROM'] as $key) if (trim(env($key))==='') $mailSetupIssues[]=$key.' ist auf diesem Server nicht gesetzt.';
require_once __DIR__.'/layout.php';
layoutStart('E-Mail Freischaltung','adapter_access','mitglieder');
?>
<div class="card"><div class="card-body">
<h1 class="h4">E-Mail Freischaltung</h1>
<p>Diese Adressen dürfen die Mitgliedschaftsprüfung ohne NAV-/BC-Eintrag bestehen. Bei jeder Freischaltung wird ein neues achtstelliges Passwort aus Buchstaben und Ziffern erstellt und an die angegebene E-Mail-Adresse gesendet. Ein bisheriges Passwort wird ersetzt. Gesperrte Konten werden nicht entsperrt.</p>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif ?>
<?php foreach ($mailSetupIssues as $issue): ?><div class="alert alert-warning"><?= e($issue) ?> Bitte vor einer weiteren Freischaltung beheben.</div><?php endforeach ?>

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
