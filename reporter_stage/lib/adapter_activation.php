<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/adapter_access.php';

function adapterActivationPassword(): string
{
    $alphabet='ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
    do {
        $password='';
        for ($i=0; $i<8; $i++) $password.=$alphabet[random_int(0,strlen($alphabet)-1)];
    } while (!preg_match('/[A-Za-z]/',$password) || !preg_match('/[0-9]/',$password));
    return $password;
}

/** Caller commits the password and grant together before sending any email. */
function adapterActivationPrepare(PDO $db, string $email, string $reason, string $actor): string
{
    if (!$db->inTransaction()) throw new LogicException('Activation requires a transaction');
    $email=adapterAccessEmail($email);
    if (!filter_var($email,FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Invalid email');
    $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $q=$db->prepare('SELECT uid,email FROM user WHERE LOWER(TRIM(email))=? LIMIT 2'.($mysql?' FOR UPDATE':''));
    $q->execute([$email]); $users=$q->fetchAll(PDO::FETCH_ASSOC);
    if (count($users)!==1) throw new RuntimeException('Activation requires an unambiguous user');
    $password=adapterActivationPassword();
    // Java login still uses user.password; the PHP adapter uses its own hashed credential.
    $db->prepare('UPDATE user SET password=? WHERE uid=?')->execute([$password,$users[0]['uid']]);
    $subject='user:'.$users[0]['uid'];
    try {
        $q=$db->prepare('SELECT subject FROM adapter_credentials WHERE subject=?');
        $q->execute([$subject]);
        $hasCredential=$q->fetchColumn()!==false;
    } catch (PDOException $e) {
        if ($e->getCode()!=='42S02' && !($e->getCode()==='HY000' && str_contains($e->getMessage(),'no such table'))) throw $e;
        $hasCredential=null; // Legacy installation without the PHP adapter tables.
    }
    if ($hasCredential!==null) {
        $hash=password_hash($password,PASSWORD_DEFAULT);
        if ($hasCredential) {
            $db->prepare('UPDATE adapter_credentials SET principal=?,password_hash=?,version=version+1,updated_at=? WHERE subject=?')
                ->execute([$users[0]['email'],$hash,time(),$subject]);
        } else {
            $db->prepare('INSERT INTO adapter_credentials(subject,principal,password_hash,version,updated_at) VALUES(?,?,?,1,?)')
                ->execute([$subject,$users[0]['email'],$hash,time()]);
        }
        $db->prepare('UPDATE adapter_sessions SET revoked_at=? WHERE subject=? AND revoked_at IS NULL')->execute([time(),$subject]);
        $db->prepare('UPDATE adapter_tokens SET consumed_at=? WHERE subject=? AND consumed_at IS NULL')->execute([time(),$subject]);
    }
    $sql='INSERT INTO adapter_access_allowlist(email,enabled,reason,updated_by,updated_at) VALUES(?,1,?,?,CURRENT_TIMESTAMP) ';
    $sql.=$mysql?'ON DUPLICATE KEY UPDATE enabled=1,reason=VALUES(reason),updated_by=VALUES(updated_by),updated_at=CURRENT_TIMESTAMP'
        :'ON CONFLICT(email) DO UPDATE SET enabled=1,reason=excluded.reason,updated_by=excluded.updated_by,updated_at=CURRENT_TIMESTAMP';
    $db->prepare($sql)->execute([$email,$reason,$actor]);
    return $password;
}

function adapterActivationSend(string $email, string $password, ?callable $send=null, ?string &$failure=null): bool
{
    $failure='';
    $email=adapterAccessEmail($email);
    $text="Guten Tag,\n\nIhr Zugang wurde freigeschaltet.\n\nE-Mail-Adresse: $email\nPasswort: $password\n\nBitte verwenden Sie dieses Passwort für Ihre nächste Anmeldung. Ein bisheriges Passwort wurde ersetzt.\n\nMit freundlichen Grüßen\nDeutsche Herzstiftung";
    try {
        $path=dirname(__DIR__).'/mail_templates/freischaltung.html';
        $template=is_readable($path)?file_get_contents($path):false;
        if ($template===false || $template==='') {
            $failure='DHS-Mailvorlage mail_templates/freischaltung.html fehlt, ist leer oder nicht lesbar. Bitte diese Datei auf den Server übertragen und Leserechte prüfen.';
            error_log('Activation email failed: template unavailable');
            return false;
        }
        $html=strtr($template,[
            '{{EMAIL}}'=>htmlspecialchars($email,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'),
            '{{PASSWORD}}'=>htmlspecialchars($password,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'),
        ]);
        if ($send===null) {
            require_once dirname(__DIR__).'/mailer.php';
            $missing=[];
            foreach (['SMTP_HOST','SMTP_FROM'] as $key) if (trim(env($key))==='') $missing[]=$key;
            if ($missing) {
                $failure='SMTP-Konfiguration unvollständig: '.implode(', ',$missing).'.';
                error_log('Activation email failed: missing '.implode(', ',$missing));
                return false;
            }
            $mailer=new SmtpMailer();
            $send=[$mailer,'send'];
        }
        $ok=(bool)$send($email,'Ihr Zugang zur Deutschen Herzstiftung',$html,$text);
        if (!$ok) {
            $failure=isset($mailer)?adapterActivationMailFailure($mailer->getErrors()):'Der Mailversand hat keinen Erfolg bestätigt.';
            error_log('Activation email failed: '.$failure);
        }
        return $ok;
    } catch (Throwable $e) {
        $failure='Technischer Fehler beim Mailversand ('.get_class($e).'). Bitte PHP-Serverprotokoll prüfen.';
        error_log('Activation email failed: '.get_class($e));
        return false;
    }
}

/** Only whitelisted phase and numeric reply code leave the SMTP error buffer. */
function adapterActivationMailFailure(array $errors): string
{
    $raw=implode("\n",$errors);
    $phases=[
        'CONNECT'=>'Verbindung zum SMTP-Server fehlgeschlagen. Host, Port und Erreichbarkeit prüfen.',
        'GREETING'=>'SMTP-Serverbegrüßung fehlgeschlagen. Port und Verschlüsselung prüfen.',
        'EHLO'=>'SMTP-Handshake fehlgeschlagen.',
        'STARTTLS'=>'TLS-Verbindung fehlgeschlagen. Verschlüsselung und Serverzertifikat prüfen.',
        'AUTH'=>'SMTP-Anmeldung fehlgeschlagen. SMTP_USER und SMTP_PASS auf dem Server prüfen.',
        'MAIL FROM'=>'SMTP-Absender abgelehnt. SMTP_FROM und Sendeberechtigung prüfen.',
        'RCPT TO'=>'Empfänger vom SMTP-Server abgelehnt. Empfängeradresse und Relay-Berechtigung prüfen.',
        'DATA'=>'SMTP-Server hat die Annahme der Nachricht nicht bestätigt. Serverprotokoll prüfen.',
        'QUIT'=>'SMTP-Verbindungsabschluss fehlgeschlagen. Die Nachricht kann bereits angenommen worden sein; vor erneutem Versand das Serverprotokoll prüfen.',
    ];
    foreach ($phases as $phase=>$message) {
        if (!str_contains($raw,'['.$phase.']')) continue;
        $code=preg_match('/erhalten:\s*([245][0-9]{2})(?:[ -]|$)/',$raw,$match)?' SMTP-Code '.$match[1].'.':'';
        return $message.$code;
    }
    return 'SMTP-Versand fehlgeschlagen; keine eindeutige Fehlerphase verfügbar. Serverprotokoll prüfen.';
}
