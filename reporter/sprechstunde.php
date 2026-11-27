<?php
ob_start();
/**
 * Sprechstunde-Modul
 * Medizinische Beratungsanfragen verwalten, beantworten und archivieren.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/upload_security.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/lib/consultation_user_lookup.php';

requireModule('sprechstunde');
if (empty($_SESSION['ss_tables_ensured'])) {
    ssEnsureTables();
    $_SESSION['ss_tables_ensured'] = true;
}

$action = $_GET['action'] ?? 'list';

switch ($action) {
    case 'view':        handleSsView();       break;
    case 'set_status':  handleSsSetStatus();  break;
    case 'save_draft':  handleSsSaveDraft();  break;
    case 'send_email':  handleSsSendEmail();  break;
    case 'resend_notification': handleSsResendNotification(); break;
    case 'upload':      handleSsUpload();     break;
    case 'download':    handleSsDownload();   break;
    case 'delete_file': handleSsDeleteFile(); break;
    case 'activity':    handleSsActivity();   break;
    case 'analyse':        handleSsAnalyse();       break;
    case 'analyse_export': handleSsAnalyseExport(); break;
    default:               handleSsList();
}

// ============================================================
// DB SETUP
// ============================================================

function ssAddCol(PDO $db, string $table, string $col, string $def): void {
    $rows = $db->query("SHOW COLUMNS FROM `$table` LIKE '$col'")->fetchAll();
    if (empty($rows)) {
        $db->exec("ALTER TABLE `$table` ADD COLUMN `$col` $def");
    }
}

function ssEnsureTables(): void {
    $db = getDb();

    $db->exec("CREATE TABLE IF NOT EXISTS consultation (
        id               INT AUTO_INCREMENT PRIMARY KEY,
        consultationuuid VARCHAR(255),
        userid           INT,
        birthdate        DATETIME,
        height           INT,
        weight           INT,
        title            VARCHAR(255),
        issue            VARCHAR(255),
        question         TEXT,
        fileuuidsstring  VARCHAR(4096),
        status           VARCHAR(50) NOT NULL DEFAULT 'new',
        assigned_to      INT,
        taken_at         DATETIME,
        completed_at     DATETIME,
        duration_seconds INT,
        mail_sent        DATETIME,
        created_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Migration: kritische Spalten nachrüsten falls Tabelle mit altem Schema existiert
    ssAddCol($db, 'consultation', 'status',           "VARCHAR(50) NOT NULL DEFAULT 'new'");
    ssAddCol($db, 'consultation', 'consultationuuid', 'VARCHAR(255)');
    ssAddCol($db, 'consultation', 'title',            'VARCHAR(255)');
    ssAddCol($db, 'consultation', 'issue',            'VARCHAR(255)');
    ssAddCol($db, 'consultation', 'question',         'TEXT');
    ssAddCol($db, 'consultation', 'taken_at',         'DATETIME');
    ssAddCol($db, 'consultation', 'completed_at',     'DATETIME');
    ssAddCol($db, 'consultation', 'duration_seconds', 'INT');
    ssAddCol($db, 'consultation', 'mail_sent',        'DATETIME');
    ssAddCol($db, 'consultation', 'assigned_to',      'INT');
    ssAddCol($db, 'consultation', 'height',           'INT');
    ssAddCol($db, 'consultation', 'weight',           'INT');
    ssAddCol($db, 'consultation', 'fileuuidsstring',  'VARCHAR(4096)');
    ssAddCol($db, 'consultation', 'updated_at',       'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');

    $db->exec("CREATE TABLE IF NOT EXISTS consultation_reply (
        id               INT AUTO_INCREMENT PRIMARY KEY,
        consultationid   VARCHAR(255),
        consultationuuid VARCHAR(255),
        subject          VARCHAR(500),
        body_html        LONGTEXT,
        is_draft         TINYINT NOT NULL DEFAULT 1,
        sent_at          DATETIME,
        created_by       INT,
        created_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    ssAddCol($db, 'consultation_reply', 'subject',          'VARCHAR(500)');
    ssAddCol($db, 'consultation_reply', 'body_html',        'LONGTEXT');
    ssAddCol($db, 'consultation_reply', 'is_draft',         'TINYINT NOT NULL DEFAULT 1');
    ssAddCol($db, 'consultation_reply', 'sent_at',          'DATETIME');
    ssAddCol($db, 'consultation_reply', 'consultationuuid', 'VARCHAR(255)');

    $db->exec("CREATE TABLE IF NOT EXISTS consultation_file (
        id                 INT AUTO_INCREMENT PRIMARY KEY,
        consultationfileid VARCHAR(255),
        consultationid     VARCHAR(255),
        filename           VARCHAR(255),
        filesize           BIGINT,
        filepath           VARCHAR(512),
        uploaded_by        VARCHAR(100)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    ssAddCol($db, 'consultation_file', 'consultationfileid', 'VARCHAR(255)');
    ssAddCol($db, 'consultation_file', 'filename',           'VARCHAR(255)');
    ssAddCol($db, 'consultation_file', 'filesize',           'BIGINT');
    ssAddCol($db, 'consultation_file', 'filepath',           'VARCHAR(512)');
    ssAddCol($db, 'consultation_file', 'uploaded_by',        'VARCHAR(100)');

    $db->exec("CREATE TABLE IF NOT EXISTS consultation_history (
        id             INT AUTO_INCREMENT PRIMARY KEY,
        consultationid INT NOT NULL,
        event_type     VARCHAR(50),
        description    TEXT,
        employee_id    INT,
        employee_name  VARCHAR(255),
        created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    ssAddCol($db, 'consultation_history', 'event_type',    'VARCHAR(50)');
    ssAddCol($db, 'consultation_history', 'description',   'TEXT');
    ssAddCol($db, 'consultation_history', 'employee_id',   'INT');
    ssAddCol($db, 'consultation_history', 'employee_name', 'VARCHAR(255)');

    $db->exec("CREATE TABLE IF NOT EXISTS consultation_diagnose (
        id                        INT AUTO_INCREMENT PRIMARY KEY,
        consultationid            VARCHAR(45),
        consultation_diagnosetext BLOB,
        consultation_timestamp    VARCHAR(45),
        determination             VARCHAR(1024),
        diagnose                  VARCHAR(1024)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS consultation_medication (
        id                      INT AUTO_INCREMENT PRIMARY KEY,
        consultationid          VARCHAR(45),
        consultation_medication BLOB,
        consultation_dose       VARCHAR(45),
        dose                    VARCHAR(1024),
        medicine                VARCHAR(1024)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

// ============================================================
// HANDLER
// ============================================================

function handleSsList(): void {
    $db  = getDb();
    $tab = $_GET['tab'] ?? '';
    if (!in_array($tab, ['new', 'in_progress', 'answered', 'completed'], true)) $tab = '';

    $counts = [];
    foreach (['new', 'in_progress', 'answered', 'completed'] as $s) {
        $counts[$s] = (int)$db->query("SELECT COUNT(*) FROM consultation WHERE status = " . $db->quote($s))->fetchColumn();
    }

    $groups = [
        'open' => ['title' => 'Offene / neue Anfragen', 'statuses' => ['new', 'in_progress']],
        'finished' => ['title' => 'Fertige Anfragen', 'statuses' => ['answered', 'completed']],
    ];
    foreach ($groups as &$group) {
        $group['total'] = array_sum(array_intersect_key($counts, array_flip($group['statuses'])));
        $group['rows'] = [];
        if ($tab !== '' && !in_array($tab, $group['statuses'], true)) continue;
        $statuses = $tab !== '' ? [$tab] : $group['statuses'];
        $placeholders = implode(',', array_fill(0, count($statuses), '?'));
        $stmt = $db->prepare("
        SELECT c.id, c.title, c.issue, c.status, c.created_at, c.taken_at, c.completed_at,
               " . consultationUserSelectSql() . "
        FROM consultation c
        " . consultationUserJoinSql($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') . "
        WHERE c.status IN ($placeholders)
        ORDER BY c.created_at DESC, c.id DESC
        LIMIT 200
        ");
        $stmt->execute($statuses);
        $group['rows'] = $stmt->fetchAll();
    }
    unset($group);

    renderSsList($groups, $counts, $tab);
}

function handleSsView(): void {
    $id = (int)($_GET['id'] ?? 0);
    if (!$id) { header('Location: sprechstunde.php'); exit; }

    $db   = getDb();
    $stmt = $db->prepare("
        SELECT c.*,
               " . consultationUserSelectSql() . "
        FROM consultation c
        " . consultationUserJoinSql($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') . "
        WHERE c.id = :id
    ");
    $stmt->execute([':id' => $id]);
    $consultation = $stmt->fetch();

    if (!$consultation) { setFlash('danger', 'Anfrage nicht gefunden.'); header('Location: sprechstunde.php'); exit; }

    $replies = $db->prepare("SELECT * FROM consultation_reply WHERE consultationid = :id AND is_draft = 0 ORDER BY sent_at DESC");
    $replies->execute([':id' => $id]);
    $sentReplies = $replies->fetchAll();

    $draftStmt = $db->prepare("SELECT * FROM consultation_reply WHERE consultationid = :id AND is_draft = 1 LIMIT 1");
    $draftStmt->execute([':id' => $id]);
    $draft = $draftStmt->fetch() ?: null;

    $histStmt = $db->prepare("SELECT * FROM consultation_history WHERE consultationid = :id ORDER BY created_at DESC");
    $histStmt->execute([':id' => $id]);
    $history = $histStmt->fetchAll();

    $details = ssConsultationDetails($db, $consultation);
    $files = $details['files'];
    $diagnoses = $details['diagnoses'];
    $medications = $details['medications'];

    // Vorherige Anfragen desselben Mitglieds
    $previousConsultations = [];
    if (!empty($consultation['userid'])) {
        $prevStmt = $db->prepare("SELECT id, title, status, created_at FROM consultation WHERE userid = :uid AND id != :cid ORDER BY created_at DESC LIMIT 10");
        $prevStmt->execute([':uid' => $consultation['userid'], ':cid' => $id]);
        $previousConsultations = $prevStmt->fetchAll();
    }

    // History: "viewed" tracken
    $empName = $_SESSION['admin_user'] ?? 'Admin';
    $seen    = $db->prepare("SELECT id FROM consultation_history WHERE consultationid = :id AND event_type = 'viewed' AND employee_name = :name LIMIT 1");
    $seen->execute([':id' => $id, ':name' => $empName]);
    if (!$seen->fetch()) {
        ssLogHistory($id, 'viewed', "Anfrage eingesehen von $empName", $empName);
    }

    renderSsView(compact('consultation', 'sentReplies', 'draft', 'history', 'files', 'diagnoses', 'medications', 'previousConsultations'));
}

function ssConsultationDetails(PDO $db, array $consultation): array {
    $id = (int)$consultation['id'];
    // Dateien: per integer-ID, per consultationuuid (altes Backend), und per fileuuidsstring
    $cuuid = $consultation['consultationuuid'] ?? '';
    $filesStmt = $db->prepare("SELECT * FROM consultation_file WHERE consultationid = :cid OR (:uuid != '' AND consultationid = :cuuid)");
    $filesStmt->execute([':cid' => (string)$id, ':uuid' => $cuuid, ':cuuid' => $cuuid]);
    $files = $filesStmt->fetchAll();

    if (!empty($consultation['fileuuidsstring'])) {
        $uuids = array_values(array_filter(array_map('trim', explode(',', $consultation['fileuuidsstring']))));
        if ($uuids) {
            $ph     = implode(',', array_fill(0, count($uuids), '?'));
            $uvStmt = $db->prepare("SELECT * FROM consultation_file WHERE consultationfileid IN ($ph)");
            $uvStmt->execute($uuids);
            $known  = array_column($files, 'consultationfileid');
            foreach ($uvStmt->fetchAll() as $uf) {
                if (!in_array($uf['consultationfileid'], $known)) { $files[] = $uf; }
            }
        }
    }

    // Dateinamen aus Master-Rows ergänzen (altes Backend-Schema:
    // die "Link"-Row hat consultationid gesetzt, aber leeren filename;
    // die "Master"-Row hat consultationid = NULL, aber den echten filename)
    if (!empty($files)) {
        $missing = array_filter($files, fn($f) => ($f['filename'] ?? '') === '' && !empty($f['consultationfileid']));
        if ($missing) {
            $fids = array_values(array_unique(array_map(fn($f) => $f['consultationfileid'], $missing)));
            $ph   = implode(',', array_fill(0, count($fids), '?'));
            $mStmt = $db->prepare(
                "SELECT consultationfileid, filename, filesize FROM consultation_file
                  WHERE consultationfileid IN ($ph)
                    AND (consultationid IS NULL OR consultationid = '')
                    AND filename != ''");
            $mStmt->execute($fids);
            $masters = [];
            foreach ($mStmt->fetchAll() as $m) {
                $masters[$m['consultationfileid']] = $m;
            }
            foreach ($files as &$f) {
                $fid = $f['consultationfileid'] ?? '';
                if (($f['filename'] ?? '') === '' && isset($masters[$fid])) {
                    $f['filename'] = $masters[$fid]['filename'];
                    if (($f['filesize'] ?? 0) == 0) {
                        $f['filesize'] = $masters[$fid]['filesize'];
                    }
                }
            }
            unset($f);
        }
    }

    $cuuidForRel = $consultation['consultationuuid'] ?? '';

    $diagStmt = $db->prepare(
        "SELECT * FROM consultation_diagnose
          WHERE consultationid = :id
             OR (:uuid != '' AND consultationid = :cuuid)");
    $diagStmt->execute([':id' => (string)$id, ':uuid' => $cuuidForRel, ':cuuid' => $cuuidForRel]);
    $diagnoses = $diagStmt->fetchAll();

    $medStmt = $db->prepare(
        "SELECT * FROM consultation_medication
          WHERE consultationid = :id
             OR (:uuid != '' AND consultationid = :cuuid)");
    $medStmt->execute([':id' => (string)$id, ':uuid' => $cuuidForRel, ':cuuid' => $cuuidForRel]);
    $medications = $medStmt->fetchAll();

    return compact('files', 'diagnoses', 'medications');
}

function handleSsSetStatus(): void {
    if (!verifyCsrf()) { http_response_code(403); exit('CSRF'); }

    $id     = (int)($_POST['id'] ?? 0);
    $status = $_POST['status'] ?? '';

    if (!$id || !in_array($status, ['new', 'in_progress', 'answered', 'completed'])) {
        header("Location: sprechstunde.php?action=view&id=$id");
        exit;
    }

    $db      = getDb();
    $empName = $_SESSION['admin_user'] ?? 'Admin';

    $fields = ['status = :status', 'updated_at = NOW()'];
    $params = [':status' => $status, ':id' => $id];

    if ($status === 'in_progress') {
        $fields[]          = 'taken_at = NOW()';
        ssLogHistory($id, 'taken', "Anfrage angenommen von $empName", $empName);
    } elseif ($status === 'completed') {
        $fields[]          = 'completed_at = NOW()';
        $fields[]          = 'duration_seconds = TIMESTAMPDIFF(SECOND, taken_at, NOW())';
        ssLogHistory($id, 'completed', "Anfrage abgeschlossen von $empName", $empName);
    }

    $db->prepare("UPDATE consultation SET " . implode(', ', $fields) . " WHERE id = :id")->execute($params);

    setFlash('success', 'Status wurde aktualisiert.');
    header("Location: sprechstunde.php?action=view&id=$id");
    exit;
}

function handleSsSaveDraft(): void {
    header('Content-Type: application/json');
    if (!verifyCsrf()) { echo json_encode(['ok' => false, 'error' => 'CSRF']); exit; }

    $id      = (int)($_POST['id'] ?? 0);
    $subject = trim($_POST['subject'] ?? '');
    $body    = $_POST['body_html'] ?? '';
    $empName = $_SESSION['admin_user'] ?? 'Admin';

    if (!$id) { echo json_encode(['ok' => false]); exit; }

    $db     = getDb();
    $exists = $db->prepare("SELECT id FROM consultation_reply WHERE consultationid = :id AND is_draft = 1 LIMIT 1");
    $exists->execute([':id' => $id]);
    $row    = $exists->fetch();

    if ($row) {
        $db->prepare("UPDATE consultation_reply SET subject = :s, body_html = :b, updated_at = NOW() WHERE id = :rid")
           ->execute([':s' => $subject, ':b' => $body, ':rid' => $row['id']]);
    } else {
        $db->prepare("INSERT INTO consultation_reply (consultationid, subject, body_html, is_draft, created_by) VALUES (:id,:s,:b,1,0)")
           ->execute([':id' => $id, ':s' => $subject, ':b' => $body]);
        ssLogHistory($id, 'draft_saved', "Entwurf gespeichert von $empName", $empName);
    }

    echo json_encode(['ok' => true]);
    exit;
}

function handleSsSendEmail(): void {
    if (!verifyCsrf()) { http_response_code(403); exit('CSRF'); }

    $id      = (int)($_POST['id'] ?? 0);
    $to      = trim($_POST['to'] ?? '');
    $subject = trim($_POST['subject'] ?? '');
    $body    = $_POST['body_html'] ?? '';
    $empName = $_SESSION['admin_user'] ?? 'Admin';

    if (!$id || !$to || !$subject) {
        setFlash('danger', 'Empfänger und Betreff sind erforderlich.');
        header("Location: sprechstunde.php?action=view&id=$id");
        exit;
    }

    $db      = getDb();
    $mailer  = new SmtpMailer();
    $wrapped = ssMailTemplate($subject, $body);

    // Mehrere Adressen unterstützen
    $recipients = preg_split('/[\s,;]+/', $to, -1, PREG_SPLIT_NO_EMPTY);
    $allOk      = true;
    foreach ($recipients as $addr) {
        if (filter_var($addr, FILTER_VALIDATE_EMAIL)) {
            if (!$mailer->send($addr, $subject, $wrapped)) { $allOk = false; }
            logMailerEntry($db, $addr, $subject, $wrapped, $mailer->getSmtpLogText(),
                'sprechstunde | ' . $empName);
        }
    }

    // Reply speichern (is_draft=0)
    $exists = $db->prepare("SELECT id FROM consultation_reply WHERE consultationid = :id AND is_draft = 1 LIMIT 1");
    $exists->execute([':id' => $id]);
    $row    = $exists->fetch();
    if ($row) {
        $db->prepare("UPDATE consultation_reply SET subject=:s, body_html=:b, is_draft=0, sent_at=NOW() WHERE id=:rid")
           ->execute([':s' => $subject, ':b' => $body, ':rid' => $row['id']]);
    } else {
        $db->prepare("INSERT INTO consultation_reply (consultationid, subject, body_html, is_draft, sent_at, created_by) VALUES (:id,:s,:b,0,NOW(),0)")
           ->execute([':id' => $id, ':s' => $subject, ':b' => $body]);
    }

    // Status → answered
    $db->prepare("UPDATE consultation SET status='answered', updated_at=NOW() WHERE id=:id")->execute([':id' => $id]);

    ssLogHistory($id, 'email_sent', "E-Mail gesendet an $to von $empName", $empName);

    setFlash($allOk ? 'success' : 'warning', $allOk ? 'E-Mail erfolgreich gesendet.' : 'E-Mail konnte nicht an alle Empfänger zugestellt werden.');
    header("Location: sprechstunde.php?action=view&id=$id");
    exit;
}

function handleSsResendNotification(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); header('Allow: POST'); exit('Nur POST erlaubt.'); }
    if (!verifyCsrf()) { http_response_code(403); exit('CSRF'); }

    $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false || $id === null) { http_response_code(400); exit('Ungültige Anfrage-ID.'); }

    $db = getDb();
    $stmt = $db->prepare('SELECT c.*, ' . consultationUserSelectSql() . ',
        CASE WHEN u_by_id.uid IS NOT NULL THEN u_by_id.id ELSE u_by_uid.id END AS member_number
        FROM consultation c ' . consultationUserJoinSql($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') . '
        WHERE c.id = :id');
    $stmt->execute([':id' => $id]);
    $consultation = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$consultation) {
        setFlash('danger', 'Anfrage nicht gefunden. Es wurde keine E-Mail versendet.');
        header('Location: sprechstunde.php');
        exit;
    }

    $subject = 'Sprechstundenanfrage #' . $id;
    try {
        $details = ssConsultationDetails($db, $consultation);
        $referencedFiles = array_filter(array_map('trim', explode(',', $consultation['fileuuidsstring'] ?? '')));
        if (array_diff($referencedFiles, array_column($details['files'], 'consultationfileid'))) {
            throw new RuntimeException('Ein referenzierter Anhang fehlt in der Dateiverwaltung.');
        }
        $attachments = ssNotificationAttachments($db, $details['files']);
        $body = ssNotificationBody($consultation, $details);
    } catch (RuntimeException $error) {
        error_log('Sprechstunde: Benachrichtigung vorbereiten: ' . $error->getMessage());
        setFlash('danger', 'Benachrichtigung konnte nicht vorbereitet werden: ' . $error->getMessage() . ' Es wurde keine E-Mail versendet.');
        header("Location: sprechstunde.php?action=view&id=$id");
        exit;
    }
    $empName = $_SESSION['admin_user'] ?? 'Admin';
    $accepted = [];
    $failed = [];
    $warnings = [];
    foreach (ssNotificationRecipients() as $to) {
        $mailer = new SmtpMailer();
        $ok = $mailer->sendAndLog($db, $to, $subject, $body,
            'sprechstunde | Anfrage #' . $id . ' erneut | ' . $empName, '', $attachments);
        if ($ok) {
            $accepted[] = $to;
        } else {
            $failed[] = $to;
        }
        $warnings = array_merge($warnings, $mailer->getErrors());
        try {
            ssLogHistory($id, $ok ? 'notification_sent' : 'notification_failed',
                ($ok ? 'Anfrage-Benachrichtigung vom SMTP-Server angenommen' : 'Anfrage-Benachrichtigung fehlgeschlagen')
                . " an $to von $empName", $empName);
        } catch (PDOException $error) {
            error_log('Sprechstunde: Versandhistorie für Anfrage #' . $id . ': ' . $error->getMessage());
            $warnings[] = 'Die Versandhistorie konnte nicht gespeichert werden.';
        }
    }

    $message = $accepted
        ? 'Benachrichtigung vom SMTP-Server angenommen für: ' . implode(', ', $accepted) . ' (keine Zustellbestätigung).'
        : '';
    if ($failed) {
        $message .= ' Versand fehlgeschlagen für: ' . implode(', ', $failed) . '. Details im Mailer-Protokoll.';
        if ($accepted) $message .= ' Erneutes Auslösen sendet wieder an beide Empfänger.';
    }
    if ($warnings) {
        $message .= ' ' . implode(' ', array_unique($warnings));
        if ($accepted) $message .= ' Nicht allein wegen eines Protokollfehlers erneut senden.';
    }
    setFlash(!$accepted ? 'danger' : (($failed || $warnings) ? 'warning' : 'success'), trim($message));
    header("Location: sprechstunde.php?action=view&id=$id");
    exit;
}

function handleSsUpload(): void {
    header('Content-Type: application/json');
    if (!verifyCsrf()) { echo json_encode(['ok' => false, 'error' => 'CSRF']); exit; }

    $id = (int)($_POST['id'] ?? 0);
    if (!$id || empty($_FILES['file'])) {
        echo json_encode(['ok' => false, 'error' => 'Fehlende Parameter']); exit;
    }

    $file    = $_FILES['file'];
    try {
        $validated = uploadValidate($file);
    } catch (RuntimeException $e) {
        http_response_code(400);
        echo json_encode(['ok'=>false, 'error'=>$e->getMessage()]); exit;
    }
    $ext = $validated['extension'];
    $file['size'] = $validated['size'];

    $uploadDir = __DIR__ . '/uploads/sprechstunde/';
    if (!is_dir($uploadDir)) { mkdir($uploadDir, 0755, true); }

    $uuid     = bin2hex(random_bytes(16));
    $filename = $uuid . '.' . $ext;
    $dest     = $uploadDir . $filename;

    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        echo json_encode(['ok' => false, 'error' => 'Upload fehlgeschlagen']); exit;
    }

    $db = getDb();
    $db->prepare("INSERT INTO consultation_file (consultationfileid, consultationid, filename, filesize, filepath, uploaded_by) VALUES (:uuid,:cid,:name,:size,:path,:who)")
       ->execute([
           ':uuid' => $uuid,
           ':cid'  => (string)$id,
           ':name' => $file['name'],
           ':size' => $file['size'],
           ':path' => 'uploads/sprechstunde/' . $filename,
           ':who'  => $_SESSION['admin_user'] ?? 'Admin',
       ]);

    echo json_encode([
        'ok'           => true,
        'fileId'       => $uuid,
        'originalName' => $file['name'],
        'url'          => 'sprechstunde.php?action=download&fid=' . rawurlencode($uuid),
        'size'         => $file['size'],
    ]);
    exit;
}

function handleSsDeleteFile(): void {
    header('Content-Type: application/json');
    if (!verifyCsrf()) { echo json_encode(['ok' => false, 'error' => 'CSRF']); exit; }

    $fileId = trim($_POST['file_id'] ?? '');
    if (!$fileId) { echo json_encode(['ok' => false, 'error' => 'file_id fehlt']); exit; }

    $db   = getDb();
    $stmt = $db->prepare("SELECT filepath FROM consultation_file WHERE consultationfileid = :fid LIMIT 1");
    $stmt->execute([':fid' => $fileId]);
    $row  = $stmt->fetch();

    if ($row && !empty($row['filepath'])) {
        $local = __DIR__ . '/' . ltrim($row['filepath'], '/');
        if (is_file($local)) { @unlink($local); }
    }

    $db->prepare("DELETE FROM consultation_file WHERE consultationfileid = :fid")->execute([':fid' => $fileId]);
    echo json_encode(['ok' => true]);
    exit;
}

/**
 * Liefert eine Sprechstunden-Datei serverseitig aus.
 * Neue Uploads liegen unter uploads/sprechstunde/, Altdaten unter dem
 * Legacy-Verzeichnis (SS_FILES_DIR, Default /data/app/dhs_adapter/files/).
 * Es werden mehrere Namensschemata probiert; ausgeliefert wird nur, was
 * tatsächlich innerhalb der erlaubten Verzeichnisse existiert (kein Traversal).
 */
function handleSsDownload(): void {
    $db     = getDb();
    $fid    = trim((string)($_GET['fid'] ?? ''));
    $inline = (($_GET['inline'] ?? '') === '1');
    if ($fid === '') { http_response_code(400); echo 'Kein Datei-Bezeichner.'; exit; }

    // Link- und Master-Row zur selben consultationfileid zusammenführen
    $stmt = $db->prepare("SELECT filename, filepath FROM consultation_file WHERE consultationfileid = :fid");
    $stmt->execute([':fid' => $fid]);
    $rows = $stmt->fetchAll();
    if (!$rows) { http_response_code(404); echo 'Datei nicht gefunden.'; exit; }

    $filename = '';
    $filepath = '';
    foreach ($rows as $r) {
        if ($filename === '' && !empty($r['filename'])) $filename = (string)$r['filename'];
        if ($filepath === '' && !empty($r['filepath'])) $filepath = (string)$r['filepath'];
    }

    $found = ssResolveFile($fid, $filename, $filepath);
    if ($found === null) {
        http_response_code(404);
        echo 'Datei physisch nicht gefunden.';
        exit;
    }

    $downloadName = $filename !== '' ? $filename : basename($found);
    $downloadName = str_replace(['"', "\r", "\n"], '', $downloadName);
    $mime = function_exists('mime_content_type') ? (@mime_content_type($found) ?: 'application/octet-stream') : 'application/octet-stream';

    $inline = $inline && in_array($mime, ['application/pdf','image/jpeg','image/png','image/gif','image/webp'], true);
    header("Content-Security-Policy: sandbox; default-src 'none'; base-uri 'none'");

    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Content-Type: ' . $mime);
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $downloadName . '"');
    header('Content-Length: ' . filesize($found));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=0, must-revalidate');
    readfile($found);
    exit;
}

function ssResolveFile(string $fid, string $filename, string $filepath): ?string {
    $legacyDir = rtrim(env('SS_FILES_DIR', '/data/app/dhs_adapter/files'), '/') . '/';
    $uploadDir = __DIR__ . '/uploads/sprechstunde/';
    $ext       = strtolower(pathinfo($filename !== '' ? $filename : $filepath, PATHINFO_EXTENSION));
    $fidSafe   = basename($fid);

    // Kandidaten-Pfade in Prioritätsreihenfolge
    $candidates = [];
    if ($filepath !== '') {
        $candidates[] = __DIR__ . '/' . ltrim($filepath, '/');     // neue Uploads
        $candidates[] = $legacyDir . ltrim($filepath, '/');        // filepath relativ zum Legacy-Dir
        $candidates[] = $legacyDir . basename($filepath);
    }
    $candidates[] = $legacyDir . $fidSafe;                          // Datei = UUID
    if ($ext !== '') $candidates[] = $legacyDir . $fidSafe . '.' . $ext;
    if ($filename !== '') {
        $candidates[] = $legacyDir . basename($filename);
        $candidates[] = $uploadDir . basename($filename);
    }

    $allowed = array_values(array_filter([realpath($legacyDir), realpath($uploadDir)]));
    $found   = null;
    foreach ($candidates as $cand) {
        $real = realpath($cand);
        if ($real === false || !is_file($real)) continue;
        foreach ($allowed as $base) {
            if (str_starts_with($real, rtrim($base, '/') . DIRECTORY_SEPARATOR)) { $found = $real; break 2; }
        }
    }
    return $found;
}

function handleSsActivity(): void {
    header('Content-Type: application/json');
    $limit = min((int)($_GET['limit'] ?? 40), 100);
    $db    = getDb();
    $stmt  = $db->prepare("SELECT h.*, c.title FROM consultation_history h LEFT JOIN consultation c ON h.consultationid = c.id ORDER BY h.created_at DESC LIMIT :lim");
    $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
    $stmt->execute();
    echo json_encode($stmt->fetchAll());
    exit;
}

// ============================================================
// HELPERS
// ============================================================

function ssLogHistory(int $consultationId, string $eventType, string $description, string $employeeName = ''): void {
    getDb()->prepare("INSERT INTO consultation_history (consultationid, event_type, description, employee_name) VALUES (:cid,:et,:desc,:emp)")
           ->execute([':cid' => $consultationId, ':et' => $eventType, ':desc' => $description, ':emp' => $employeeName]);
}

function ssStatusLabel(string $status): string {
    return match ($status) {
        'new'         => 'Neu',
        'in_progress' => 'In Bearbeitung',
        'answered'    => 'Beantwortet',
        'completed'   => 'Abgeschlossen',
        default       => $status,
    };
}

function ssStatusBadge(string $status): string {
    $cls = match ($status) {
        'new'         => 'bg-primary',
        'in_progress' => 'bg-warning text-dark',
        'answered'    => 'bg-success',
        'completed'   => 'bg-secondary',
        default       => 'bg-light text-dark',
    };
    return '<span class="badge ' . $cls . '">' . ssStatusLabel($status) . '</span>';
}

function ssEventIcon(string $type): string {
    return match ($type) {
        'viewed'      => '<i class="bi bi-eye text-secondary"></i>',
        'taken'       => '<i class="bi bi-hand-index text-primary"></i>',
        'draft_saved' => '<i class="bi bi-pencil-square text-warning"></i>',
        'forwarded'   => '<i class="bi bi-arrow-right-circle text-info"></i>',
        'email_sent'  => '<i class="bi bi-send text-success"></i>',
        'notification_sent' => '<i class="bi bi-send-check text-success"></i>',
        'notification_failed' => '<i class="bi bi-exclamation-triangle text-danger"></i>',
        'answered'    => '<i class="bi bi-envelope-check text-success"></i>',
        'completed'   => '<i class="bi bi-check-circle text-secondary"></i>',
        default       => '<i class="bi bi-circle text-muted"></i>',
    };
}

function ssHumanTime(string $dt): string {
    $diff = time() - strtotime($dt);
    if ($diff < 60)      return 'Gerade eben';
    if ($diff < 3600)    return (int)($diff / 60) . ' Min.';
    if ($diff < 86400)   return (int)($diff / 3600) . ' Std.';
    return (int)($diff / 86400) . ' T.';
}

function ssNotificationRecipients(): array {
    return ['schramm@objectix.de', 'sprechstunde@herzstiftung.de'];
}

function ssNotificationAttachments(PDO $db, array $files): array {
    $attachments = [];
    foreach ($files as $file) {
        $fid = (string)($file['consultationfileid'] ?? '');
        if ($fid === '') throw new RuntimeException('Anhang ohne Datei-Bezeichner.');
        if (isset($attachments[$fid])) continue;
        $stmt = $db->prepare('SELECT filename, filepath FROM consultation_file WHERE consultationfileid = ?');
        $stmt->execute([$fid]);
        $filename = '';
        $filepath = '';
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($filename === '' && !empty($row['filename'])) $filename = (string)$row['filename'];
            if ($filepath === '' && !empty($row['filepath'])) $filepath = (string)$row['filepath'];
        }
        $path = ssResolveFile($fid, $filename, $filepath);
        if ($path === null || !is_readable($path)) {
            throw new RuntimeException('Anhang nicht lesbar oder nicht vorhanden: ' . ($filename ?: $fid));
        }
        $content = file_get_contents($path);
        if ($content === false) throw new RuntimeException('Anhang konnte nicht gelesen werden: ' . ($filename ?: $fid));
        $name = basename($filename !== '' ? $filename : $path);
        if (preg_match('/[\x00-\x1f\x7f]/', $name) || !mb_check_encoding($name, 'UTF-8')) {
            throw new RuntimeException('Ungültiger Anhang-Dateiname.');
        }
        $attachments[$fid] = ['name' => $name, 'content' => $content,
            'mime' => mime_content_type($path) ?: 'application/octet-stream'];
    }
    return array_values($attachments);
}

function ssMedicalValues(array $row, bool $medication): array {
    $name = trim($row[$medication ? 'medicine' : 'diagnose'] ?? '');
    $detail = trim($medication ? ($row['dose'] ?? $row['consultation_dose'] ?? '') : ($row['determination'] ?? ''));
    $blob = $row[$medication ? 'consultation_medication' : 'consultation_diagnosetext'] ?? '';
    if ($name === '' && $detail === '' && $blob !== '') {
        $json = json_decode((string)$blob, true);
        if (is_array($json)) {
            $name = trim($medication ? ($json['medicine'] ?? $json['name'] ?? '') : ($json['diagnose'] ?? $json['name'] ?? $json['title'] ?? ''));
            $detail = trim($medication ? ($json['dose'] ?? $json['dosage'] ?? '') : ($json['determination'] ?? $json['description'] ?? $json['text'] ?? ''));
        }
        if ($name === '' && $detail === '') {
            if ($medication) $name = trim((string)$blob);
            else $detail = trim((string)$blob);
        }
    }
    return [$name, $detail];
}

function ssNotificationBody(array $consultation, array $details = []): string {
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if (!preg_match('/\A(?:[a-z0-9.-]+|\[[a-f0-9:]+\])(?::[0-9]{1,5})?\z/i', $host)) {
        throw new RuntimeException('Ungültiger oder fehlender Backend-Host.');
    }
    $scheme = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http';
    $directory = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/sprechstunde.php')), '/.');
    $url = $scheme . '://' . $host . $directory . '/sprechstunde.php?action=view&id=' . (int)$consultation['id'];
    $name = trim(($consultation['firstname'] ?? '') . ' ' . ($consultation['lastname'] ?? ''));
    $memberNumber = (string)($consultation['member_number'] ?? '');
    $reference = (string)($consultation['userid'] ?? '') . '/' . ($consultation['consultationuuid'] ?? '');
    $email = (string)($consultation['email'] ?? '');
    $separator = '<hr style="border:0;border-top:1px solid #dddddd;margin:24px 0;">';
    $information = '<h2>Anfrage an die Online-Sprechstunde</h2>'
        . '<p>ID: <a href="' . e($url) . '">' . e($reference) . '</a><br>'
        . 'Name: ' . e($name) . '<br>'
        . 'Mitgliedsnummer: ' . e($memberNumber) . '<br>'
        . 'E-Mail-Adresse: <a href="' . e('mailto:' . $email) . '">' . e($email) . '</a></p>'
        . $separator
        . '<p>Geburtsdatum: ' . e(substr((string)($consultation['birthdate'] ?? ''), 0, 10)) . '<br>'
        . 'Grösse: ' . e((string)($consultation['height'] ?? '')) . '<br>'
        . 'Gewicht: ' . e((string)($consultation['weight'] ?? '')) . '</p>'
        . $separator
        . '<p>Thema: ' . e($consultation['issue'] ?? '') . '</p>'
        . '<h3>Frage</h3><p>' . nl2br(e($consultation['question'] ?? '')) . '</p>'
        . $separator . '<h3>Diagnosen</h3>';
    foreach ($details['diagnoses'] ?? [] as $row) {
        [$medicalName, $medicalDetail] = ssMedicalValues($row, false);
        $information .= '<p>' . nl2br(e(trim($medicalName . "\n" . $medicalDetail))) . '</p>';
    }
    $information .= '<h3>Medikation</h3>';
    foreach ($details['medications'] ?? [] as $row) {
        [$medicalName, $medicalDetail] = ssMedicalValues($row, true);
        $information .= '<p>Medikament: ' . e($medicalName) . '<br>Dosierung: '
            . nl2br(e($medicalDetail)) . '</p>' . $separator;
    }
    $information .= '<h3>Dateianhänge</h3>';
    $fileNames = [];
    foreach ($details['files'] ?? [] as $file) {
        $fileNames[(string)$file['consultationfileid']] = $file['filename'] ?: $file['consultationfileid'];
    }
    foreach ($fileNames as $filename) $information .= '<p>' . e($filename) . '</p>';
    return '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1"></head>'
        . '<body style="margin:0;padding:24px;font-family:Arial,Helvetica,sans-serif;color:#212529;line-height:1.5;">'
        . $information . '</body></html>';
}

function ssMailTemplate(string $subject, string $bodyHtml): string {
    return '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body style="font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',sans-serif;background:#f5f5f5;margin:0;padding:20px;">
<div style="max-width:600px;margin:0 auto;">
  <div style="background:#c0392b;padding:20px 24px;border-radius:8px 8px 0 0;">
    <h2 style="color:#fff;margin:0;font-size:20px;">Deutsche Herzstiftung e.V.</h2>
    <p style="color:#fbb;margin:4px 0 0;font-size:13px;">Herzsprechstunde</p>
  </div>
  <div style="background:#fff;padding:28px 24px;">' . $bodyHtml . '</div>
  <div style="background:#f0f0f0;padding:14px 24px;border-radius:0 0 8px 8px;font-size:12px;color:#888;">
    Deutsche Herzstiftung e.V. &bull; Vogtstr. 50 &bull; 60322 Frankfurt am Main<br>
    Tel: 069 955128-0 &bull; <a href="mailto:info@herzstiftung.de" style="color:#c0392b;">info@herzstiftung.de</a>
  </div>
</div></body></html>';
}

// ============================================================
// VIEWS
// ============================================================

function renderSsList(array $groups, array $counts, string $tab): void {
    layoutStart('Sprechstunde', 'ss_list', 'sprechstunde');
    $total = array_sum($counts);
    ?>
    <!-- Top-Navigation: Anfragen / Analyse -->
    <ul class="nav nav-pills mb-4">
        <li class="nav-item">
            <a class="nav-link active" href="sprechstunde.php">
                <i class="bi bi-inbox me-1"></i>Anfragen
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link" href="sprechstunde.php?action=analyse">
                <i class="bi bi-bar-chart-line me-1"></i>Analyse
            </a>
        </li>
    </ul>

    <!-- Stat-Kacheln -->
    <div class="row g-3 mb-4">
        <?php
        $stats = [
            ['label'=>'Gesamt',         'val'=>$total,              'cls'=>'secondary', 'icon'=>'bi-chat-dots'],
            ['label'=>'Neu',            'val'=>$counts['new'],       'cls'=>'primary',   'icon'=>'bi-inbox'],
            ['label'=>'In Bearbeitung', 'val'=>$counts['in_progress'],'cls'=>'warning',  'icon'=>'bi-hourglass-split'],
            ['label'=>'Beantwortet',    'val'=>$counts['answered'],  'cls'=>'success',   'icon'=>'bi-envelope-check'],
            ['label'=>'Abgeschlossen',  'val'=>$counts['completed'], 'cls'=>'dark',      'icon'=>'bi-check-circle'],
        ];
        foreach ($stats as $s): ?>
        <div class="col">
            <div class="card stat-card h-100">
                <div class="card-body d-flex align-items-center gap-3">
                    <div class="stat-icon bg-<?= $s['cls'] ?> bg-opacity-10 text-<?= $s['cls'] ?>">
                        <i class="bi <?= $s['icon'] ?>"></i>
                    </div>
                    <div>
                        <div class="text-muted small"><?= $s['label'] ?></div>
                        <div class="fw-bold fs-4"><?= $s['val'] ?></div>
                    </div>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <!-- Tab-Navigation -->
    <ul class="nav nav-tabs mb-3">
        <li class="nav-item"><a class="nav-link <?= $tab==='' ? 'active' : '' ?>" href="sprechstunde.php">Alle</a></li>
        <li class="nav-item"><a class="nav-link <?= $tab==='new' ? 'active' : '' ?>" href="sprechstunde.php?tab=new">Neu <span class="badge bg-primary ms-1"><?= $counts['new'] ?></span></a></li>
        <li class="nav-item"><a class="nav-link <?= $tab==='in_progress' ? 'active' : '' ?>" href="sprechstunde.php?tab=in_progress">In Bearbeitung <span class="badge bg-warning text-dark ms-1"><?= $counts['in_progress'] ?></span></a></li>
        <li class="nav-item"><a class="nav-link <?= $tab==='answered' ? 'active' : '' ?>" href="sprechstunde.php?tab=answered">Beantwortet <span class="badge bg-success ms-1"><?= $counts['answered'] ?></span></a></li>
        <li class="nav-item"><a class="nav-link <?= $tab==='completed' ? 'active' : '' ?>" href="sprechstunde.php?tab=completed">Abgeschlossen <span class="badge bg-secondary ms-1"><?= $counts['completed'] ?></span></a></li>
    </ul>

    <?php foreach ($groups as $key => $group):
        $rows = $group['rows'];
        $visibleTotal = $tab !== '' ? (in_array($tab, $group['statuses'], true) ? $counts[$tab] : 0) : $group['total'];
    ?>
    <section class="card mb-4" id="ss-<?= e($key) ?>">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h5 class="mb-0"><?= e($group['title']) ?></h5>
            <span class="badge <?= $key === 'open' ? 'bg-primary' : 'bg-secondary' ?>"><?= (int)$visibleTotal ?></span>
        </div>
        <?php if ($visibleTotal > 200): ?>
        <div class="px-3 pt-2 text-muted small">Die neuesten 200 Anfragen dieser Liste werden angezeigt.</div>
        <?php endif; ?>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover table-sm mb-0">
                    <thead>
                        <tr>
                            <th class="ps-3">#</th>
                            <th>Patient</th>
                            <th>Betreff</th>
                            <th>Problem</th>
                            <th>Status</th>
                            <th>Eingegangen</th>
                            <th class="pe-3 text-end">Aktion</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($rows)): ?>
                        <tr><td colspan="7" class="text-center text-muted py-5">Keine Anfragen in dieser Kategorie.</td></tr>
                    <?php else: ?>
                        <?php foreach ($rows as $r): ?>
                        <tr>
                            <td class="ps-3"><code><?= (int)$r['id'] ?></code></td>
                            <td>
                                <?php if ($r['firstname'] || $r['lastname']): ?>
                                    <span class="fw-semibold"><?= e(trim($r['firstname'] . ' ' . $r['lastname'])) ?></span><br>
                                    <small class="text-muted"><?= e($r['email'] ?? '') ?></small>
                                <?php else: ?>
                                    <span class="text-muted">Unbekannt</span>
                                <?php endif; ?>
                            </td>
                            <td><?= e($r['title'] ?? '—') ?></td>
                            <td><span class="text-muted small"><?= e(mb_strimwidth($r['issue'] ?? '', 0, 60, '…')) ?></span></td>
                            <td><?= ssStatusBadge($r['status']) ?></td>
                            <td class="text-muted small"><?= $r['created_at'] ? date('d.m.Y H:i', strtotime($r['created_at'])) : '—' ?></td>
                            <td class="pe-3 text-end">
                                <a href="sprechstunde.php?action=view&id=<?= (int)$r['id'] ?>" class="btn btn-sm btn-outline-primary btn-action">
                                    <i class="bi bi-eye"></i> Öffnen
                                </a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
    <?php endforeach; ?>
    <?php
    layoutEnd();
}

function renderSsView(array $data): void {
    $c    = $data['consultation'];
    $id   = (int)$c['id'];
    $csrf = csrfToken();

    layoutStart('Anfrage #' . $id, 'ss_view', 'sprechstunde');
    ?>
    <style>
        .ql-editor { min-height: 200px; font-size: 0.95rem; }
        .ql-toolbar { border-radius: 8px 8px 0 0; border-color: #dee2e6 !important; }
        .ql-container { border-radius: 0 0 8px 8px; border-color: #dee2e6 !important; }
        .history-item { border-left: 2px solid #e9ecef; padding-left: 1rem; margin-left: 0.5rem; position: relative; }
        .history-item::before { content: ''; position: absolute; left: -5px; top: 6px; width: 8px; height: 8px; border-radius: 50%; background: #dee2e6; }
        .sent-reply { background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 8px; padding: 1rem; margin-bottom: 0.75rem; }
    </style>

    <!-- Breadcrumb -->
    <nav class="mb-3">
        <ol class="breadcrumb small">
            <li class="breadcrumb-item"><a href="sprechstunde.php">Sprechstunde</a></li>
            <li class="breadcrumb-item active">Anfrage #<?= $id ?></li>
        </ol>
    </nav>

    <!-- Kopfzeile mit Status-Buttons -->
    <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
        <div>
            <h5 class="mb-1 fw-bold"><?= e($c['title'] ?? 'Ohne Betreff') ?></h5>
            <div class="d-flex align-items-center gap-2">
                <?= ssStatusBadge($c['status']) ?>
                <span class="text-muted small">Eingegangen: <?= $c['created_at'] ? date('d.m.Y H:i', strtotime($c['created_at'])) : '—' ?></span>
            </div>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <form method="POST" action="sprechstunde.php?action=resend_notification" class="d-inline"
                  onsubmit="if (!confirm('Anfrage-Benachrichtigung erneut an <?= e(implode(', ', ssNotificationRecipients())) ?> senden?')) return false; this.querySelector('button').disabled = true;">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="id" value="<?= $id ?>">
                <button type="submit" class="btn btn-outline-primary btn-sm">
                    <i class="bi bi-send me-1"></i>Anfrage-Mail erneut senden
                </button>
                <small class="d-block text-muted">An <?= e(implode(', ', ssNotificationRecipients())) ?></small>
            </form>
            <?php if ($c['status'] === 'new'): ?>
            <form method="POST" action="sprechstunde.php?action=set_status" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="id" value="<?= $id ?>">
                <input type="hidden" name="status" value="in_progress">
                <button class="btn btn-primary btn-sm"><i class="bi bi-hand-index me-1"></i>Annehmen</button>
            </form>
            <?php endif; ?>
            <?php if (in_array($c['status'], ['in_progress', 'answered'])): ?>
            <form method="POST" action="sprechstunde.php?action=set_status" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="id" value="<?= $id ?>">
                <input type="hidden" name="status" value="completed">
                <button class="btn btn-success btn-sm"><i class="bi bi-check-circle me-1"></i>Abschließen</button>
            </form>
            <?php endif; ?>
            <?php if ($c['status'] === 'completed'): ?>
            <form method="POST" action="sprechstunde.php?action=set_status" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="id" value="<?= $id ?>">
                <input type="hidden" name="status" value="new">
                <button class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-counterclockwise me-1"></i>Wieder öffnen</button>
            </form>
            <?php endif; ?>
        </div>
    </div>

    <div class="row g-4">
        <!-- ── Linke Spalte ── -->
        <div class="col-lg-4">

            <!-- Patientendaten -->
            <div class="card mb-3">
                <div class="card-header py-2"><i class="bi bi-person-circle me-2"></i>Patient</div>
                <div class="card-body small">
                    <?php if ($c['firstname'] || $c['lastname']): ?>
                    <div class="fw-semibold mb-1"><?= e(trim($c['firstname'] . ' ' . $c['lastname'])) ?></div>
                    <?php endif; ?>
                    <?php if ($c['email']): ?>
                    <div><i class="bi bi-envelope me-1 text-muted"></i><a href="mailto:<?= e($c['email']) ?>"><?= e($c['email']) ?></a></div>
                    <?php endif; ?>
                    <?php if ($c['birthdate']): ?>
                    <div class="mt-1"><i class="bi bi-calendar me-1 text-muted"></i>Geb.: <?= date('d.m.Y', strtotime($c['birthdate'])) ?></div>
                    <?php endif; ?>
                    <?php if ($c['city']): ?>
                    <div class="mt-1"><i class="bi bi-geo-alt me-1 text-muted"></i><?= e($c['city']) ?><?= $c['country'] ? ', ' . e($c['country']) : '' ?></div>
                    <?php endif; ?>
                    <?php if ($c['height'] || $c['weight']): ?>
                    <hr class="my-2">
                    <?php if ($c['height']): ?><div><i class="bi bi-rulers me-1 text-muted"></i>Größe: <?= (int)$c['height'] ?> cm</div><?php endif; ?>
                    <?php if ($c['weight']): ?><div><i class="bi bi-speedometer me-1 text-muted"></i>Gewicht: <?= (int)$c['weight'] ?> kg</div><?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Anhänge -->
            <div class="card mb-3" id="docs-card">
                <div class="card-header py-2 d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-paperclip me-2"></i>Dokumente</span>
                    <span class="badge bg-light text-dark border" id="docs-count"><?= count($data['files']) ?></span>
                </div>
                <ul class="list-group list-group-flush" id="docs-list">
                    <?php if (empty($data['files'])): ?>
                    <li class="list-group-item text-muted small py-2" id="docs-empty"><i class="bi bi-inbox me-1"></i>Keine Anhänge vorhanden.</li>
                    <?php else: ?>
                    <?php foreach ($data['files'] as $f): ?>
                    <?php
                        $displayName = $f['filename'] ?: basename($f['filepath'] ?? '') ?: ($f['consultationfileid'] ?? '—');
                        $ext         = strtolower(pathinfo($displayName, PATHINFO_EXTENSION));
                        $filepath    = $f['filepath'] ?? '';
                        $cfid        = (string)($f['consultationfileid'] ?? '');
                        // Download/Preview laufen über den Server-Endpunkt (liefert auch Altdaten
                        // aus /data/app/dhs_adapter/files/ aus, die nicht web-erreichbar sind).
                        $dlUrl       = $cfid !== '' ? 'sprechstunde.php?action=download&fid=' . urlencode($cfid) : '';
                        $previewSrc  = $dlUrl !== '' ? $dlUrl . '&inline=1' : $filepath;
                    ?>
                    <li class="list-group-item d-flex justify-content-between align-items-center py-2 small" data-fileid="<?= e($cfid) ?>">
                        <span class="d-inline-block text-truncate me-2" style="max-width:220px;cursor:pointer;"
                              title="<?= e($displayName) ?>"
                              data-name="<?= e($displayName) ?>"
                              data-path="<?= e($previewSrc) ?>"
                              data-ext="<?= e($ext) ?>"
                              onclick="previewFile(this.dataset.name, this.dataset.path, this.dataset.ext)">
                            <i class="bi bi-file-earmark me-1 text-muted"></i><?= e($displayName) ?>
                        </span>
                        <span class="d-flex gap-1 flex-shrink-0">
                            <?php if ($previewSrc !== ''): ?>
                            <a href="<?= e($previewSrc) ?>" class="btn btn-outline-secondary btn-sm btn-action" target="_blank" rel="noopener" title="Ansehen"><i class="bi bi-eye"></i></a>
                            <?php endif; ?>
                            <?php if ($dlUrl !== ''): ?>
                            <a href="<?= e($dlUrl) ?>" class="btn btn-outline-secondary btn-sm btn-action" title="Herunterladen"><i class="bi bi-download"></i></a>
                            <?php endif; ?>
                            <button class="btn btn-outline-danger btn-sm btn-action" title="Löschen"
                                    onclick="deleteFile('<?= e($cfid) ?>', this)"><i class="bi bi-trash"></i></button>
                        </span>
                    </li>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </ul>
                <div class="card-footer bg-transparent py-2">
                    <div class="d-flex gap-2 align-items-center">
                        <input type="file" id="docUploadInput" class="form-control form-control-sm" style="flex:1;min-width:0;">
                        <button class="btn btn-outline-primary btn-sm flex-shrink-0" onclick="uploadDoc()"><i class="bi bi-upload"></i></button>
                    </div>
                    <p id="doc-upload-status" class="text-muted small mb-0 mt-1"></p>
                </div>
            </div>

            <!-- Diagnosen -->
            <?php if (!empty($data['diagnoses'])): ?>
            <div class="card mb-3">
                <div class="card-header py-2 d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-clipboard2-pulse me-2"></i>Diagnosen</span>
                    <span class="badge bg-light text-dark border"><?= count($data['diagnoses']) ?></span>
                </div>
                <ul class="list-group list-group-flush">
                <?php foreach ($data['diagnoses'] as $d): ?>
                <?php
                    [$dName, $dDet] = ssMedicalValues($d, false);
                ?>
                <li class="list-group-item py-2 small">
                    <?php if ($dName): ?><strong><?= e($dName) ?></strong><?php endif; ?>
                    <?php if ($dName && $dDet): ?><br><?php endif; ?>
                    <?php if ($dDet): ?><span class="text-muted"><?= e($dDet) ?></span><?php endif; ?>
                    <?php if (!$dName && !$dDet): ?><span class="text-muted fst-italic">Keine Angaben</span><?php endif; ?>
                    <?php if (!empty($d['consultation_timestamp'])): ?>
                    <div class="text-muted" style="font-size:.75rem;"><?= e($d['consultation_timestamp']) ?></div>
                    <?php endif; ?>
                </li>
                <?php endforeach; ?>
                </ul>
            </div>
            <?php endif; ?>

            <!-- Medikamente -->
            <?php if (!empty($data['medications'])): ?>
            <div class="card mb-3">
                <div class="card-header py-2 d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-capsule me-2"></i>Medikamente</span>
                    <span class="badge bg-light text-dark border"><?= count($data['medications']) ?></span>
                </div>
                <ul class="list-group list-group-flush">
                    <?php foreach ($data['medications'] as $m): ?>
                    <?php
                        [$mName, $mDose] = ssMedicalValues($m, true);
                    ?>
                    <li class="list-group-item small py-2">
                        <?php if ($mName): ?><strong><?= e($mName) ?></strong><?php endif; ?>
                        <?php if ($mDose): ?> <span class="text-muted">&mdash; <?= e($mDose) ?></span><?php endif; ?>
                        <?php if (!$mName && !$mDose): ?><span class="text-muted fst-italic">Keine Angaben</span><?php endif; ?>
                    </li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <?php endif; ?>

            <!-- Aktivitäts-History -->
            <div class="card mb-3">
                <div class="card-header py-2 d-flex justify-content-between">
                    <span><i class="bi bi-clock-history me-2"></i>Verlauf</span>
                    <span class="badge bg-light text-dark border"><?= count($data['history']) ?></span>
                </div>
                <div class="card-body py-2 px-3" style="max-height:300px;overflow-y:auto;">
                    <?php if (empty($data['history'])): ?>
                        <p class="text-muted small mb-0">Kein Verlauf vorhanden.</p>
                    <?php else: ?>
                        <?php foreach ($data['history'] as $h): ?>
                        <div class="history-item mb-2 pb-2" style="border-bottom:1px solid #f3f4f6;">
                            <div class="d-flex justify-content-between">
                                <span class="small"><?= ssEventIcon($h['event_type']) ?> <?= e($h['description']) ?></span>
                            </div>
                            <div class="text-muted" style="font-size:0.75rem;"><?= ssHumanTime($h['created_at']) ?> &bull; <?= e($h['employee_name'] ?? '') ?></div>
                        </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Vorherige Anfragen dieses Mitglieds -->
            <?php if (!empty($data['previousConsultations'])): ?>
            <div class="card">
                <div class="card-header py-2 d-flex justify-content-between">
                    <span><i class="bi bi-journals me-2"></i>Vorherige Anfragen</span>
                    <span class="badge bg-light text-dark border"><?= count($data['previousConsultations']) ?></span>
                </div>
                <ul class="list-group list-group-flush">
                    <?php foreach ($data['previousConsultations'] as $prev): ?>
                    <li class="list-group-item py-2 small">
                        <div class="d-flex justify-content-between align-items-start gap-2">
                            <a href="sprechstunde.php?action=view&id=<?= (int)$prev['id'] ?>" class="text-decoration-none fw-semibold text-truncate" style="max-width:160px;" title="<?= e($prev['title'] ?? '') ?>">
                                <?= e($prev['title'] ?: '(kein Betreff)') ?>
                            </a>
                            <?= ssStatusBadge($prev['status']) ?>
                        </div>
                        <div class="text-muted mt-1" style="font-size:.72rem;">
                            <?= $prev['created_at'] ? date('d.m.Y H:i', strtotime($prev['created_at'])) : '—' ?>
                        </div>
                    </li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <?php endif; ?>
        </div>

        <!-- ── Rechte Spalte ── -->
        <div class="col-lg-8">

            <!-- Anfrage-Inhalt -->
            <div class="card mb-4">
                <div class="card-header py-2"><i class="bi bi-chat-left-text me-2"></i>Anfrage</div>
                <div class="card-body">
                    <?php if ($c['issue']): ?>
                    <div class="mb-3">
                        <div class="text-muted small fw-semibold mb-1">Problem / Beschwerde</div>
                        <p class="mb-0"><?= e($c['issue']) ?></p>
                    </div>
                    <?php endif; ?>
                    <?php if ($c['question']): ?>
                    <div>
                        <div class="text-muted small fw-semibold mb-1">Detaillierte Beschreibung</div>
                        <div class="p-3 bg-light rounded" style="white-space:pre-wrap;font-size:0.92rem;"><?= e($c['question']) ?></div>
                    </div>
                    <?php endif; ?>
                    <?php if (!$c['issue'] && !$c['question']): ?>
                    <p class="text-muted mb-0">Kein Inhalt vorhanden.</p>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Bereits versendete Antworten -->
            <?php if (!empty($data['sentReplies'])): ?>
            <div class="card mb-4">
                <div class="card-header py-2"><i class="bi bi-envelope-check me-2"></i>Gesendete Antworten (<?= count($data['sentReplies']) ?>)</div>
                <div class="card-body">
                    <?php foreach ($data['sentReplies'] as $r): ?>
                    <div class="sent-reply">
                        <div class="d-flex justify-content-between mb-2 small">
                            <strong><?= e($r['subject'] ?? '(kein Betreff)') ?></strong>
                            <span class="text-muted"><?= $r['sent_at'] ? date('d.m.Y H:i', strtotime($r['sent_at'])) : '' ?></span>
                        </div>
                        <div style="font-size:0.9rem;"><?= $r['body_html'] ?></div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <!-- Antwort-Editor -->
            <div class="card">
                <div class="card-header py-2 d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-pencil-square me-2"></i>Antwort verfassen</span>
                    <?php if ($data['draft']): ?>
                    <span class="badge bg-warning text-dark"><i class="bi bi-floppy me-1"></i>Entwurf vom <?= date('d.m.Y H:i', strtotime($data['draft']['updated_at'])) ?></span>
                    <?php endif; ?>
                </div>
                <div class="card-body">
                    <!-- Betreff -->
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Betreff</label>
                        <input type="text" id="replySubject" class="form-control" placeholder="Re: <?= e($c['title'] ?? '') ?>"
                               value="<?= e($data['draft']['subject'] ?? ('Re: ' . ($c['title'] ?? ''))) ?>">
                    </div>

                    <!-- WYSIWYG -->
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Nachricht</label>
                        <div id="quillEditor"><?= $data['draft']['body_html'] ?? '' ?></div>
                    </div>

                    <!-- Aktionsbuttons -->
                    <div class="d-flex gap-2 flex-wrap">
                        <button class="btn btn-outline-secondary btn-sm" onclick="saveDraft()">
                            <i class="bi bi-floppy me-1"></i>Entwurf speichern
                        </button>
                        <button class="btn btn-primary btn-sm" onclick="openSendModal()">
                            <i class="bi bi-send me-1"></i>E-Mail senden
                        </button>
                    </div>
                    <div id="draftStatus" class="mt-2 small text-muted"></div>
                </div>
            </div>
        </div>
    </div>

    <!-- E-Mail senden Modal -->
    <div class="modal fade" id="sendModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-send me-2"></i>E-Mail senden</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="sprechstunde.php?action=send_email">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <input type="hidden" name="body_html" id="sendBodyHtml">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label small fw-semibold">An (E-Mail-Adresse)</label>
                            <input type="text" name="to" class="form-control" required
                                   value="<?= e($c['email'] ?? '') ?>"
                                   placeholder="patient@beispiel.de">
                            <div class="form-text">Mehrere Adressen mit Komma oder Semikolon trennen.</div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-semibold">Betreff</label>
                            <input type="text" name="subject" id="sendSubject" class="form-control" required>
                        </div>
                        <div class="alert alert-info small mb-0">
                            <i class="bi bi-info-circle me-1"></i>
                            Der aktuelle Inhalt des Editors wird als HTML-E-Mail versendet.
                            Nach dem Senden wird der Status auf <strong>Beantwortet</strong> gesetzt.
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Abbrechen</button>
                        <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-send me-1"></i>Jetzt senden</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Quill CDN -->
    <link href="https://cdn.quilljs.com/1.3.7/quill.snow.css" rel="stylesheet">
    <script src="https://cdn.quilljs.com/1.3.7/quill.min.js"></script>
    <script>
        const quill = new Quill('#quillEditor', {
            theme: 'snow',
            placeholder: 'Antwort verfassen…',
            modules: {
                toolbar: [
                    ['bold', 'italic', 'underline'],
                    [{ 'header': [2, 3, false] }],
                    [{ 'list': 'ordered' }, { 'list': 'bullet' }],
                    ['link'],
                    ['clean']
                ]
            }
        });

        const csrf  = <?= json_encode($csrf) ?>;
        const conId = <?= $id ?>;

        function saveDraft() {
            const status = document.getElementById('draftStatus');
            status.textContent = 'Wird gespeichert…';
            const fd = new FormData();
            fd.append('csrf_token', csrf);
            fd.append('id', conId);
            fd.append('subject', document.getElementById('replySubject').value);
            fd.append('body_html', quill.root.innerHTML);
            fetch('sprechstunde.php?action=save_draft', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(j => { status.textContent = j.ok ? '✓ Entwurf gespeichert.' : 'Fehler beim Speichern.'; })
                .catch(() => { status.textContent = 'Netzwerkfehler.'; });
        }

        function openSendModal() {
            document.getElementById('sendSubject').value = document.getElementById('replySubject').value;
            document.getElementById('sendBodyHtml').value = quill.root.innerHTML;
            new bootstrap.Modal(document.getElementById('sendModal')).show();
        }

        function uploadDoc() {
            const input  = document.getElementById('docUploadInput');
            const status = document.getElementById('doc-upload-status');
            if (!input.files.length) return;
            status.textContent = 'Wird hochgeladen…';
            const fd = new FormData();
            fd.append('csrf_token', csrf);
            fd.append('id', conId);
            fd.append('file', input.files[0]);
            fetch('sprechstunde.php?action=upload', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(j => {
                    if (j.ok) {
                        input.value = '';
                        status.textContent = '';
                        addDocToList(j.fileId, j.originalName, j.url);
                    } else {
                        status.textContent = 'Fehler: ' + (j.error || 'Unbekannt');
                    }
                })
                .catch(() => { status.textContent = 'Netzwerkfehler.'; });
        }

        function addDocToList(fileId, name, url) {
            const list    = document.getElementById('docs-list');
            const empty   = document.getElementById('docs-empty');
            const counter = document.getElementById('docs-count');
            if (empty) empty.remove();
            const li = document.createElement('li');
            li.className = 'list-group-item d-flex justify-content-between align-items-center py-2 small';
            li.dataset.fileid = fileId;
            const ext = (name.split('.').pop() || '').toLowerCase();
            li.innerHTML = `<span class="d-inline-block text-truncate me-2" style="max-width:220px;cursor:pointer;" title="${escHtml(name)}" data-name="${escHtml(name)}" data-path="${escHtml(url)}" data-ext="${escHtml(ext)}" onclick="previewFile(this.dataset.name,this.dataset.path,this.dataset.ext)"><i class="bi bi-file-earmark me-1 text-muted"></i>${escHtml(name)}</span>`
                + `<span class="d-flex gap-1 flex-shrink-0">`
                + `<a href="${escHtml(url)}" class="btn btn-outline-secondary btn-sm btn-action" target="_blank"><i class="bi bi-download"></i></a>`
                + `<button class="btn btn-outline-danger btn-sm btn-action" onclick="deleteFile('${escHtml(fileId)}', this)"><i class="bi bi-trash"></i></button>`
                + `</span>`;
            list.appendChild(li);
            counter.textContent = list.querySelectorAll('li[data-fileid]').length;
        }

        function deleteFile(fileId, btn) {
            if (!confirm('Datei wirklich löschen?')) return;
            const fd = new FormData();
            fd.append('csrf_token', csrf);
            fd.append('file_id', fileId);
            fetch('sprechstunde.php?action=delete_file', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(j => {
                    if (j.ok) {
                        const li      = btn.closest('li');
                        const list    = document.getElementById('docs-list');
                        const counter = document.getElementById('docs-count');
                        li.remove();
                        const remaining = list.querySelectorAll('li[data-fileid]').length;
                        counter.textContent = remaining;
                        if (!remaining) {
                            const empty = document.createElement('li');
                            empty.id = 'docs-empty';
                            empty.className = 'list-group-item text-muted small py-2';
                            empty.innerHTML = '<i class="bi bi-inbox me-1"></i>Keine Anhänge vorhanden.';
                            list.appendChild(empty);
                        }
                    } else {
                        alert('Fehler: ' + (j.error || 'Unbekannt'));
                    }
                });
        }

        function escHtml(s) { return String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }

        function previewFile(name, filepath, ext) {
            if (filepath && filepath.startsWith('sprechstunde.php?action=download&') && !filepath.includes('inline=')) filepath += '&inline=1';
            document.getElementById('filePreviewTitle').textContent = name;
            const body   = document.getElementById('filePreviewBody');
            const footer = document.getElementById('filePreviewFooter');
            const dl     = document.getElementById('filePreviewDownload');
            const imgExts = ['jpg','jpeg','png','gif','webp'];
            body.innerHTML = '';
            if (!filepath) {
                body.innerHTML = '<div class="d-flex flex-column align-items-center justify-content-center py-5 text-muted">'
                    + '<i class="bi bi-cloud-slash" style="font-size:3rem;"></i>'
                    + '<p class="mt-3 mb-0">Datei wurde im alten System gespeichert und steht hier nicht zur Verfügung.</p>'
                    + '</div>';
                footer.style.display = 'none';
            } else if (imgExts.includes(ext)) {
                body.innerHTML = '<div class="p-2 text-center bg-light"><img src="' + escHtml(filepath) + '" class="img-fluid" style="max-height:75vh;" alt="' + escHtml(name) + '"></div>';
                dl.href = filepath;
                footer.style.display = '';
            } else if (ext === 'pdf') {
                body.innerHTML = '<iframe src="' + escHtml(filepath) + '" style="width:100%;height:75vh;border:0;" title="' + escHtml(name) + '"></iframe>';
                dl.href = filepath;
                footer.style.display = '';
            } else {
                body.innerHTML = '<div class="d-flex flex-column align-items-center justify-content-center py-5 text-muted">'
                    + '<i class="bi bi-file-earmark" style="font-size:3rem;"></i>'
                    + '<p class="mt-3 mb-0">Vorschau für diesen Dateityp nicht möglich.</p>'
                    + '</div>';
                dl.href = filepath;
                footer.style.display = '';
            }
            bootstrap.Modal.getOrCreateInstance(document.getElementById('filePreviewModal')).show();
        }

        // Auto-save Entwurf alle 2 Minuten
        setInterval(saveDraft, 120000);
    </script>

    <!-- Datei-Vorschau-Modal -->
    <div class="modal fade" id="filePreviewModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header border-0 py-2">
                    <h6 class="modal-title text-truncate me-3" id="filePreviewTitle"></h6>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body p-0" id="filePreviewBody" style="min-height:300px;"></div>
                <div class="modal-footer border-0 py-2" id="filePreviewFooter" style="display:none;">
                    <a id="filePreviewDownload" href="#" class="btn btn-sm btn-outline-secondary" target="_blank" download>
                        <i class="bi bi-download me-1"></i>Herunterladen
                    </a>
                </div>
            </div>
        </div>
    </div>

    <?php
    layoutEnd();
}

// ============================================================
// ANALYSE
// ============================================================

function ssLike(PDO $db, array $keywords): string {
    return implode(' OR ', array_map(
        fn($kw) => "question LIKE '%" . str_replace("'", "''", $kw) . "%'",
        $keywords
    ));
}

function ssClusterCount(PDO $db, array $keywords): int {
    $likes = ssLike($db, $keywords);
    return (int)$db->query("SELECT COUNT(*) FROM consultation WHERE question IS NOT NULL AND ($likes)")->fetchColumn();
}

function handleSsAnalyse(): void {
    $db    = getDb();
    $total = (int)$db->query("SELECT COUNT(*) FROM consultation WHERE question IS NOT NULL AND question != ''")->fetchColumn();

    // 1. Issue-Statistik
    $issues = $db->query("
        SELECT issue, COUNT(*) AS n
        FROM consultation
        WHERE issue IS NOT NULL AND issue NOT IN ('', 'Issue')
        GROUP BY issue ORDER BY n DESC
    ")->fetchAll();

    // 2. Medizinische Themen-Cluster (Keyword-Analyse im Fragetext)
    $topicDefs = [
        ['icon' => 'bi-heart-pulse-fill',      'label' => 'Vorhofflimmern / Rhythmusstörungen',     'color' => 'danger',
         'kws'  => ['Vorhofflimmern', 'Vorhofflattern', 'Herzrhythmus', 'Herzrasen', 'Tachykardie', 'Bradykardie', 'Arrhythmie', 'Extrasystole']],
        ['icon' => 'bi-lightning-charge-fill', 'label' => 'Herzschrittmacher / ICD / Defibrillator','color' => 'primary',
         'kws'  => ['Schrittmacher', 'ICD', 'Defibrillator', 'CRT', 'Herzschrittmacher']],
        ['icon' => 'bi-activity',              'label' => 'KHK / Herzinfarkt / Stent / Bypass',     'color' => 'danger',
         'kws'  => ['Herzinfarkt', 'NSTEMI', 'STEMI', 'Stent', 'Bypass', 'KHK', 'Koronar', 'koronare', 'Angina']],
        ['icon' => 'bi-fan',                   'label' => 'Herzklappen',                            'color' => 'info',
         'kws'  => ['Aortenklappe', 'Mitralklappe', 'Klappenersatz', 'Aortenstenose', 'Herzklappe', 'Trikuspidal', 'TAVI']],
        ['icon' => 'bi-droplet-half',          'label' => 'Herzinsuffizienz / Herzschwäche',        'color' => 'warning',
         'kws'  => ['Herzinsuffizienz', 'Herzschwäche', 'Ejektionsfraktion', 'Pumpschwäche', 'EF ', 'BNP', 'NT-proBNP']],
        ['icon' => 'bi-thermometer-high',      'label' => 'Bluthochdruck / Hypertonie',            'color' => 'warning',
         'kws'  => ['Bluthochdruck', 'Hypertonie', 'Hochdruck']],
        ['icon' => 'bi-droplet',               'label' => 'Cholesterin / Lipide',                  'color' => 'secondary',
         'kws'  => ['Cholesterin', 'LDL', 'HDL', 'Triglyzeride', 'Lipidsenker', 'Statin']],
        ['icon' => 'bi-capsule-pill',          'label' => 'Medikamente / Antikoagulation',          'color' => 'primary',
         'kws'  => ['Marcumar', 'Xarelto', 'Eliquis', 'Aspirin', 'Betablocker', 'Blutverdünner', 'Antikoagulation', ' ASS ']],
        ['icon' => 'bi-lungs-fill',            'label' => 'Atemnot / Luftnot',                     'color' => 'info',
         'kws'  => ['Atemnot', 'Luftnot', 'Dyspnoe', 'kurzatmig', 'atemlos']],
        ['icon' => 'bi-bicycle',               'label' => 'Sport & körperliche Aktivität',          'color' => 'success',
         'kws'  => ['Sport', 'Laufen', 'Joggen', 'Fahrrad', 'Bewegung', 'Training', 'Fitness', 'Wandern', 'Schwimmen', 'Reha']],
        ['icon' => 'bi-emoji-frown',           'label' => 'Angst / Psyche / Stress',               'color' => 'warning',
         'kws'  => ['Angst', 'Panikattacke', 'psychisch', 'Stress', 'Depression', 'erschöpft', 'Erschöpfung', 'Burnout']],
        ['icon' => 'bi-exclamation-circle',    'label' => 'Schwindel / Ohnmacht / Synkope',        'color' => 'secondary',
         'kws'  => ['Schwindel', 'Ohnmacht', 'Synkope', 'schwindelig', 'schwindlig', 'Bewusstlosigkeit']],
    ];
    foreach ($topicDefs as &$t) { $t['count'] = ssClusterCount($db, $t['kws']); }
    unset($t);
    usort($topicDefs, fn($a, $b) => $b['count'] - $a['count']);

    // 3. Emotionale Indikatoren
    $emotionDefs = [
        ['icon' => 'bi-emoji-frown-fill',       'label' => 'Angst & Besorgnis',           'color' => 'warning',
         'kws'  => ['Angst', 'ängstlich', 'Bedenken', 'Sorge', 'besorgt', 'unsicher', 'Ängste', 'bange']],
        ['icon' => 'bi-heartbreak-fill',        'label' => 'Verzweiflung / Hilflosigkeit', 'color' => 'danger',
         'kws'  => ['verzweifelt', 'hilflos', 'unerträglich', 'leiden', 'leide', 'nicht mehr weiter']],
        ['icon' => 'bi-exclamation-diamond-fill','label' => 'Dringlichkeit / Notfall',     'color' => 'danger',
         'kws'  => ['dringend', 'sofort', 'unbedingt', 'eilig', 'Notfall']],
        ['icon' => 'bi-bandaid-fill',           'label' => 'Schmerzen & starke Beschwerden','color' => 'danger',
         'kws'  => ['Schmerzen', 'Schmerz', 'schmerzhaft', 'brennt', 'drückt', 'starke Schmerzen']],
        ['icon' => 'bi-stars',                  'label' => 'Hoffnung & Dankbarkeit',       'color' => 'success',
         'kws'  => ['hoffe', 'Hoffnung', 'dankbar', 'Dankeschön', 'herzlichen Dank', 'vielen Dank', 'danke für']],
        ['icon' => 'bi-question-circle-fill',   'label' => 'Unsicherheit / Verwirrung',   'color' => 'secondary',
         'kws'  => ['verstehe nicht', 'unklar', 'weiß nicht', 'bin unsicher', 'keine Ahnung', 'nicht sicher']],
    ];
    foreach ($emotionDefs as &$e) { $e['count'] = ssClusterCount($db, $e['kws']); }
    unset($e);

    // 4. Altersverteilung
    $ageRows = $db->query("
        SELECT
          CASE
            WHEN YEAR(NOW()) - YEAR(birthdate) < 40 THEN 'unter 40'
            WHEN YEAR(NOW()) - YEAR(birthdate) < 50 THEN '40–49'
            WHEN YEAR(NOW()) - YEAR(birthdate) < 60 THEN '50–59'
            WHEN YEAR(NOW()) - YEAR(birthdate) < 70 THEN '60–69'
            WHEN YEAR(NOW()) - YEAR(birthdate) < 80 THEN '70–79'
            ELSE '80 und älter'
          END AS bracket,
          COUNT(*) AS n
        FROM consultation
        WHERE birthdate IS NOT NULL AND YEAR(birthdate) BETWEEN 1920 AND 2015
        GROUP BY bracket
        ORDER BY MIN(YEAR(NOW()) - YEAR(birthdate))
    ")->fetchAll();

    // 5. Saisonale Referenzen
    $seasonDefs = [
        ['icon' => 'bi-snow2',               'label' => 'Weihnachten / Advent / Silvester', 'color' => 'info',
         'kws'  => ['Weihnachten', 'Weihnacht', 'Heiligabend', 'Advent', 'Silvester', 'Neujahr', 'Jahreswechsel']],
        ['icon' => 'bi-flower1',             'label' => 'Ostern / Frühling / Frühjahr',    'color' => 'success',
         'kws'  => ['Ostern', 'Osterfest', 'Frühling', 'Frühjahr']],
        ['icon' => 'bi-brightness-high-fill','label' => 'Sommer / Hitze / Urlaub / Reise', 'color' => 'warning',
         'kws'  => ['Sommer', 'sommerlich', 'Hitze', 'heiß', 'Hitzewelle', 'Urlaub', 'Reise', 'Flugreise']],
        ['icon' => 'bi-thermometer-snow',    'label' => 'Winter / Kälte / Frost',          'color' => 'primary',
         'kws'  => ['Winter', 'winterlich', 'Kälte', 'Frost', 'Schnee', 'eisig']],
        ['icon' => 'bi-wind',                'label' => 'Herbst',                          'color' => 'secondary',
         'kws'  => ['Herbst', 'herbstlich']],
    ];
    foreach ($seasonDefs as &$s) { $s['count'] = ssClusterCount($db, $s['kws']); }
    unset($s);

    // 6. Monats-Nennungen (1 Query)
    $mRow = $db->query("
        SELECT
          SUM(question LIKE '%Januar%') AS jan, SUM(question LIKE '%Februar%')   AS feb,
          SUM(question LIKE '%März%')   AS mar, SUM(question LIKE '%April%')     AS apr,
          SUM(question LIKE '%Mai%')    AS mai, SUM(question LIKE '%Juni%')      AS jun,
          SUM(question LIKE '%Juli%')   AS jul, SUM(question LIKE '%August%')    AS aug,
          SUM(question LIKE '%September%') AS sep, SUM(question LIKE '%Oktober%') AS okt,
          SUM(question LIKE '%November%')  AS nov, SUM(question LIKE '%Dezember%') AS dez
        FROM consultation WHERE question IS NOT NULL AND question != ''
    ")->fetch();
    $months = [
        'Jan' => (int)$mRow['jan'], 'Feb' => (int)$mRow['feb'], 'Mär' => (int)$mRow['mar'],
        'Apr' => (int)$mRow['apr'], 'Mai' => (int)$mRow['mai'], 'Jun' => (int)$mRow['jun'],
        'Jul' => (int)$mRow['jul'], 'Aug' => (int)$mRow['aug'], 'Sep' => (int)$mRow['sep'],
        'Okt' => (int)$mRow['okt'], 'Nov' => (int)$mRow['nov'], 'Dez' => (int)$mRow['dez'],
    ];

    // 7. BMI / Körperdaten-Analyse
    $bmiWhere = "weight BETWEEN 30 AND 250 AND height BETWEEN 100 AND 220";

    $bmiStats = $db->query("
        SELECT COUNT(*) AS n,
               ROUND(AVG(weight), 1)                             AS avg_weight,
               ROUND(AVG(height), 1)                             AS avg_height,
               ROUND(AVG(weight / POW(height / 100.0, 2)), 1)   AS avg_bmi,
               ROUND(MIN(weight / POW(height / 100.0, 2)), 1)   AS min_bmi,
               ROUND(MAX(weight / POW(height / 100.0, 2)), 1)   AS max_bmi
        FROM consultation WHERE $bmiWhere
    ")->fetch();

    $bmiClasses = $db->query("
        SELECT
            CASE
                WHEN weight / POW(height / 100.0, 2) < 18.5 THEN 'Untergewicht'
                WHEN weight / POW(height / 100.0, 2) < 25.0 THEN 'Normalgewicht'
                WHEN weight / POW(height / 100.0, 2) < 30.0 THEN 'Übergewicht'
                WHEN weight / POW(height / 100.0, 2) < 35.0 THEN 'Adipositas Gr. I'
                WHEN weight / POW(height / 100.0, 2) < 40.0 THEN 'Adipositas Gr. II'
                ELSE                                              'Adipositas Gr. III'
            END AS cls,
            COUNT(*) AS n
        FROM consultation WHERE $bmiWhere
        GROUP BY cls
        ORDER BY AVG(weight / POW(height / 100.0, 2))
    ")->fetchAll();

    $bmiByIssue = $db->query("
        SELECT issue,
               COUNT(*) AS n,
               ROUND(AVG(weight / POW(height / 100.0, 2)), 1) AS avg_bmi,
               ROUND(AVG(weight), 0)                           AS avg_weight,
               ROUND(AVG(height), 0)                           AS avg_height
        FROM consultation
        WHERE $bmiWhere AND issue IS NOT NULL AND issue NOT IN ('', 'Issue')
        GROUP BY issue HAVING n >= 3
        ORDER BY avg_bmi DESC
    ")->fetchAll();

    // Ø BMI pro medizinischem Themencluster (selbe keyword-Gruppen wie oben)
    $topicsByBmi = [];
    foreach ($topicDefs as $t) {
        $likes = ssLike($db, $t['kws']);
        $row   = $db->query("
            SELECT COUNT(*) AS n,
                   ROUND(AVG(weight / POW(height / 100.0, 2)), 1) AS avg_bmi,
                   ROUND(AVG(weight), 0)                           AS avg_weight
            FROM consultation
            WHERE $bmiWhere AND question IS NOT NULL AND ($likes)
        ")->fetch();
        $topicsByBmi[] = [
            'label'      => $t['label'],
            'icon'       => $t['icon'],
            'color'      => $t['color'],
            'n'          => (int)($row['n'] ?? 0),
            'avg_bmi'    => isset($row['avg_bmi']) ? (float)$row['avg_bmi'] : null,
            'avg_weight' => (int)($row['avg_weight'] ?? 0),
        ];
    }
    usort($topicsByBmi, fn($a, $b) => ($b['avg_bmi'] ?? 0) <=> ($a['avg_bmi'] ?? 0));

    renderSsAnalyse([
        'total'       => $total,
        'issues'      => $issues,
        'topics'      => $topicDefs,
        'emotion'     => $emotionDefs,
        'ages'        => $ageRows,
        'seasons'     => $seasonDefs,
        'months'      => $months,
        'bmi_stats'   => $bmiStats,
        'bmi_classes' => $bmiClasses,
        'bmi_issue'   => $bmiByIssue,
        'topics_bmi'  => $topicsByBmi,
    ]);
}

function renderSsAnalyse(array $d): void {
    layoutStart('Sprechstunde — Analyse', 'ss_list', 'sprechstunde');
    $total     = $d['total'];
    $issues    = $d['issues'];
    $topics    = $d['topics'];
    $emotion   = $d['emotion'];
    $ages      = $d['ages'];
    $seasons   = $d['seasons'];
    $months    = $d['months'];
    $bmiStats  = $d['bmi_stats']  ?? [];
    $bmiClasses= $d['bmi_classes'] ?? [];
    $bmiByIssue= $d['bmi_issue']  ?? [];
    $topicsBmi = $d['topics_bmi'] ?? [];

    $maxIssue  = max(1, ...array_column($issues, 'n'));
    $maxTopic  = max(1, ...array_column($topics, 'count'));
    $maxEmo    = max(1, ...array_column($emotion, 'count'));
    $maxAge    = empty($ages) ? 1 : max(1, ...array_column($ages, 'n'));
    $maxMonth  = max(1, ...array_values($months));
    $maxSeason = max(1, ...array_column($seasons, 'count'));

    // Helper closure: labeled progress bar
    $bar = fn(string $label, int $count, int $maxVal, int $tot, string $color, string $icon = '') =>
        '<div class="mb-2">'
        . '<div class="d-flex justify-content-between align-items-center mb-1">'
        . '<span class="small fw-semibold text-body">'
        . ($icon ? "<i class=\"bi {$icon} me-2 text-{$color}\"></i>" : '')
        . e($label) . '</span>'
        . '<span class="small text-muted ms-2 text-nowrap">'
        . number_format($count) . ' &nbsp;<span class="text-secondary" style="font-size:11px;">'
        . ($tot > 0 ? round($count / $tot * 100, 1) : 0) . '%</span></span>'
        . '</div>'
        . '<div class="progress" style="height:10px;border-radius:6px;">'
        . '<div class="progress-bar bg-' . $color . '" style="width:' . ($maxVal > 0 ? round($count / $maxVal * 100, 1) : 0) . '%;border-radius:6px;" role="progressbar"></div>'
        . '</div></div>';
    ?>

    <!-- Top-Navigation -->
    <div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-2">
        <ul class="nav nav-pills mb-0">
            <li class="nav-item">
                <a class="nav-link" href="sprechstunde.php">
                    <i class="bi bi-inbox me-1"></i>Anfragen
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link active" href="sprechstunde.php?action=analyse">
                    <i class="bi bi-bar-chart-line me-1"></i>Analyse
                </a>
            </li>
        </ul>
        <a href="sprechstunde.php?action=analyse_export" target="_blank"
           class="btn btn-outline-secondary btn-sm d-flex align-items-center gap-2">
            <i class="bi bi-file-earmark-pdf"></i>
            PDF-Export
        </a>
    </div>

    <!-- Übersicht -->
    <div class="row g-3 mb-4">
        <div class="col-sm-4">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body d-flex align-items-center gap-3">
                    <div class="rounded-circle d-flex align-items-center justify-content-center bg-primary bg-opacity-10 flex-shrink-0"
                         style="width:44px;height:44px;">
                        <i class="bi bi-chat-dots-fill text-primary fs-5"></i>
                    </div>
                    <div>
                        <div class="fw-bold fs-3 lh-1"><?= number_format($total, 0, ',', '.') ?></div>
                        <div class="text-muted small">Anfragen analysiert</div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-sm-4">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body d-flex align-items-center gap-3">
                    <div class="rounded-circle d-flex align-items-center justify-content-center bg-success bg-opacity-10 flex-shrink-0"
                         style="width:44px;height:44px;">
                        <i class="bi bi-tags-fill text-success fs-5"></i>
                    </div>
                    <div>
                        <div class="fw-bold fs-3 lh-1"><?= count($issues) ?></div>
                        <div class="text-muted small">Themenkategorien (Issues)</div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-sm-4">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body d-flex align-items-center gap-3">
                    <div class="rounded-circle d-flex align-items-center justify-content-center bg-warning bg-opacity-10 flex-shrink-0"
                         style="width:44px;height:44px;">
                        <i class="bi bi-emoji-frown-fill text-warning fs-5"></i>
                    </div>
                    <div>
                        <?php
                        $angstn = 0;
                        foreach ($emotion as $em) {
                            if (str_contains($em['label'], 'Angst')) { $angstn = $em['count']; break; }
                        }
                        ?>
                        <div class="fw-bold fs-3 lh-1"><?= $total > 0 ? round($angstn / $total * 100) . '%' : '—' ?></div>
                        <div class="text-muted small">der Anfragen mit Angst/Sorge</div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-4">

        <!-- Issue-Statistik -->
        <div class="col-12">
            <div class="card shadow-sm border-0">
                <div class="card-header bg-transparent border-bottom-0 pt-3 pb-0">
                    <h6 class="fw-bold mb-0"><i class="bi bi-tags me-2 text-primary"></i>Themenverteilung nach Issue</h6>
                    <p class="text-muted small mb-0">Selbst-Kategorisierung der Patienten beim Absenden der Anfrage</p>
                </div>
                <div class="card-body pt-3">
                    <div class="row g-0">
                        <div class="col-lg-8">
                        <?php foreach ($issues as $iss): ?>
                            <?= $bar($iss['issue'], (int)$iss['n'], $maxIssue, $total, 'primary') ?>
                        <?php endforeach; ?>
                        </div>
                        <div class="col-lg-4 ps-lg-4 d-flex align-items-center justify-content-center">
                            <div class="text-center py-3">
                                <?php $top = $issues[0] ?? null; ?>
                                <?php if ($top): ?>
                                <i class="bi bi-trophy-fill text-warning fs-2 mb-2 d-block"></i>
                                <div class="badge bg-primary fs-6 px-3 py-2 mb-1"><?= e($top['issue']) ?></div>
                                <div class="text-muted small mt-2">häufigstes Thema</div>
                                <div class="fw-bold mt-1"><?= number_format((int)$top['n'], 0, ',', '.') ?> Anfragen</div>
                                <div class="text-muted small"><?= round($top['n'] / $total * 100, 1) ?>% aller Anfragen</div>
                                <?php if (isset($issues[1])): ?>
                                <hr class="my-2">
                                <div class="badge bg-secondary px-2 py-1"><?= e($issues[1]['issue']) ?></div>
                                <div class="text-muted small mt-1"><?= number_format((int)$issues[1]['n'], 0, ',', '.') ?> Anfragen</div>
                                <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Medizinische Themen -->
        <div class="col-md-6">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-header bg-transparent border-bottom-0 pt-3 pb-0">
                    <h6 class="fw-bold mb-0"><i class="bi bi-heart-pulse me-2 text-danger"></i>Häufig besprochene Themen</h6>
                    <p class="text-muted small mb-0">Keyword-Analyse im Fragetext — Mehrfachnennungen möglich</p>
                </div>
                <div class="card-body pt-3">
                    <?php foreach ($topics as $t): ?>
                    <?= $bar($t['label'], $t['count'], $maxTopic, $total, $t['color'], $t['icon']) ?>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <!-- Emotionale Indikatoren -->
        <div class="col-md-6">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-header bg-transparent border-bottom-0 pt-3 pb-0">
                    <h6 class="fw-bold mb-0"><i class="bi bi-emoji-expressionless me-2 text-warning"></i>Emotionale Indikatoren</h6>
                    <p class="text-muted small mb-0">Wie Patienten ihre Situation beschreiben</p>
                </div>
                <div class="card-body pt-3">
                    <?php foreach ($emotion as $em): ?>
                    <div class="mb-3">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <span class="small fw-semibold">
                                <i class="bi <?= $em['icon'] ?> me-2 text-<?= $em['color'] ?>"></i><?= e($em['label']) ?>
                            </span>
                            <span class="small text-muted ms-2">
                                <?= number_format($em['count']) ?>
                                <span class="badge bg-<?= $em['color'] ?> bg-opacity-75 ms-1" style="font-size:10px;">
                                    <?= $total > 0 ? round($em['count'] / $total * 100, 1) : 0 ?>%
                                </span>
                            </span>
                        </div>
                        <div class="progress" style="height:12px;border-radius:6px;">
                            <div class="progress-bar bg-<?= $em['color'] ?>"
                                 style="width:<?= $maxEmo > 0 ? round($em['count'] / $maxEmo * 100, 1) : 0 ?>%;border-radius:6px;"></div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    <div class="alert alert-light border mt-2 mb-0 py-2 px-3" style="font-size:11px;">
                        <i class="bi bi-info-circle me-1"></i>
                        Anfragen, in denen der Begriff explizit vorkommt. Eine Anfrage kann mehrere Indikatoren enthalten.
                    </div>
                </div>
            </div>
        </div>

        <!-- Altersverteilung -->
        <div class="col-md-4">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-header bg-transparent border-bottom-0 pt-3 pb-0">
                    <h6 class="fw-bold mb-0"><i class="bi bi-person-badge me-2 text-secondary"></i>Altersverteilung</h6>
                    <p class="text-muted small mb-0">Errechnet aus dem Geburtsdatum</p>
                </div>
                <div class="card-body pt-3">
                <?php
                $agePalette = ['secondary','primary','info','success','warning','danger'];
                foreach ($ages as $i => $ar):
                    $col = $agePalette[$i % count($agePalette)];
                ?>
                <div class="mb-2">
                    <div class="d-flex justify-content-between mb-1">
                        <span class="small fw-semibold"><?= e($ar['bracket']) ?></span>
                        <span class="small text-muted"><?= number_format($ar['n']) ?>
                            <span style="font-size:10px;">(<?= $total > 0 ? round($ar['n']/$total*100,1) : 0 ?>%)</span>
                        </span>
                    </div>
                    <div class="progress" style="height:10px;border-radius:6px;">
                        <div class="progress-bar bg-<?= $col ?>"
                             style="width:<?= $maxAge > 0 ? round($ar['n']/$maxAge*100,1) : 0 ?>%;border-radius:6px;"></div>
                    </div>
                </div>
                <?php endforeach; ?>
                <?php if (empty($ages)): ?><p class="text-muted small">Keine Geburtsdaten verfügbar.</p><?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Saisonale Referenzen + Monats-Heatmap -->
        <div class="col-md-8">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-header bg-transparent border-bottom-0 pt-3 pb-0">
                    <h6 class="fw-bold mb-0"><i class="bi bi-calendar3 me-2 text-success"></i>Zeitliche &amp; saisonale Referenzen</h6>
                    <p class="text-muted small mb-0">
                        Patienten beschreiben <em>wann</em> Beschwerden auftraten — Nennungen im Fragetext
                    </p>
                </div>
                <div class="card-body pt-3">
                    <div class="row g-2 mb-3">
                    <?php foreach ($seasons as $s):
                        $pct = $maxSeason > 0 ? round($s['count'] / $maxSeason * 100) : 0;
                    ?>
                    <div class="col-sm-6">
                        <div class="d-flex align-items-center gap-2 p-2 rounded border h-100" style="background:rgba(0,0,0,.015);">
                            <i class="bi <?= $s['icon'] ?> text-<?= $s['color'] ?> fs-5 flex-shrink-0"></i>
                            <div class="flex-grow-1 min-w-0">
                                <div class="small fw-semibold text-truncate"><?= e($s['label']) ?></div>
                                <div class="progress mt-1" style="height:5px;border-radius:3px;">
                                    <div class="progress-bar bg-<?= $s['color'] ?>" style="width:<?= $pct ?>%;border-radius:3px;"></div>
                                </div>
                            </div>
                            <span class="badge bg-<?= $s['color'] ?> bg-opacity-75 ms-1 flex-shrink-0"><?= $s['count'] ?></span>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    </div>

                    <!-- Monats-Heatmap -->
                    <div class="border-top pt-3">
                        <div class="small fw-semibold text-muted mb-2">
                            <i class="bi bi-calendar-month me-1"></i>Monatsnennungen im Fragetext
                        </div>
                        <div class="d-flex gap-1 flex-wrap">
                        <?php
                        $mColors = ['Jan'=>'info','Feb'=>'info','Mär'=>'success','Apr'=>'success',
                                    'Mai'=>'success','Jun'=>'warning','Jul'=>'warning','Aug'=>'warning',
                                    'Sep'=>'secondary','Okt'=>'secondary','Nov'=>'secondary','Dez'=>'info'];
                        foreach ($months as $mon => $cnt):
                            $intensity = $maxMonth > 0 ? $cnt / $maxMonth : 0;
                            $color     = $mColors[$mon] ?? 'primary';
                            $alpha     = max(0.12, min(0.85, $intensity));
                        ?>
                        <div class="text-center rounded-2 p-2 flex-grow-1"
                             style="min-width:52px;border:1px solid rgba(0,0,0,.06);background:var(--bs-<?= $color ?>-bg-subtle,rgba(13,110,253,<?= round($alpha,2) ?>));">
                            <div class="fw-bold" style="font-size:14px;line-height:1.2;"><?= $cnt ?></div>
                            <div class="text-muted" style="font-size:10px;"><?= $mon ?></div>
                        </div>
                        <?php endforeach; ?>
                        </div>
                        <p class="text-muted mt-2 mb-0" style="font-size:11px;">
                            <i class="bi bi-info-circle me-1"></i>
                            Alle Anfragen wurden als Bulk-Import erfasst. Die Monatsnennungen zeigen, wann
                            Patienten ihre Beschwerden zeitlich einordnen — nicht wann sie die Anfrage stellten.
                        </p>
                    </div>
                </div>
            </div>
        </div>

        <!-- ── BMI / Körperdaten & Anfragemuster ─────────────────────────── -->
        <div class="col-12">
          <div class="card shadow-sm border-0">
            <div class="card-header bg-transparent border-bottom-0 pt-3 pb-0">
              <h6 class="fw-bold mb-0">
                <i class="bi bi-person-bounding-box me-2 text-primary"></i>Körperdaten &amp; Anfragemuster
              </h6>
              <p class="text-muted small mb-0">
                Zusammenhang zwischen Gewicht, Größe (BMI) und dem Anfrage-Thema
              </p>
            </div>
            <div class="card-body pt-3">
            <?php if (empty($bmiStats) || (int)($bmiStats['n'] ?? 0) === 0): ?>
              <p class="text-muted small">Keine Anfragen mit Körperdaten (Gewicht &amp; Größe) vorhanden.</p>
            <?php else:
              $bmiN      = (int)$bmiStats['n'];
              $avgBmi    = (float)($bmiStats['avg_bmi'] ?? 0);
              $bmiColor  = $avgBmi < 18.5 ? 'info' : ($avgBmi < 25 ? 'success' : ($avgBmi < 30 ? 'warning' : 'danger'));
              $bmiLabel  = $avgBmi < 18.5 ? 'Untergewicht' : ($avgBmi < 25 ? 'Normalgewicht' : ($avgBmi < 30 ? 'Übergewicht' : 'Adipositas'));
            ?>

              <!-- KPI-Karten -->
              <div class="row g-2 mb-4">
                <div class="col-6 col-md-3">
                  <div class="rounded-3 border p-3 text-center">
                    <div class="fw-bold fs-4 text-primary"><?= number_format($bmiN) ?></div>
                    <div class="small text-muted">Anfragen mit Körperdaten</div>
                    <div class="text-muted" style="font-size:10px;"><?= $total > 0 ? round($bmiN / $total * 100, 1) : 0 ?>% aller Anfragen</div>
                  </div>
                </div>
                <div class="col-6 col-md-3">
                  <div class="rounded-3 border border-<?= $bmiColor ?> p-3 text-center">
                    <div class="fw-bold fs-4 text-<?= $bmiColor ?>"><?= $bmiStats['avg_bmi'] ?></div>
                    <div class="small text-muted">Ø BMI</div>
                    <div class="small text-<?= $bmiColor ?>"><?= $bmiLabel ?></div>
                  </div>
                </div>
                <div class="col-6 col-md-3">
                  <div class="rounded-3 border p-3 text-center">
                    <div class="fw-bold fs-4"><?= $bmiStats['avg_weight'] ?> <small class="fs-6 fw-normal text-muted">kg</small></div>
                    <div class="small text-muted">Ø Gewicht</div>
                    <div class="text-muted" style="font-size:10px;">Min–Max BMI: <?= $bmiStats['min_bmi'] ?>–<?= $bmiStats['max_bmi'] ?></div>
                  </div>
                </div>
                <div class="col-6 col-md-3">
                  <div class="rounded-3 border p-3 text-center">
                    <div class="fw-bold fs-4"><?= $bmiStats['avg_height'] ?> <small class="fs-6 fw-normal text-muted">cm</small></div>
                    <div class="small text-muted">Ø Größe</div>
                  </div>
                </div>
              </div>

              <div class="row g-4">

                <!-- BMI-Klassenverteilung -->
                <div class="col-lg-5">
                  <div class="small fw-semibold text-muted mb-3">
                    <i class="bi bi-bar-chart-steps me-1"></i>BMI-Klassenverteilung
                  </div>
                  <?php
                  $bmiClassMeta = [
                    'Untergewicht'      => ['color'=>'info',    'range'=>'< 18,5',    'icon'=>'bi-arrow-down-circle'],
                    'Normalgewicht'     => ['color'=>'success', 'range'=>'18,5–24,9', 'icon'=>'bi-check-circle-fill'],
                    'Übergewicht'       => ['color'=>'warning', 'range'=>'25–29,9',   'icon'=>'bi-exclamation-circle'],
                    'Adipositas Gr. I'  => ['color'=>'warning', 'range'=>'30–34,9',   'icon'=>'bi-exclamation-triangle-fill'],
                    'Adipositas Gr. II' => ['color'=>'danger',  'range'=>'35–39,9',   'icon'=>'bi-x-circle-fill'],
                    'Adipositas Gr. III'=> ['color'=>'danger',  'range'=>'≥ 40',      'icon'=>'bi-x-octagon-fill'],
                  ];
                  $bmiClassMap = [];
                  foreach ($bmiClasses as $bc) $bmiClassMap[$bc['cls']] = (int)$bc['n'];
                  $bmiTotN  = array_sum($bmiClassMap) ?: 1;
                  $bmiMaxN  = max(1, ...array_values($bmiClassMap ?: [1]));
                  foreach ($bmiClassMeta as $cls => $meta):
                    $n   = $bmiClassMap[$cls] ?? 0;
                    $pct = round($n / $bmiTotN * 100, 1);
                  ?>
                  <div class="mb-2">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                      <span class="small fw-semibold">
                        <i class="bi <?= $meta['icon'] ?> me-1 text-<?= $meta['color'] ?>"></i><?= e($cls) ?>
                        <span class="text-muted fw-normal" style="font-size:10px;"> <?= $meta['range'] ?></span>
                      </span>
                      <span class="small text-muted"><?= $n ?> <span style="font-size:10px;">(<?= $pct ?>%)</span></span>
                    </div>
                    <div class="progress" style="height:10px;border-radius:6px;">
                      <div class="progress-bar bg-<?= $meta['color'] ?>"
                           style="width:<?= $bmiMaxN > 0 ? round($n / $bmiMaxN * 100) : 0 ?>%;border-radius:6px;"></div>
                    </div>
                  </div>
                  <?php endforeach; ?>
                </div>

                <!-- Ø BMI nach Issue -->
                <div class="col-lg-7">
                  <div class="small fw-semibold text-muted mb-3">
                    <i class="bi bi-tags me-1"></i>Ø BMI nach Anfrage-Kategorie
                    <span class="fw-normal">(mind. 3 Anfragen mit Körperdaten)</span>
                  </div>
                  <?php if (empty($bmiByIssue)): ?>
                    <p class="text-muted small">Nicht genug Daten.</p>
                  <?php else:
                    $bmiMaxIssue = max(1, ...array_column($bmiByIssue, 'avg_bmi'));
                    foreach ($bmiByIssue as $bi):
                      $bv = (float)$bi['avg_bmi'];
                      $bc = $bv < 25 ? 'success' : ($bv < 30 ? 'warning' : 'danger');
                  ?>
                  <div class="mb-2">
                    <div class="d-flex justify-content-between align-items-center mb-1 flex-wrap gap-1">
                      <span class="small fw-semibold text-truncate" style="max-width:200px;" title="<?= e($bi['issue']) ?>"><?= e($bi['issue']) ?></span>
                      <span class="d-flex align-items-center gap-2 flex-shrink-0">
                        <span class="badge bg-<?= $bc ?>">BMI <?= $bv ?></span>
                        <span class="text-muted small"><?= $bi['avg_weight'] ?> kg · <?= $bi['avg_height'] ?> cm · n=<?= $bi['n'] ?></span>
                      </span>
                    </div>
                    <div class="progress" style="height:8px;border-radius:6px;">
                      <div class="progress-bar bg-<?= $bc ?>"
                           style="width:<?= round($bv / $bmiMaxIssue * 100) ?>%;border-radius:6px;"></div>
                    </div>
                  </div>
                  <?php endforeach; endif; ?>
                </div>
              </div><!-- /row -->

              <!-- Ø BMI nach medizinischem Themencluster -->
              <?php
              $validTopics = array_filter($topicsBmi, fn($t) => $t['avg_bmi'] !== null && $t['n'] >= 3);
              if (!empty($validTopics)):
                $bmiMaxTopic = max(1, ...array_map(fn($t) => $t['avg_bmi'], $validTopics));
              ?>
              <div class="border-top pt-3 mt-3">
                <div class="small fw-semibold text-muted mb-3">
                  <i class="bi bi-diagram-3 me-1"></i>Ø BMI nach medizinischem Themencluster
                  <span class="fw-normal">(mind. 3 Anfragen mit Körperdaten)</span>
                </div>
                <div class="row g-2">
                <?php foreach ($validTopics as $t):
                  $bv = (float)$t['avg_bmi'];
                  $bc = $bv < 25 ? 'success' : ($bv < 30 ? 'warning' : 'danger');
                ?>
                <div class="col-md-6">
                  <div class="d-flex align-items-center gap-2 mb-1">
                    <i class="bi <?= $t['icon'] ?> text-<?= $t['color'] ?> flex-shrink-0" style="font-size:.85rem;"></i>
                    <span class="small text-truncate flex-grow-1" title="<?= e($t['label']) ?>"><?= e($t['label']) ?></span>
                    <span class="badge bg-<?= $bc ?> flex-shrink-0">Ø <?= $bv ?></span>
                  </div>
                  <div class="progress mb-1" style="height:7px;border-radius:6px;">
                    <div class="progress-bar bg-<?= $bc ?>"
                         style="width:<?= round($bv / $bmiMaxTopic * 100) ?>%;border-radius:6px;"></div>
                  </div>
                </div>
                <?php endforeach; ?>
                </div>
                <p class="text-muted mb-0 mt-2" style="font-size:11px;">
                  <i class="bi bi-info-circle me-1"></i>
                  BMI-Farbkodierung:
                  <span class="text-success fw-semibold">grün &lt; 25 (Normalgewicht)</span> ·
                  <span class="text-warning fw-semibold">gelb 25–30 (Übergewicht)</span> ·
                  <span class="text-danger fw-semibold">rot ≥ 30 (Adipositas)</span>
                </p>
              </div>
              <?php endif; ?>

            <?php endif; ?>
            </div>
          </div>
        </div>

    </div><!-- /row -->
    <?php
    layoutEnd();
}

// ============================================================
// ANALYSE PDF-EXPORT
// ============================================================

function handleSsAnalyseExport(): void {
    $db    = getDb();
    $total = (int)$db->query("SELECT COUNT(*) FROM consultation WHERE question IS NOT NULL AND question != ''")->fetchColumn();

    $issues = $db->query("
        SELECT issue, COUNT(*) AS n
        FROM consultation
        WHERE issue IS NOT NULL AND issue NOT IN ('', 'Issue')
        GROUP BY issue ORDER BY n DESC
    ")->fetchAll();

    $topicDefs = [
        ['label' => 'Vorhofflimmern / Rhythmusstörungen',      'color' => '#dc3545',
         'kws'  => ['Vorhofflimmern', 'Vorhofflattern', 'Herzrhythmus', 'Herzrasen', 'Tachykardie', 'Bradykardie', 'Arrhythmie', 'Extrasystole']],
        ['label' => 'Herzschrittmacher / ICD / Defibrillator', 'color' => '#0d6efd',
         'kws'  => ['Schrittmacher', 'ICD', 'Defibrillator', 'CRT', 'Herzschrittmacher']],
        ['label' => 'KHK / Herzinfarkt / Stent / Bypass',      'color' => '#dc3545',
         'kws'  => ['Herzinfarkt', 'NSTEMI', 'STEMI', 'Stent', 'Bypass', 'KHK', 'Koronar', 'koronare', 'Angina']],
        ['label' => 'Herzklappen',                             'color' => '#0dcaf0',
         'kws'  => ['Aortenklappe', 'Mitralklappe', 'Klappenersatz', 'Aortenstenose', 'Herzklappe', 'Trikuspidal', 'TAVI']],
        ['label' => 'Herzinsuffizienz / Herzschwäche',         'color' => '#ffc107',
         'kws'  => ['Herzinsuffizienz', 'Herzschwäche', 'Ejektionsfraktion', 'Pumpschwäche', 'EF ', 'BNP', 'NT-proBNP']],
        ['label' => 'Bluthochdruck / Hypertonie',             'color' => '#ffc107',
         'kws'  => ['Bluthochdruck', 'Hypertonie', 'Hochdruck']],
        ['label' => 'Cholesterin / Lipide',                   'color' => '#6c757d',
         'kws'  => ['Cholesterin', 'LDL', 'HDL', 'Triglyzeride', 'Lipidsenker', 'Statin']],
        ['label' => 'Medikamente / Antikoagulation',           'color' => '#0d6efd',
         'kws'  => ['Marcumar', 'Xarelto', 'Eliquis', 'Aspirin', 'Betablocker', 'Blutverdünner', 'Antikoagulation', ' ASS ']],
        ['label' => 'Atemnot / Luftnot',                      'color' => '#0dcaf0',
         'kws'  => ['Atemnot', 'Luftnot', 'Dyspnoe', 'kurzatmig', 'atemlos']],
        ['label' => 'Sport & körperliche Aktivität',           'color' => '#198754',
         'kws'  => ['Sport', 'Laufen', 'Joggen', 'Fahrrad', 'Bewegung', 'Training', 'Fitness', 'Wandern', 'Schwimmen', 'Reha']],
        ['label' => 'Angst / Psyche / Stress',                'color' => '#ffc107',
         'kws'  => ['Angst', 'Panikattacke', 'psychisch', 'Stress', 'Depression', 'erschöpft', 'Erschöpfung', 'Burnout']],
        ['label' => 'Schwindel / Ohnmacht / Synkope',         'color' => '#6c757d',
         'kws'  => ['Schwindel', 'Ohnmacht', 'Synkope', 'schwindelig', 'schwindlig', 'Bewusstlosigkeit']],
    ];
    foreach ($topicDefs as &$t) { $t['count'] = ssClusterCount($db, $t['kws']); }
    unset($t);
    usort($topicDefs, fn($a, $b) => $b['count'] - $a['count']);

    $emotionDefs = [
        ['label' => 'Angst & Besorgnis',            'color' => '#ffc107',
         'kws'  => ['Angst', 'ängstlich', 'Bedenken', 'Sorge', 'besorgt', 'unsicher', 'Ängste', 'bange']],
        ['label' => 'Verzweiflung / Hilflosigkeit', 'color' => '#dc3545',
         'kws'  => ['verzweifelt', 'hilflos', 'unerträglich', 'leiden', 'leide', 'nicht mehr weiter']],
        ['label' => 'Dringlichkeit / Notfall',      'color' => '#dc3545',
         'kws'  => ['dringend', 'sofort', 'unbedingt', 'eilig', 'Notfall']],
        ['label' => 'Schmerzen & starke Beschwerden','color' => '#dc3545',
         'kws'  => ['Schmerzen', 'Schmerz', 'schmerzhaft', 'brennt', 'drückt', 'starke Schmerzen']],
        ['label' => 'Hoffnung & Dankbarkeit',        'color' => '#198754',
         'kws'  => ['hoffe', 'Hoffnung', 'dankbar', 'Dankeschön', 'herzlichen Dank', 'vielen Dank', 'danke für']],
        ['label' => 'Unsicherheit / Verwirrung',    'color' => '#6c757d',
         'kws'  => ['verstehe nicht', 'unklar', 'weiß nicht', 'bin unsicher', 'keine Ahnung', 'nicht sicher']],
    ];
    foreach ($emotionDefs as &$e) { $e['count'] = ssClusterCount($db, $e['kws']); }
    unset($e);

    $ageRows = $db->query("
        SELECT
          CASE
            WHEN YEAR(NOW()) - YEAR(birthdate) < 40 THEN 'unter 40'
            WHEN YEAR(NOW()) - YEAR(birthdate) < 50 THEN '40–49'
            WHEN YEAR(NOW()) - YEAR(birthdate) < 60 THEN '50–59'
            WHEN YEAR(NOW()) - YEAR(birthdate) < 70 THEN '60–69'
            WHEN YEAR(NOW()) - YEAR(birthdate) < 80 THEN '70–79'
            ELSE '80 und älter'
          END AS bracket,
          COUNT(*) AS n
        FROM consultation
        WHERE birthdate IS NOT NULL AND YEAR(birthdate) BETWEEN 1920 AND 2015
        GROUP BY bracket
        ORDER BY MIN(YEAR(NOW()) - YEAR(birthdate))
    ")->fetchAll();

    $seasonDefs = [
        ['label' => 'Weihnachten / Advent / Silvester', 'color' => '#0dcaf0',
         'kws'  => ['Weihnachten', 'Weihnacht', 'Heiligabend', 'Advent', 'Silvester', 'Neujahr', 'Jahreswechsel']],
        ['label' => 'Ostern / Frühling / Frühjahr',     'color' => '#198754',
         'kws'  => ['Ostern', 'Osterfest', 'Frühling', 'Frühjahr']],
        ['label' => 'Sommer / Hitze / Urlaub / Reise', 'color' => '#ffc107',
         'kws'  => ['Sommer', 'sommerlich', 'Hitze', 'heiß', 'Hitzewelle', 'Urlaub', 'Reise', 'Flugreise']],
        ['label' => 'Winter / Kälte / Frost',           'color' => '#0d6efd',
         'kws'  => ['Winter', 'winterlich', 'Kälte', 'Frost', 'Schnee', 'eisig']],
        ['label' => 'Herbst',                           'color' => '#6c757d',
         'kws'  => ['Herbst', 'herbstlich']],
    ];
    foreach ($seasonDefs as &$s) { $s['count'] = ssClusterCount($db, $s['kws']); }
    unset($s);

    $mRow = $db->query("
        SELECT
          SUM(question LIKE '%Januar%') AS jan, SUM(question LIKE '%Februar%')   AS feb,
          SUM(question LIKE '%März%')   AS mar, SUM(question LIKE '%April%')     AS apr,
          SUM(question LIKE '%Mai%')    AS mai, SUM(question LIKE '%Juni%')      AS jun,
          SUM(question LIKE '%Juli%')   AS jul, SUM(question LIKE '%August%')    AS aug,
          SUM(question LIKE '%September%') AS sep, SUM(question LIKE '%Oktober%') AS okt,
          SUM(question LIKE '%November%')  AS nov, SUM(question LIKE '%Dezember%') AS dez
        FROM consultation WHERE question IS NOT NULL AND question != ''
    ")->fetch();
    $months = [
        'Januar'  => (int)$mRow['jan'], 'Februar'  => (int)$mRow['feb'], 'März'   => (int)$mRow['mar'],
        'April'   => (int)$mRow['apr'], 'Mai'      => (int)$mRow['mai'], 'Juni'   => (int)$mRow['jun'],
        'Juli'    => (int)$mRow['jul'], 'August'   => (int)$mRow['aug'], 'Sept.'  => (int)$mRow['sep'],
        'Oktober' => (int)$mRow['okt'], 'November' => (int)$mRow['nov'], 'Dez.'   => (int)$mRow['dez'],
    ];

    renderSsAnalysePdf([
        'total'   => $total,
        'issues'  => $issues,
        'topics'  => $topicDefs,
        'emotion' => $emotionDefs,
        'ages'    => $ageRows,
        'seasons' => $seasonDefs,
        'months'  => $months,
        'date'    => date('d. F Y'),
    ]);
}

function renderSsAnalysePdf(array $d): void {
    $total   = $d['total'];
    $issues  = $d['issues'];
    $topics  = $d['topics'];
    $emotion = $d['emotion'];
    $ages    = $d['ages'];
    $seasons = $d['seasons'];
    $months  = $d['months'];
    $date    = $d['date'];

    $maxIssue  = max(1, ...array_column($issues, 'n'));
    $maxTopic  = max(1, ...array_column($topics, 'count'));
    $maxEmo    = max(1, ...array_column($emotion, 'count'));
    $maxAge    = empty($ages) ? 1 : max(1, ...array_column($ages, 'n'));
    $maxMonth  = max(1, ...array_values($months));
    $maxSeason = max(1, ...array_column($seasons, 'count'));

    $angstn = 0;
    foreach ($emotion as $em) {
        if (str_contains($em['label'], 'Angst')) { $angstn = $em['count']; break; }
    }
    $angstPct = $total > 0 ? round($angstn / $total * 100) : 0;
    $topIssue = $issues[0] ?? null;

    $bar = function(string $label, int $count, int $maxVal, int $tot, string $hexColor): string {
        $pct      = $maxVal > 0 ? round($count / $maxVal * 100, 1) : 0;
        $sharePct = $tot    > 0 ? round($count / $tot    * 100, 1) : 0;
        return '<div class="pdf-bar-row">'
            . '<div class="pdf-bar-label">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</div>'
            . '<div class="pdf-bar-wrap">'
            . '<div class="pdf-bar-fill" style="width:' . $pct . '%;background:' . $hexColor . ';"></div>'
            . '</div>'
            . '<div class="pdf-bar-val">' . number_format($count, 0, ',', '.') . ' <span class="pdf-pct">(' . $sharePct . '%)</span></div>'
            . '</div>';
    };

    header('Content-Type: text/html; charset=utf-8');
    ?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>DHS Online-Sprechstunde — Analyse <?= e($date) ?></title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
html{font-size:10pt}
body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Helvetica,Arial,sans-serif;color:#1a1a2e;background:#f0f2f5;padding:20px}
.pdf-page{max-width:900px;margin:0 auto;background:#fff;border-radius:6px;box-shadow:0 4px 24px rgba(0,0,0,.12);overflow:hidden}
/* toolbar */
.pdf-toolbar{background:#1a1a2e;color:#fff;padding:12px 32px;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
.pdf-toolbar span{font-size:12px;opacity:.7}
.pdf-btn{display:inline-flex;align-items:center;gap:8px;padding:8px 20px;background:#c8102e;color:#fff;border:none;border-radius:6px;font-size:13px;font-weight:600;cursor:pointer;text-decoration:none;letter-spacing:.3px}
.pdf-btn:hover{background:#a00c25;color:#fff}
.pdf-btn-outline{background:transparent;border:1px solid rgba(255,255,255,.35);padding:7px 16px;font-size:12px;font-weight:500}
.pdf-btn-outline:hover{background:rgba(255,255,255,.1)}
/* cover */
.pdf-cover{background:linear-gradient(135deg,#c8102e 0%,#8c0b21 55%,#1a1a2e 100%);color:#fff;padding:52px 48px 44px;position:relative;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.pdf-cover-org{font-size:11px;letter-spacing:2px;text-transform:uppercase;opacity:.75;margin-bottom:18px;font-weight:500}
.pdf-cover-title{font-size:28px;font-weight:700;line-height:1.25;margin-bottom:6px;letter-spacing:-.3px}
.pdf-cover-subtitle{font-size:14px;opacity:.8;margin-bottom:36px}
.pdf-cover-kpis{display:flex;gap:32px;flex-wrap:wrap;border-top:1px solid rgba(255,255,255,.2);padding-top:24px}
.pdf-kpi{min-width:110px}
.pdf-kpi-val{font-size:30px;font-weight:800;line-height:1;letter-spacing:-1px}
.pdf-kpi-lbl{font-size:10px;opacity:.7;text-transform:uppercase;letter-spacing:.8px;margin-top:4px}
.pdf-cover-meta{position:absolute;top:48px;right:48px;text-align:right;font-size:11px;opacity:.6;line-height:1.6}
/* content */
.pdf-content{padding:40px 48px}
.pdf-section{margin-bottom:36px;page-break-inside:avoid}
.pdf-section-header{display:flex;align-items:center;gap:10px;border-bottom:2px solid #c8102e;padding-bottom:8px;margin-bottom:18px;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.pdf-section-num{background:#c8102e;color:#fff;font-size:10px;font-weight:700;width:22px;height:22px;border-radius:50%;display:flex;align-items:center;justify-content:center;flex-shrink:0;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.pdf-section-title{font-size:14px;font-weight:700;color:#1a1a2e}
.pdf-section-sub{font-size:10px;color:#6b7280;margin-left:auto}
/* two-col */
.pdf-cols{display:flex;gap:32px}
.pdf-col{flex:1;min-width:0}
/* bar rows */
.pdf-bar-row{display:flex;align-items:center;gap:8px;margin-bottom:8px}
.pdf-bar-label{width:210px;font-size:9.5px;color:#374151;flex-shrink:0;line-height:1.3}
.pdf-bar-wrap{flex:1;height:9px;background:#f0f2f5;border-radius:5px;overflow:hidden}
.pdf-bar-fill{height:100%;border-radius:5px;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.pdf-bar-val{width:90px;font-size:9px;color:#6b7280;text-align:right;flex-shrink:0}
.pdf-pct{font-size:8.5px}
/* trophy */
.pdf-trophy{background:#fef9f0;border:1px solid #fed7aa;border-radius:8px;padding:14px 16px;text-align:center;margin-left:24px;width:160px;flex-shrink:0}
.pdf-trophy-title{font-size:11px;font-weight:700;color:#c8102e;margin-bottom:4px}
.pdf-trophy-issue{font-size:10px;font-weight:600;color:#1a1a2e;background:#fdecd4;border-radius:4px;padding:3px 6px;display:inline-block;margin-bottom:6px}
.pdf-trophy-n{font-size:20px;font-weight:800;color:#1a1a2e;line-height:1}
.pdf-trophy-sub{font-size:9px;color:#6b7280;margin-top:2px}
/* emotion */
.pdf-emo-row{display:flex;align-items:center;gap:8px;margin-bottom:9px}
.pdf-emo-label{width:185px;font-size:9.5px;color:#374151;flex-shrink:0}
.pdf-emo-bar-wrap{flex:1;height:10px;background:#f0f2f5;border-radius:5px;overflow:hidden}
.pdf-emo-bar-fill{height:100%;border-radius:5px;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.pdf-emo-pct{width:44px;font-size:9px;color:#fff;font-weight:700;border-radius:10px;text-align:center;padding:1px 4px;flex-shrink:0;-webkit-print-color-adjust:exact;print-color-adjust:exact}
/* age table */
.pdf-age-table{width:100%;border-collapse:collapse;font-size:9.5px}
.pdf-age-table th{background:#f0f2f5;font-weight:600;padding:6px 8px;text-align:left;border-bottom:2px solid #e5e7eb;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.pdf-age-table td{padding:5px 8px;border-bottom:1px solid #f3f4f6;vertical-align:middle}
.pdf-age-bar-cell{width:220px}
.pdf-age-bar-bg{height:8px;background:#f0f2f5;border-radius:4px;overflow:hidden}
.pdf-age-bar-fg{height:100%;border-radius:4px;-webkit-print-color-adjust:exact;print-color-adjust:exact}
/* season */
.pdf-season-grid{display:flex;flex-wrap:wrap;gap:10px}
.pdf-season-item{flex:1 1 calc(50% - 5px);min-width:160px;border:1px solid #e5e7eb;border-radius:6px;padding:10px 12px;display:flex;align-items:center;gap:10px}
.pdf-season-icon{font-size:16px;flex-shrink:0}
.pdf-season-body{flex:1;min-width:0}
.pdf-season-name{font-size:9.5px;font-weight:600;color:#1a1a2e;margin-bottom:4px}
.pdf-season-bar-bg{height:5px;background:#f0f2f5;border-radius:3px;overflow:hidden}
.pdf-season-bar-fg{height:100%;border-radius:3px;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.pdf-season-count{font-size:11px;font-weight:700;color:#1a1a2e;flex-shrink:0}
/* month */
.pdf-month-grid{display:flex;gap:6px;flex-wrap:wrap}
.pdf-month-cell{flex:1 1 calc(8.33% - 6px);min-width:52px;text-align:center;border:1px solid #e5e7eb;border-radius:5px;padding:7px 4px 5px;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.pdf-month-n{font-size:12px;font-weight:700;line-height:1.1}
.pdf-month-lbl{font-size:8px;color:#6b7280;margin-top:2px}
/* footer */
.pdf-footer{border-top:1px solid #e5e7eb;margin-top:36px;padding-top:16px;font-size:8.5px;color:#9ca3af;display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap}
.pdf-footer strong{color:#6b7280}
.pdf-callout{background:#fef3f2;border-left:3px solid #c8102e;border-radius:0 6px 6px 0;padding:10px 14px;font-size:9px;color:#6b7280;margin-top:14px;-webkit-print-color-adjust:exact;print-color-adjust:exact}
/* print */
@page{size:A4;margin:0}
@media print{
  body{background:#fff!important;padding:0!important}
  .pdf-page{border-radius:0;box-shadow:none;max-width:100%}
  .pdf-toolbar{display:none!important}
  .pdf-section{page-break-inside:avoid}
  .pdf-cover{page-break-after:always}
  .pdf-content{padding:28px 36px}
}
</style>
</head>
<body>
<div class="pdf-page">

<!-- Toolbar -->
<div class="pdf-toolbar">
    <span><i class="bi bi-file-earmark-pdf" style="margin-right:6px;"></i>PDF-Vorschau — im Browser drucken oder als PDF speichern</span>
    <div style="display:flex;gap:8px;">
        <a href="sprechstunde.php?action=analyse" class="pdf-btn pdf-btn-outline">
            <i class="bi bi-arrow-left"></i> Zurück
        </a>
        <button onclick="window.print()" class="pdf-btn">
            <i class="bi bi-printer"></i> Drucken / Als PDF speichern
        </button>
    </div>
</div>

<!-- Cover -->
<div class="pdf-cover">
    <div class="pdf-cover-meta">
        Stand: <?= e($date) ?><br>
        Vertraulich &mdash; Intern
    </div>
    <div class="pdf-cover-org">Deutsche Herzstiftung e.V.</div>
    <div class="pdf-cover-title">Online-Sprechstunde</div>
    <div class="pdf-cover-subtitle">Analyse der Beratungsanfragen</div>
    <div class="pdf-cover-kpis">
        <div class="pdf-kpi">
            <div class="pdf-kpi-val"><?= number_format($total, 0, ',', '.') ?></div>
            <div class="pdf-kpi-lbl">Anfragen analysiert</div>
        </div>
        <div class="pdf-kpi">
            <div class="pdf-kpi-val"><?= count($issues) ?></div>
            <div class="pdf-kpi-lbl">Issue-Kategorien</div>
        </div>
        <div class="pdf-kpi">
            <div class="pdf-kpi-val"><?= $angstPct ?>%</div>
            <div class="pdf-kpi-lbl">mit Angst / Sorge</div>
        </div>
        <?php if ($topIssue): ?>
        <div class="pdf-kpi">
            <div class="pdf-kpi-val" style="font-size:16px;padding-top:5px;"><?= e($topIssue['issue']) ?></div>
            <div class="pdf-kpi-lbl">häufigstes Thema</div>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- Content -->
<div class="pdf-content">

    <!-- 1. Themenverteilung -->
    <div class="pdf-section">
        <div class="pdf-section-header">
            <div class="pdf-section-num">1</div>
            <div class="pdf-section-title">Themenverteilung nach Issue</div>
            <div class="pdf-section-sub">Selbst-Kategorisierung der Patienten beim Absenden der Anfrage</div>
        </div>
        <div style="display:flex;align-items:flex-start;">
            <div style="flex:1;">
            <?php foreach ($issues as $iss): ?>
                <?= $bar($iss['issue'], (int)$iss['n'], $maxIssue, $total, '#0d6efd') ?>
            <?php endforeach; ?>
            </div>
            <?php if ($topIssue): ?>
            <div class="pdf-trophy">
                <div style="font-size:22px;margin-bottom:6px;">&#127942;</div>
                <div class="pdf-trophy-title">Häufigstes Thema</div>
                <div class="pdf-trophy-issue"><?= e($topIssue['issue']) ?></div>
                <div class="pdf-trophy-n"><?= number_format((int)$topIssue['n'], 0, ',', '.') ?></div>
                <div class="pdf-trophy-sub">Anfragen (<?= round($topIssue['n'] / $total * 100, 1) ?>%)</div>
                <?php if (isset($issues[1])): ?>
                <div style="border-top:1px solid #fed7aa;margin-top:10px;padding-top:8px;">
                    <div style="font-size:9px;color:#6b7280;margin-bottom:3px;">Platz 2</div>
                    <div style="font-size:10px;font-weight:600;"><?= e($issues[1]['issue']) ?></div>
                    <div style="font-size:9px;color:#6b7280;"><?= number_format((int)$issues[1]['n'], 0, ',', '.') ?> Anfragen</div>
                </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- 2. Medizinische Themen -->
    <div class="pdf-section">
        <div class="pdf-section-header">
            <div class="pdf-section-num">2</div>
            <div class="pdf-section-title">Häufig besprochene medizinische Themen</div>
            <div class="pdf-section-sub">Keyword-Analyse im Fragetext &mdash; Mehrfachnennungen möglich</div>
        </div>
        <div class="pdf-cols">
            <div class="pdf-col">
                <?php foreach (array_slice($topics, 0, 6) as $t): ?>
                    <?= $bar($t['label'], $t['count'], $maxTopic, $total, $t['color']) ?>
                <?php endforeach; ?>
            </div>
            <div class="pdf-col">
                <?php foreach (array_slice($topics, 6) as $t): ?>
                    <?= $bar($t['label'], $t['count'], $maxTopic, $total, $t['color']) ?>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <!-- 3. Emotionale Indikatoren -->
    <div class="pdf-section">
        <div class="pdf-section-header">
            <div class="pdf-section-num">3</div>
            <div class="pdf-section-title">Emotionale Indikatoren</div>
            <div class="pdf-section-sub">Wie Patienten ihre Situation beschreiben</div>
        </div>
        <?php foreach ($emotion as $em):
            $pct      = $maxEmo > 0 ? round($em['count'] / $maxEmo * 100, 1) : 0;
            $sharePct = $total  > 0 ? round($em['count'] / $total  * 100, 1) : 0;
        ?>
        <div class="pdf-emo-row">
            <div class="pdf-emo-label"><?= htmlspecialchars($em['label'], ENT_QUOTES, 'UTF-8') ?></div>
            <div class="pdf-emo-bar-wrap">
                <div class="pdf-emo-bar-fill" style="width:<?= $pct ?>%;background:<?= $em['color'] ?>;"></div>
            </div>
            <div class="pdf-emo-pct" style="background:<?= $em['color'] ?>;"><?= $sharePct ?>%</div>
        </div>
        <?php endforeach; ?>
        <div class="pdf-callout">
            Eine Anfrage kann mehrere emotionale Indikatoren enthalten. Prozentwerte beziehen sich auf den Anteil aller analysierten Anfragen.
        </div>
    </div>

    <!-- 4. Altersverteilung -->
    <div class="pdf-section">
        <div class="pdf-section-header">
            <div class="pdf-section-num">4</div>
            <div class="pdf-section-title">Altersverteilung der Anfragenden</div>
            <div class="pdf-section-sub">Errechnet aus dem Geburtsdatum</div>
        </div>
        <?php if (empty($ages)): ?>
        <p style="font-size:9.5px;color:#6b7280;">Keine Geburtsdaten verfügbar.</p>
        <?php else:
            $agePalette = ['#6c757d','#0d6efd','#0dcaf0','#198754','#ffc107','#dc3545'];
        ?>
        <table class="pdf-age-table">
            <thead>
                <tr>
                    <th>Altersgruppe</th>
                    <th class="pdf-age-bar-cell">Verteilung</th>
                    <th style="text-align:right;">Anzahl</th>
                    <th style="text-align:right;">Anteil</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($ages as $i => $ar):
                $col   = $agePalette[$i % count($agePalette)];
                $pct   = $maxAge > 0 ? round($ar['n'] / $maxAge * 100, 1) : 0;
                $share = $total  > 0 ? round($ar['n'] / $total  * 100, 1) : 0;
            ?>
            <tr>
                <td style="font-weight:600;"><?= htmlspecialchars($ar['bracket'], ENT_QUOTES, 'UTF-8') ?></td>
                <td class="pdf-age-bar-cell">
                    <div class="pdf-age-bar-bg">
                        <div class="pdf-age-bar-fg" style="width:<?= $pct ?>%;background:<?= $col ?>;"></div>
                    </div>
                </td>
                <td style="text-align:right;"><?= number_format((int)$ar['n'], 0, ',', '.') ?></td>
                <td style="text-align:right;"><?= $share ?>%</td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>

    <!-- 5. Saisonale Referenzen -->
    <div class="pdf-section">
        <div class="pdf-section-header">
            <div class="pdf-section-num">5</div>
            <div class="pdf-section-title">Zeitliche &amp; saisonale Referenzen</div>
            <div class="pdf-section-sub">Nennungen im Fragetext &mdash; wann Patienten Beschwerden verorten</div>
        </div>
        <div class="pdf-season-grid">
        <?php foreach ($seasons as $s):
            $pct = $maxSeason > 0 ? round($s['count'] / $maxSeason * 100) : 0;
        ?>
        <div class="pdf-season-item">
            <div class="pdf-season-icon" style="color:<?= $s['color'] ?>;-webkit-print-color-adjust:exact;print-color-adjust:exact;">
                <i class="bi bi-calendar3"></i>
            </div>
            <div class="pdf-season-body">
                <div class="pdf-season-name"><?= htmlspecialchars($s['label'], ENT_QUOTES, 'UTF-8') ?></div>
                <div class="pdf-season-bar-bg">
                    <div class="pdf-season-bar-fg" style="width:<?= $pct ?>%;background:<?= $s['color'] ?>;"></div>
                </div>
            </div>
            <div class="pdf-season-count"><?= $s['count'] ?></div>
        </div>
        <?php endforeach; ?>
        </div>
    </div>

    <!-- 6. Monatsnennungen -->
    <div class="pdf-section">
        <div class="pdf-section-header">
            <div class="pdf-section-num">6</div>
            <div class="pdf-section-title">Monatsnennungen im Fragetext</div>
            <div class="pdf-section-sub">In welchem Monat verorten Patienten ihre Beschwerden?</div>
        </div>
        <?php
        $mColorMap = [
            'Januar' =>'#cfe2ff','Februar'=>'#cfe2ff','März'  =>'#d1e7dd',
            'April'  =>'#d1e7dd','Mai'    =>'#d1e7dd','Juni'  =>'#fff3cd',
            'Juli'   =>'#fff3cd','August' =>'#fff3cd','Sept.' =>'#e2e3e5',
            'Oktober'=>'#e2e3e5','November'=>'#e2e3e5','Dez.' =>'#cfe2ff',
        ];
        ?>
        <div class="pdf-month-grid">
        <?php foreach ($months as $mon => $cnt):
            $intensity = $maxMonth > 0 ? $cnt / $maxMonth : 0;
            $base      = $mColorMap[$mon] ?? '#e2e3e5';
            $opacity   = round(0.35 + $intensity * 0.65, 2);
        ?>
        <div class="pdf-month-cell" style="background:<?= $base ?>;opacity:<?= $opacity ?>;">
            <div class="pdf-month-n"><?= $cnt ?></div>
            <div class="pdf-month-lbl"><?= e($mon) ?></div>
        </div>
        <?php endforeach; ?>
        </div>
        <div class="pdf-callout">
            Alle Anfragen wurden als Bulk-Import erfasst (Datum: 26.01.2026). Die Monatsnennungen zeigen,
            wann Patienten ihre Beschwerden zeitlich einordnen &mdash; nicht wann sie die Anfrage stellten.
        </div>
    </div>

    <!-- Footer -->
    <div class="pdf-footer">
        <div>
            <strong>Deutsche Herzstiftung e.V.</strong> &mdash; Online-Sprechstunde<br>
            Erstellt am <?= e($date) ?> &nbsp;&middot;&nbsp; Datenbasis: <?= number_format($total, 0, ',', '.') ?> Anfragen<br>
            Vertraulich &mdash; ausschließlich zur internen Verwendung
        </div>
        <div style="text-align:right;">
            Keyword-basierte Textanalyse<br>
            DHS Admin-Backend
        </div>
    </div>

</div><!-- /pdf-content -->
</div><!-- /pdf-page -->
</body>
</html>
    <?php
}
