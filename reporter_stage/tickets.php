<?php
ob_start();
/**
 * Ticket-System
 * Anfragen werden manuell über eine Maske erfasst (Absender-E-Mail, optional Mitgliedsnummer,
 * Anfragetext), an ein Mitglied geknüpft und über das info@herzstiftung.de-Postfach beantwortet
 * — inklusive Datei-Anhängen und Standard-Antworten (Vorlagen).
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/upload_security.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/layout.php';

requireModule('tickets');
// Versionierter Flag-Name: bei neuen/geänderten Tabellen (z.B. ticket_attachment) hochzählen,
// damit ticketsEnsureTables() in bereits laufenden Sessions erneut ausgeführt wird.
if (empty($_SESSION['tickets_tables_ensured_v2'])) {
    ticketsEnsureTables();
    $_SESSION['tickets_tables_ensured_v2'] = true;
}

$action = $_GET['action'] ?? 'list';

switch ($action) {
    case 'create':           handleTicketCreate();     break;
    case 'view':             handleTicketView();       break;
    case 'set_status':       handleTicketSetStatus();  break;
    case 'assign':           handleTicketAssign();     break;
    case 'unassign':         handleTicketUnassign();   break;
    case 'member_search':    handleTicketMemberSearch(); break;
    case 'save_draft':       handleTicketSaveDraft();  break;
    case 'reply':            handleTicketReply();      break;
    case 'download':         handleTicketDownload();   break;
    case 'templates':        handleTemplateList();      break;
    case 'template_save':    handleTemplateSave();      break;
    case 'template_delete':  handleTemplateDelete();    break;
    default:                 handleTicketList();
}

// ============================================================
// DB SETUP
// ============================================================

function ticketsAddCol(PDO $db, string $table, string $col, string $def): void {
    $rows = $db->query("SHOW COLUMNS FROM `$table` LIKE '$col'")->fetchAll();
    if (empty($rows)) {
        $db->exec("ALTER TABLE `$table` ADD COLUMN `$col` $def");
    }
}

function ticketsEnsureTables(): void {
    $db = getDb();

    $db->exec("CREATE TABLE IF NOT EXISTS ticket (
        id             INT AUTO_INCREMENT PRIMARY KEY,
        message_id     VARCHAR(255),
        imap_uid       INT,
        from_email     VARCHAR(255),
        from_name      VARCHAR(255),
        subject        VARCHAR(500),
        body_text      LONGTEXT,
        status         VARCHAR(50) NOT NULL DEFAULT 'new',
        member_uid     INT,
        member_name    VARCHAR(255),
        member_email   VARCHAR(255),
        assigned_admin VARCHAR(100),
        received_at    DATETIME,
        created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_message_id (message_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    ticketsAddCol($db, 'ticket', 'member_uid',     'INT');
    ticketsAddCol($db, 'ticket', 'member_name',    'VARCHAR(255)');
    ticketsAddCol($db, 'ticket', 'member_email',   'VARCHAR(255)');
    ticketsAddCol($db, 'ticket', 'assigned_admin', 'VARCHAR(100)');

    $db->exec("CREATE TABLE IF NOT EXISTS ticket_reply (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        ticket_id   INT NOT NULL,
        direction   VARCHAR(10) NOT NULL DEFAULT 'out',
        message_id  VARCHAR(255),
        subject     VARCHAR(500),
        body_html   LONGTEXT,
        body_text   LONGTEXT,
        from_email  VARCHAR(255),
        to_email    VARCHAR(255),
        is_draft    TINYINT NOT NULL DEFAULT 0,
        sent_at     DATETIME,
        created_by  VARCHAR(100),
        created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_ticket (ticket_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS ticket_attachment (
        id         INT AUTO_INCREMENT PRIMARY KEY,
        reply_id   INT NOT NULL,
        ticket_id  INT NOT NULL,
        filename   VARCHAR(255),
        filepath   VARCHAR(512),
        filesize   BIGINT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        KEY idx_reply (reply_id),
        KEY idx_ticket (ticket_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS ticket_template (
        id         INT AUTO_INCREMENT PRIMARY KEY,
        name       VARCHAR(150) NOT NULL,
        subject    VARCHAR(500),
        body_html  LONGTEXT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS ticket_history (
        id            INT AUTO_INCREMENT PRIMARY KEY,
        ticket_id     INT NOT NULL,
        event_type    VARCHAR(50),
        description   TEXT,
        employee_name VARCHAR(255),
        created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        KEY idx_ticket (ticket_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

// ============================================================
// HANDLERS
// ============================================================

function handleTicketList(): void {
    $db  = getDb();
    $tab = $_GET['tab'] ?? '';

    $where  = '';
    $params = [];
    if ($tab && in_array($tab, ['new', 'in_progress', 'answered', 'closed'], true)) {
        $where             = 'WHERE status = :status';
        $params[':status'] = $tab;
    }

    $counts = [];
    foreach (['new', 'in_progress', 'answered', 'closed'] as $s) {
        $counts[$s] = (int)$db->query("SELECT COUNT(*) FROM ticket WHERE status = " . $db->quote($s))->fetchColumn();
    }

    $stmt = $db->prepare("
        SELECT id, subject, from_name, from_email, status, member_uid, member_name, received_at, updated_at
        FROM ticket
        $where
        ORDER BY received_at DESC
        LIMIT 200
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    renderTicketList($rows, $counts, $tab);
}

function handleTicketCreate(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        renderTicketCreate();
        return;
    }

    if (!verifyCsrf()) { http_response_code(403); exit('CSRF'); }

    $fromEmail    = trim($_POST['from_email'] ?? '');
    $memberNumber = trim($_POST['member_number'] ?? '');
    $subject      = trim($_POST['subject'] ?? '') ?: '(kein Betreff)';
    $bodyText     = trim($_POST['body_text'] ?? '');
    $empName      = $_SESSION['admin_user'] ?? 'Admin';

    if (!filter_var($fromEmail, FILTER_VALIDATE_EMAIL) || $bodyText === '') {
        setFlash('danger', 'Bitte eine gültige E-Mail-Adresse und den Anfragetext angeben.');
        header('Location: tickets.php?action=create');
        exit;
    }

    $member = ticketsFindMember($fromEmail, $memberNumber);

    $db = getDb();
    $db->prepare("
        INSERT INTO ticket (from_email, from_name, subject, body_text, status, member_uid, member_name, member_email, assigned_admin, received_at, created_at)
        VALUES (:femail,:fname,:subj,:body,'new',:muid,:mname,:memail,:admin,NOW(),NOW())
    ")->execute([
        ':femail' => $fromEmail,
        ':fname'  => $member['name'] ?? '',
        ':subj'   => $subject,
        ':body'   => $bodyText,
        ':muid'   => $member['uid'] ?? null,
        ':mname'  => $member['name'] ?? null,
        ':memail' => $member['email'] ?? null,
        ':admin'  => $empName,
    ]);
    $id = (int)$db->lastInsertId();

    ticketsLogHistory($id, 'received', "Anfrage manuell erfasst von $empName", $empName);
    if ($member) {
        ticketsLogHistory($id, 'assigned', "Automatisch zugeordnet zu Mitglied „{$member['name']}“", $empName);
    }

    setFlash('success', 'Ticket wurde angelegt.');
    header("Location: tickets.php?action=view&id=$id");
    exit;
}

/** Sucht ein Mitglied zuerst über die Mitgliedsnummer (user.id), sonst über die E-Mail-Adresse. */
function ticketsFindMember(string $email, string $memberNumber): ?array {
    $db = getDb();

    if ($memberNumber !== '') {
        $stmt = $db->prepare("SELECT uid, firstname, lastname, email FROM user WHERE id = :id ORDER BY (email = :email) DESC LIMIT 1");
        $stmt->execute([':id' => $memberNumber, ':email' => $email]);
        if ($row = $stmt->fetch()) {
            return ['uid' => (int)$row['uid'], 'name' => trim($row['firstname'] . ' ' . $row['lastname']), 'email' => $row['email']];
        }
    }

    if ($email !== '') {
        $stmt = $db->prepare("SELECT uid, firstname, lastname, email FROM user WHERE email = :email LIMIT 1");
        $stmt->execute([':email' => $email]);
        if ($row = $stmt->fetch()) {
            return ['uid' => (int)$row['uid'], 'name' => trim($row['firstname'] . ' ' . $row['lastname']), 'email' => $row['email']];
        }
    }

    return null;
}

function handleTicketView(): void {
    $id = (int)($_GET['id'] ?? 0);
    if (!$id) { header('Location: tickets.php'); exit; }

    $db     = getDb();
    $stmt   = $db->prepare("SELECT * FROM ticket WHERE id = :id");
    $stmt->execute([':id' => $id]);
    $ticket = $stmt->fetch();

    if (!$ticket) { setFlash('danger', 'Ticket nicht gefunden.'); header('Location: tickets.php'); exit; }

    $threadStmt = $db->prepare("SELECT * FROM ticket_reply WHERE ticket_id = :id AND is_draft = 0 ORDER BY COALESCE(sent_at, created_at) ASC");
    $threadStmt->execute([':id' => $id]);
    $thread = $threadStmt->fetchAll();

    $attachStmt = $db->prepare("SELECT * FROM ticket_attachment WHERE ticket_id = :id ORDER BY id ASC");
    $attachStmt->execute([':id' => $id]);
    $attachmentsByReply = [];
    foreach ($attachStmt->fetchAll() as $att) {
        $attachmentsByReply[(int)$att['reply_id']][] = $att;
    }

    $draftStmt = $db->prepare("SELECT * FROM ticket_reply WHERE ticket_id = :id AND is_draft = 1 LIMIT 1");
    $draftStmt->execute([':id' => $id]);
    $draft = $draftStmt->fetch() ?: null;

    $histStmt = $db->prepare("SELECT * FROM ticket_history WHERE ticket_id = :id ORDER BY created_at DESC");
    $histStmt->execute([':id' => $id]);
    $history = $histStmt->fetchAll();

    $templates = $db->query("SELECT id, name, subject, body_html FROM ticket_template ORDER BY name ASC")->fetchAll();

    // Vorherige Tickets desselben Mitglieds
    $previousTickets = [];
    if (!empty($ticket['member_uid'])) {
        $prevStmt = $db->prepare("SELECT id, subject, status, received_at FROM ticket WHERE member_uid = :uid AND id != :tid ORDER BY received_at DESC LIMIT 10");
        $prevStmt->execute([':uid' => $ticket['member_uid'], ':tid' => $id]);
        $previousTickets = $prevStmt->fetchAll();
    }

    renderTicketView(compact('ticket', 'thread', 'attachmentsByReply', 'draft', 'history', 'templates', 'previousTickets'));
}

function handleTicketSetStatus(): void {
    if (!verifyCsrf()) { http_response_code(403); exit('CSRF'); }

    $id     = (int)($_POST['id'] ?? 0);
    $status = $_POST['status'] ?? '';

    if (!$id || !in_array($status, ['new', 'in_progress', 'answered', 'closed'], true)) {
        header("Location: tickets.php?action=view&id=$id");
        exit;
    }

    $empName = $_SESSION['admin_user'] ?? 'Admin';
    getDb()->prepare("UPDATE ticket SET status = :status, updated_at = NOW() WHERE id = :id")
           ->execute([':status' => $status, ':id' => $id]);
    ticketsLogHistory($id, 'status_changed', "Status geändert auf „" . ticketsStatusLabel($status) . "“ von $empName", $empName);

    setFlash('success', 'Status wurde aktualisiert.');
    header("Location: tickets.php?action=view&id=$id");
    exit;
}

function handleTicketMemberSearch(): void {
    header('Content-Type: application/json');
    requireLogin();
    $q = trim($_GET['q'] ?? '');
    if (mb_strlen($q) < 2) { echo json_encode([]); exit; }

    $db   = getDb();
    $stmt = $db->prepare("
        SELECT uid, id, firstname, lastname, email
        FROM user
        WHERE email LIKE :q1 OR CONCAT(firstname, ' ', lastname) LIKE :q2
        ORDER BY lastname ASC
        LIMIT 15
    ");
    $like = '%' . $q . '%';
    $stmt->execute([':q1' => $like, ':q2' => $like]);
    echo json_encode($stmt->fetchAll());
    exit;
}

function handleTicketAssign(): void {
    if (!verifyCsrf()) { http_response_code(403); exit('CSRF'); }

    $id      = (int)($_POST['id'] ?? 0);
    $uid     = (int)($_POST['member_uid'] ?? 0);
    $empName = $_SESSION['admin_user'] ?? 'Admin';

    if (!$id || !$uid) {
        setFlash('danger', 'Bitte ein Mitglied auswählen.');
        header("Location: tickets.php?action=view&id=$id");
        exit;
    }

    $db   = getDb();
    $stmt = $db->prepare("SELECT uid, firstname, lastname, email FROM user WHERE uid = :uid LIMIT 1");
    $stmt->execute([':uid' => $uid]);
    $user = $stmt->fetch();

    if (!$user) {
        setFlash('danger', 'Mitglied nicht gefunden.');
        header("Location: tickets.php?action=view&id=$id");
        exit;
    }

    $name = trim($user['firstname'] . ' ' . $user['lastname']);
    $db->prepare("UPDATE ticket SET member_uid = :uid, member_name = :name, member_email = :email, updated_at = NOW() WHERE id = :id")
       ->execute([':uid' => $user['uid'], ':name' => $name, ':email' => $user['email'], ':id' => $id]);
    ticketsLogHistory($id, 'assigned', "Manuell zugeordnet zu Mitglied „$name“ von $empName", $empName);

    setFlash('success', 'Ticket wurde dem Mitglied zugeordnet.');
    header("Location: tickets.php?action=view&id=$id");
    exit;
}

function handleTicketUnassign(): void {
    if (!verifyCsrf()) { http_response_code(403); exit('CSRF'); }

    $id      = (int)($_POST['id'] ?? 0);
    $empName = $_SESSION['admin_user'] ?? 'Admin';
    if (!$id) { header('Location: tickets.php'); exit; }

    getDb()->prepare("UPDATE ticket SET member_uid = NULL, member_name = NULL, member_email = NULL, updated_at = NOW() WHERE id = :id")
           ->execute([':id' => $id]);
    ticketsLogHistory($id, 'unassigned', "Mitgliederzuordnung entfernt von $empName", $empName);

    setFlash('success', 'Zuordnung wurde entfernt.');
    header("Location: tickets.php?action=view&id=$id");
    exit;
}

function handleTicketSaveDraft(): void {
    header('Content-Type: application/json');
    if (!verifyCsrf()) { echo json_encode(['ok' => false, 'error' => 'CSRF']); exit; }

    $id      = (int)($_POST['id'] ?? 0);
    $subject = trim($_POST['subject'] ?? '');
    $body    = $_POST['body_html'] ?? '';
    $empName = $_SESSION['admin_user'] ?? 'Admin';

    if (!$id) { echo json_encode(['ok' => false]); exit; }

    $db     = getDb();
    $exists = $db->prepare("SELECT id FROM ticket_reply WHERE ticket_id = :id AND is_draft = 1 LIMIT 1");
    $exists->execute([':id' => $id]);
    $row    = $exists->fetch();

    if ($row) {
        $db->prepare("UPDATE ticket_reply SET subject = :s, body_html = :b, updated_at = NOW() WHERE id = :rid")
           ->execute([':s' => $subject, ':b' => $body, ':rid' => $row['id']]);
    } else {
        $db->prepare("INSERT INTO ticket_reply (ticket_id, direction, subject, body_html, is_draft, created_by) VALUES (:id,'out',:s,:b,1,:who)")
           ->execute([':id' => $id, ':s' => $subject, ':b' => $body, ':who' => $empName]);
    }

    echo json_encode(['ok' => true]);
    exit;
}

function handleTicketReply(): void {
    if (!verifyCsrf()) { http_response_code(403); exit('CSRF'); }

    $id      = (int)($_POST['id'] ?? 0);
    $to      = trim($_POST['to'] ?? '');
    $subject = trim($_POST['subject'] ?? '');
    $body    = $_POST['body_html'] ?? '';
    $empName = $_SESSION['admin_user'] ?? 'Admin';

    if (!$id || !$to || !$subject) {
        setFlash('danger', 'Empfänger und Betreff sind erforderlich.');
        header("Location: tickets.php?action=view&id=$id");
        exit;
    }

    // Anhänge zunächst speichern, damit sie sowohl versendet als auch am Ticket hinterlegt werden können.
    try {
        $savedFiles = ticketsSaveUploadedAttachments($_FILES['attachments'] ?? null);
    } catch (RuntimeException $e) {
        setFlash('danger', $e->getMessage());
        header("Location: tickets.php?action=view&id=$id"); exit;
    }

    $db      = getDb();
    $mailer  = new SmtpMailer();
    $wrapped = ticketsMailTemplate($subject, $body);

    $mailAttachments = array_map(fn($f) => ['path' => __DIR__ . '/' . $f['filepath'], 'name' => $f['filename']], $savedFiles);
    $ok = $mailer->send($to, $subject, $wrapped, '', $mailAttachments);
    logMailerEntry($db, $to, $subject, $wrapped, $mailer->getSmtpLogText(), 'tickets | ' . $empName);

    $exists = $db->prepare("SELECT id FROM ticket_reply WHERE ticket_id = :id AND is_draft = 1 LIMIT 1");
    $exists->execute([':id' => $id]);
    $row    = $exists->fetch();
    if ($row) {
        $db->prepare("UPDATE ticket_reply SET subject=:s, body_html=:b, to_email=:to, is_draft=0, sent_at=NOW() WHERE id=:rid")
           ->execute([':s' => $subject, ':b' => $body, ':to' => $to, ':rid' => $row['id']]);
        $replyId = (int)$row['id'];
    } else {
        $db->prepare("INSERT INTO ticket_reply (ticket_id, direction, subject, body_html, to_email, is_draft, sent_at, created_by) VALUES (:id,'out',:s,:b,:to,0,NOW(),:who)")
           ->execute([':id' => $id, ':s' => $subject, ':b' => $body, ':to' => $to, ':who' => $empName]);
        $replyId = (int)$db->lastInsertId();
    }

    foreach ($savedFiles as $f) {
        $db->prepare("INSERT INTO ticket_attachment (reply_id, ticket_id, filename, filepath, filesize) VALUES (:rid,:tid,:name,:path,:size)")
           ->execute([':rid' => $replyId, ':tid' => $id, ':name' => $f['filename'], ':path' => $f['filepath'], ':size' => $f['filesize']]);
    }

    $db->prepare("UPDATE ticket SET status = 'answered', updated_at = NOW() WHERE id = :id")->execute([':id' => $id]);
    ticketsLogHistory($id, 'email_sent', "E-Mail gesendet an $to von $empName" . (count($savedFiles) ? ' (' . count($savedFiles) . ' Anhang/Anhänge)' : ''), $empName);

    setFlash($ok ? 'success' : 'warning', $ok ? 'Antwort erfolgreich gesendet.' : 'Antwort konnte nicht zugestellt werden (siehe Mailer-Log).');
    header("Location: tickets.php?action=view&id=$id");
    exit;
}

/** Verschiebt hochgeladene Reply-Anhänge nach uploads/tickets/ und liefert [filename, filepath, filesize]. */
function ticketsSaveUploadedAttachments(?array $files): array {
    if (!$files || empty($files['name'][0] ?? null)) return [];

    $uploadDir = __DIR__ . '/uploads/tickets/';
    $count = count($files['name']);
    if ($count > 10) throw new RuntimeException('Maximal 10 Anhänge erlaubt.');
    $validated = [];
    $total = 0;
    for ($i = 0; $i < $count; $i++) {
        $file = [];
        foreach (['name','tmp_name','error','size'] as $key) $file[$key] = $files[$key][$i] ?? null;
        $validated[$i] = uploadValidate($file);
        $total += $validated[$i]['size'];
        if ($total > 30 * 1024 * 1024) throw new RuntimeException('Anhänge zusammen größer als 30 MB.');
    }
    if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
    $saved = [];
    for ($i = 0; $i < $count; $i++) {
        $origName = basename((string)$files['name'][$i]);
        $ext = $validated[$i]['extension'];
        $uuid = bin2hex(random_bytes(16));
        $dest = $uploadDir . $uuid . '.' . $ext;
        if (!move_uploaded_file($files['tmp_name'][$i], $dest)) {
            foreach ($saved as $previous) @unlink(__DIR__ . '/' . $previous['filepath']);
            throw new RuntimeException('Anhang konnte nicht gespeichert werden.');
        }

        $saved[] = [
            'filename' => $origName,
            'filepath' => 'uploads/tickets/' . $uuid . '.' . $ext,
            'filesize' => (int)$files['size'][$i],
        ];
    }
    return $saved;
}

/** Liefert einen Ticket-Anhang serverseitig aus (kein Directory-Traversal). */
function handleTicketDownload(): void {
    $id = (int)($_GET['id'] ?? 0);
    if (!$id) { http_response_code(400); echo 'Kein Anhang angegeben.'; exit; }

    $stmt = getDb()->prepare("SELECT filename, filepath FROM ticket_attachment WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch();
    if (!$row) { http_response_code(404); echo 'Datei nicht gefunden.'; exit; }

    $uploadDir = realpath(__DIR__ . '/uploads/tickets/');
    $real      = realpath(__DIR__ . '/' . ltrim($row['filepath'], '/'));
    if ($uploadDir === false || $real === false || !str_starts_with($real, $uploadDir . DIRECTORY_SEPARATOR)) {
        http_response_code(404); echo 'Datei nicht gefunden.'; exit;
    }

    while (ob_get_level() > 0) { ob_end_clean(); }

    $downloadName = str_replace(['"', "\r", "\n"], '', $row['filename']);
    $mime = function_exists('mime_content_type') ? (@mime_content_type($real) ?: 'application/octet-stream') : 'application/octet-stream';

    header('Content-Type: ' . $mime);
    header('Content-Disposition: attachment; filename="' . $downloadName . '"');
    header('Content-Length: ' . filesize($real));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=0, must-revalidate');
    readfile($real);
    exit;
}

function handleTemplateList(): void {
    $templates = getDb()->query("SELECT * FROM ticket_template ORDER BY name ASC")->fetchAll();
    renderTemplateList($templates);
}

function handleTemplateSave(): void {
    if (!verifyCsrf()) { http_response_code(403); exit('CSRF'); }

    $id      = (int)($_POST['id'] ?? 0);
    $name    = trim($_POST['name'] ?? '');
    $subject = trim($_POST['subject'] ?? '');
    $body    = $_POST['body_html'] ?? '';

    if ($name === '') {
        setFlash('danger', 'Name der Vorlage ist erforderlich.');
        header('Location: tickets.php?action=templates');
        exit;
    }

    $db = getDb();
    if ($id) {
        $db->prepare("UPDATE ticket_template SET name=:n, subject=:s, body_html=:b, updated_at=NOW() WHERE id=:id")
           ->execute([':n' => $name, ':s' => $subject, ':b' => $body, ':id' => $id]);
    } else {
        $db->prepare("INSERT INTO ticket_template (name, subject, body_html) VALUES (:n,:s,:b)")
           ->execute([':n' => $name, ':s' => $subject, ':b' => $body]);
    }

    setFlash('success', 'Vorlage wurde gespeichert.');
    header('Location: tickets.php?action=templates');
    exit;
}

function handleTemplateDelete(): void {
    if (!verifyCsrf()) { http_response_code(403); exit('CSRF'); }
    $id = (int)($_POST['id'] ?? 0);
    if ($id) { getDb()->prepare("DELETE FROM ticket_template WHERE id = :id")->execute([':id' => $id]); }
    setFlash('success', 'Vorlage wurde gelöscht.');
    header('Location: tickets.php?action=templates');
    exit;
}

// ============================================================
// HELPERS
// ============================================================

function ticketsLogHistory(int $ticketId, string $eventType, string $description, string $employeeName = ''): void {
    getDb()->prepare("INSERT INTO ticket_history (ticket_id, event_type, description, employee_name) VALUES (:tid,:et,:desc,:emp)")
           ->execute([':tid' => $ticketId, ':et' => $eventType, ':desc' => $description, ':emp' => $employeeName]);
}

function ticketsStatusLabel(string $status): string {
    return match ($status) {
        'new'         => 'Neu',
        'in_progress' => 'In Bearbeitung',
        'answered'    => 'Beantwortet',
        'closed'      => 'Abgeschlossen',
        default       => $status,
    };
}

function ticketsStatusBadge(string $status): string {
    $cls = match ($status) {
        'new'         => 'bg-primary',
        'in_progress' => 'bg-warning text-dark',
        'answered'    => 'bg-success',
        'closed'      => 'bg-secondary',
        default       => 'bg-light text-dark',
    };
    return '<span class="badge ' . $cls . '">' . ticketsStatusLabel($status) . '</span>';
}

function ticketsHumanTime(string $dt): string {
    if ($dt === '') return '';
    $diff = time() - strtotime($dt);
    if ($diff < 60)    return 'Gerade eben';
    if ($diff < 3600)  return (int)($diff / 60) . ' Min.';
    if ($diff < 86400) return (int)($diff / 3600) . ' Std.';
    return (int)($diff / 86400) . ' T.';
}

function ticketsMailTemplate(string $subject, string $bodyHtml): string {
    return '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body style="font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',sans-serif;background:#f5f5f5;margin:0;padding:20px;">
<div style="max-width:600px;margin:0 auto;">
  <div style="background:#c0392b;padding:20px 24px;border-radius:8px 8px 0 0;">
    <h2 style="color:#fff;margin:0;font-size:20px;">Deutsche Herzstiftung e.V.</h2>
    <p style="color:#fbb;margin:4px 0 0;font-size:13px;">Ihre Anfrage</p>
  </div>
  <div style="background:#fff;padding:28px 24px;">' . $bodyHtml . '</div>
  <div style="background:#f0f0f0;padding:14px 24px;border-radius:0 0 8px 8px;font-size:12px;color:#888;">
    Deutsche Herzstiftung e.V. &bull; Vogtstr. 50 &bull; 60322 Frankfurt am Main<br>
    Tel: 069 955128-0 &bull; <a href="mailto:info@herzstiftung.de" style="color:#c0392b;">info@herzstiftung.de</a>
  </div>
</div></body></html>';
}

/** Für das Dashboard (index.php): letzte eingegangene Anfrage als Ein-Zeilen-Info. */
function ticketsLatestForDashboard(): ?array {
    try {
        return getDb()->query("
            SELECT id, subject, from_name, from_email, status, member_name, received_at
            FROM ticket ORDER BY received_at DESC LIMIT 1
        ")->fetch() ?: null;
    } catch (\Throwable $e) {
        return null;
    }
}

// ============================================================
// VIEWS
// ============================================================

function renderTicketCreate(): void {
    layoutStart('Neues Ticket', 'ticket_create', 'tickets');
    ?>
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h4 class="mb-0"><i class="bi bi-plus-lg me-2"></i>Neues Ticket erfassen</h4>
        <a href="tickets.php" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Zurück</a>
    </div>

    <div class="row">
        <div class="col-lg-7">
            <div class="card">
                <div class="card-body">
                    <form method="POST" action="tickets.php?action=create">
                        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                        <div class="mb-3">
                            <label class="form-label small">E-Mail-Adresse des Anfragers *</label>
                            <input type="email" name="from_email" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small">Mitgliedsnummer (optional)</label>
                            <input type="text" name="member_number" class="form-control" placeholder="Falls bekannt — sonst automatische Zuordnung per E-Mail">
                        </div>
                        <div class="mb-3">
                            <label class="form-label small">Betreff</label>
                            <input type="text" name="subject" class="form-control" placeholder="(optional)">
                        </div>
                        <div class="mb-3">
                            <label class="form-label small">Anfragetext *</label>
                            <textarea name="body_text" class="form-control" rows="10" required></textarea>
                        </div>
                        <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Ticket anlegen</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <?php
    layoutEnd();
}

function renderTicketList(array $rows, array $counts, string $tab): void {
    layoutStart('Tickets', 'ticket_list', 'tickets');
    ?>
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h4 class="mb-0"><i class="bi bi-ticket-detailed-fill me-2"></i>Tickets</h4>
        <div class="d-flex gap-2">
            <a href="tickets.php?action=templates" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-file-earmark-text me-1"></i>Standard-Antworten
            </a>
            <a href="tickets.php?action=create" class="btn btn-primary btn-sm">
                <i class="bi bi-plus-lg me-1"></i>Neues Ticket erfassen
            </a>
        </div>
    </div>

    <ul class="nav nav-pills mb-4">
        <li class="nav-item"><a class="nav-link <?= $tab === '' ? 'active' : '' ?>" href="tickets.php">Alle</a></li>
        <li class="nav-item"><a class="nav-link <?= $tab === 'new' ? 'active' : '' ?>" href="tickets.php?tab=new">Neu <span class="badge bg-primary ms-1"><?= $counts['new'] ?></span></a></li>
        <li class="nav-item"><a class="nav-link <?= $tab === 'in_progress' ? 'active' : '' ?>" href="tickets.php?tab=in_progress">In Bearbeitung <span class="badge bg-warning text-dark ms-1"><?= $counts['in_progress'] ?></span></a></li>
        <li class="nav-item"><a class="nav-link <?= $tab === 'answered' ? 'active' : '' ?>" href="tickets.php?tab=answered">Beantwortet <span class="badge bg-success ms-1"><?= $counts['answered'] ?></span></a></li>
        <li class="nav-item"><a class="nav-link <?= $tab === 'closed' ? 'active' : '' ?>" href="tickets.php?tab=closed">Abgeschlossen <span class="badge bg-secondary ms-1"><?= $counts['closed'] ?></span></a></li>
    </ul>

    <div class="card">
        <div class="card-body p-0">
            <?php if (empty($rows)): ?>
            <div class="text-center text-muted py-5"><i class="bi bi-inbox me-1"></i>Keine Anfragen vorhanden.</div>
            <?php else: ?>
            <table class="table table-hover mb-0">
                <thead><tr><th class="ps-3">Betreff</th><th>Absender</th><th>Mitglied</th><th>Status</th><th>Empfangen</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($rows as $r): ?>
                <tr>
                    <td class="ps-3"><?= e($r['subject']) ?></td>
                    <td><?= e($r['from_name'] ?: $r['from_email']) ?><br><span class="text-muted small"><?= e($r['from_email']) ?></span></td>
                    <td>
                        <?php if (!empty($r['member_uid'])): ?>
                            <span class="badge bg-success bg-opacity-10 text-success"><?= e($r['member_name']) ?></span>
                        <?php else: ?>
                            <span class="text-muted small">nicht zugeordnet</span>
                        <?php endif; ?>
                    </td>
                    <td><?= ticketsStatusBadge($r['status']) ?></td>
                    <td class="text-muted small"><?= e($r['received_at']) ?></td>
                    <td><a href="tickets.php?action=view&id=<?= (int)$r['id'] ?>" class="btn btn-sm btn-outline-primary">Öffnen</a></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>
    </div>
    <?php
    layoutEnd();
}

function renderTicketView(array $data): void {
    $ticket = $data['ticket'];
    layoutStart('Ticket #' . $ticket['id'], 'ticket_list', 'tickets');
    $replyTo = $ticket['from_email'];
    ?>
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <a href="tickets.php" class="btn btn-sm btn-outline-secondary mb-2"><i class="bi bi-arrow-left me-1"></i>Zurück</a>
            <h4 class="mb-0"><?= e($ticket['subject']) ?></h4>
            <div class="text-muted small">Von <?= e($ticket['from_name'] ?: $ticket['from_email']) ?> &lt;<?= e($ticket['from_email']) ?>&gt; &middot; <?= e($ticket['received_at']) ?></div>
        </div>
        <div><?= ticketsStatusBadge($ticket['status']) ?></div>
    </div>

    <div class="row g-4">
        <div class="col-lg-8">
            <div class="card mb-4">
                <div class="card-header py-2"><i class="bi bi-envelope me-1"></i>Ursprüngliche Nachricht</div>
                <div class="card-body"><div style="white-space:pre-wrap;"><?= e($ticket['body_text']) ?></div></div>
            </div>

            <?php foreach ($data['thread'] as $msg): ?>
            <div class="card mb-3">
                <div class="card-header py-2 d-flex justify-content-between">
                    <span>
                        <?php if ($msg['direction'] === 'out'): ?>
                            <i class="bi bi-reply-fill text-primary me-1"></i>Antwort an <?= e($msg['to_email']) ?>
                        <?php else: ?>
                            <i class="bi bi-envelope-arrow-down-fill text-info me-1"></i>Antwort von <?= e($msg['from_email']) ?>
                        <?php endif; ?>
                    </span>
                    <span class="text-muted small"><?= e($msg['sent_at'] ?? $msg['created_at']) ?></span>
                </div>
                <div class="card-body">
                    <?php if ($msg['direction'] === 'out'): ?>
                        <div><?= $msg['body_html'] ?></div>
                    <?php else: ?>
                        <div style="white-space:pre-wrap;"><?= e($msg['body_text']) ?></div>
                    <?php endif; ?>
                    <?php if (!empty($data['attachmentsByReply'][(int)$msg['id']])): ?>
                    <div class="mt-2 pt-2 border-top">
                        <?php foreach ($data['attachmentsByReply'][(int)$msg['id']] as $att): ?>
                        <a href="tickets.php?action=download&id=<?= (int)$att['id'] ?>" class="badge bg-light text-dark border text-decoration-none me-1">
                            <i class="bi bi-paperclip me-1"></i><?= e($att['filename']) ?>
                        </a>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>

            <div class="card">
                <div class="card-header py-2 d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-pencil-square me-1"></i>Antwort verfassen</span>
                    <?php if (!empty($data['templates'])): ?>
                    <select id="template-picker" class="form-select form-select-sm" style="width:auto;">
                        <option value="">Standard-Antwort einfügen…</option>
                        <?php foreach ($data['templates'] as $tpl): ?>
                        <option value="<?= (int)$tpl['id'] ?>"
                                data-subject="<?= e($tpl['subject']) ?>"
                                data-body="<?= e($tpl['body_html']) ?>"><?= e($tpl['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php endif; ?>
                </div>
                <div class="card-body">
                    <form method="POST" action="tickets.php?action=reply" id="reply-form" enctype="multipart/form-data">
                        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                        <input type="hidden" name="id" value="<?= (int)$ticket['id'] ?>">
                        <div class="mb-2">
                            <label class="form-label small">An</label>
                            <input type="text" name="to" id="reply-to" class="form-control form-control-sm" value="<?= e($data['draft']['to_email'] ?? $replyTo) ?>" required>
                        </div>
                        <div class="mb-2">
                            <label class="form-label small">Betreff</label>
                            <input type="text" name="subject" id="reply-subject" class="form-control form-control-sm" value="<?= e($data['draft']['subject'] ?? ('Re: ' . $ticket['subject'])) ?>" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small">Nachricht</label>
                            <textarea name="body_html" id="reply-body" class="form-control" rows="8" required><?= e($data['draft']['body_html'] ?? '') ?></textarea>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small">Anhänge</label>
                            <input type="file" name="attachments[]" class="form-control form-control-sm" multiple>
                        </div>
                        <button type="button" id="save-draft-btn" class="btn btn-outline-secondary btn-sm">Entwurf speichern</button>
                        <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-send me-1"></i>Senden</button>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="card mb-3">
                <div class="card-header py-2"><i class="bi bi-clipboard-check me-1"></i>Status</div>
                <div class="card-body">
                    <form method="POST" action="tickets.php?action=set_status" class="d-flex gap-2">
                        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                        <input type="hidden" name="id" value="<?= (int)$ticket['id'] ?>">
                        <select name="status" class="form-select form-select-sm">
                            <?php foreach (['new', 'in_progress', 'answered', 'closed'] as $s): ?>
                            <option value="<?= $s ?>" <?= $ticket['status'] === $s ? 'selected' : '' ?>><?= ticketsStatusLabel($s) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="btn btn-sm btn-outline-primary">OK</button>
                    </form>
                </div>
            </div>

            <div class="card mb-3">
                <div class="card-header py-2"><i class="bi bi-person-check me-1"></i>Mitgliederzuordnung</div>
                <div class="card-body">
                    <?php if (!empty($ticket['member_uid'])): ?>
                        <div class="mb-2">
                            <strong><?= e($ticket['member_name']) ?></strong><br>
                            <span class="text-muted small"><?= e($ticket['member_email']) ?></span>
                        </div>
                        <a href="history.php?email=<?= urlencode($ticket['member_email']) ?>" class="btn btn-sm btn-outline-secondary">Deep-Dive öffnen</a>
                        <form method="POST" action="tickets.php?action=unassign" class="d-inline">
                            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                            <input type="hidden" name="id" value="<?= (int)$ticket['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger">Entfernen</button>
                        </form>
                    <?php else: ?>
                        <p class="text-muted small">Kein Mitglied automatisch erkannt. Manuell zuordnen:</p>
                        <form method="POST" action="tickets.php?action=assign">
                            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                            <input type="hidden" name="id" value="<?= (int)$ticket['id'] ?>">
                            <input type="hidden" name="member_uid" id="assign-member-uid">
                            <input type="text" id="member-search" class="form-control form-control-sm mb-2" placeholder="Name oder E-Mail suchen…" autocomplete="off">
                            <div id="member-search-results" class="list-group mb-2" style="max-height:220px;overflow-y:auto;"></div>
                            <button type="submit" class="btn btn-sm btn-primary" id="assign-submit-btn" disabled>Zuordnen</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (!empty($data['previousTickets'])): ?>
            <div class="card mb-3">
                <div class="card-header py-2">Weitere Tickets dieses Mitglieds</div>
                <div class="list-group list-group-flush">
                    <?php foreach ($data['previousTickets'] as $p): ?>
                    <a href="tickets.php?action=view&id=<?= (int)$p['id'] ?>" class="list-group-item list-group-item-action small">
                        <?= e($p['subject']) ?> <?= ticketsStatusBadge($p['status']) ?>
                        <div class="text-muted"><?= e($p['received_at']) ?></div>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <div class="card">
                <div class="card-header py-2"><i class="bi bi-clock-history me-1"></i>Verlauf</div>
                <div class="list-group list-group-flush">
                    <?php foreach ($data['history'] as $h): ?>
                    <div class="list-group-item small">
                        <?= e($h['description']) ?>
                        <div class="text-muted"><?= e($h['created_at']) ?></div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
    <?php
    layoutEnd(<<<JS
    document.getElementById('template-picker')?.addEventListener('change', function () {
        const opt = this.selectedOptions[0];
        if (!opt || !opt.value) return;
        document.getElementById('reply-subject').value = opt.dataset.subject || '';
        document.getElementById('reply-body').value     = opt.dataset.body || '';
        this.value = '';
    });

    document.getElementById('save-draft-btn')?.addEventListener('click', function () {
        const form = document.getElementById('reply-form');
        fetch('tickets.php?action=save_draft', {
            method: 'POST',
            body: new FormData(form)
        }).then(r => r.json()).then(d => {
            if (d.ok) { this.textContent = 'Entwurf gespeichert ✓'; setTimeout(() => this.textContent = 'Entwurf speichern', 2000); }
        });
    });

    const memberSearch = document.getElementById('member-search');
    if (memberSearch) {
        let timer = null;
        memberSearch.addEventListener('input', function () {
            clearTimeout(timer);
            const q = this.value.trim();
            const results = document.getElementById('member-search-results');
            if (q.length < 2) { results.innerHTML = ''; return; }
            timer = setTimeout(() => {
                fetch('tickets.php?action=member_search&q=' + encodeURIComponent(q))
                    .then(r => r.json())
                    .then(rows => {
                        results.innerHTML = '';
                        rows.forEach(u => {
                            const item = document.createElement('button');
                            item.type = 'button';
                            item.className = 'list-group-item list-group-item-action small';
                            item.textContent = (u.firstname + ' ' + u.lastname + ' — ' + u.email).trim();
                            item.addEventListener('click', () => {
                                document.getElementById('assign-member-uid').value = u.uid;
                                document.getElementById('assign-submit-btn').disabled = false;
                                memberSearch.value = item.textContent;
                                results.innerHTML = '';
                            });
                            results.appendChild(item);
                        });
                    });
            }, 300);
        });
    }
    JS);
}

function renderTemplateList(array $templates): void {
    layoutStart('Standard-Antworten', 'ticket_templates', 'tickets');
    ?>
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h4 class="mb-0"><i class="bi bi-file-earmark-text me-2"></i>Standard-Antworten</h4>
        <a href="tickets.php" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Zurück zu Tickets</a>
    </div>

    <div class="row g-4">
        <div class="col-lg-5">
            <div class="card">
                <div class="card-header py-2">Vorhandene Vorlagen</div>
                <div class="list-group list-group-flush">
                    <?php if (empty($templates)): ?>
                    <div class="list-group-item text-muted small">Noch keine Vorlagen angelegt.</div>
                    <?php endif; ?>
                    <?php foreach ($templates as $tpl): ?>
                    <div class="list-group-item d-flex justify-content-between align-items-center">
                        <button type="button" class="btn btn-link p-0 text-start template-edit-btn"
                                data-id="<?= (int)$tpl['id'] ?>"
                                data-name="<?= e($tpl['name']) ?>"
                                data-subject="<?= e($tpl['subject']) ?>"
                                data-body="<?= e($tpl['body_html']) ?>">
                            <?= e($tpl['name']) ?>
                        </button>
                        <form method="POST" action="tickets.php?action=template_delete" onsubmit="return confirm('Vorlage wirklich löschen?');">
                            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                            <input type="hidden" name="id" value="<?= (int)$tpl['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                        </form>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <div class="col-lg-7">
            <div class="card">
                <div class="card-header py-2" id="template-form-title">Neue Vorlage</div>
                <div class="card-body">
                    <form method="POST" action="tickets.php?action=template_save" id="template-form">
                        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                        <input type="hidden" name="id" id="tpl-id" value="">
                        <div class="mb-2">
                            <label class="form-label small">Name</label>
                            <input type="text" name="name" id="tpl-name" class="form-control form-control-sm" required>
                        </div>
                        <div class="mb-2">
                            <label class="form-label small">Betreff-Vorschlag</label>
                            <input type="text" name="subject" id="tpl-subject" class="form-control form-control-sm">
                        </div>
                        <div class="mb-3">
                            <label class="form-label small">Text</label>
                            <textarea name="body_html" id="tpl-body" class="form-control" rows="8"></textarea>
                        </div>
                        <button type="submit" class="btn btn-primary btn-sm">Speichern</button>
                        <button type="button" id="tpl-reset-btn" class="btn btn-outline-secondary btn-sm">Neue Vorlage</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <?php
    layoutEnd(<<<JS
    document.querySelectorAll('.template-edit-btn').forEach(btn => {
        btn.addEventListener('click', function () {
            document.getElementById('template-form-title').textContent = 'Vorlage bearbeiten';
            document.getElementById('tpl-id').value      = this.dataset.id;
            document.getElementById('tpl-name').value    = this.dataset.name;
            document.getElementById('tpl-subject').value = this.dataset.subject;
            document.getElementById('tpl-body').value    = this.dataset.body;
        });
    });
    document.getElementById('tpl-reset-btn')?.addEventListener('click', function () {
        document.getElementById('template-form-title').textContent = 'Neue Vorlage';
        document.getElementById('template-form').reset();
        document.getElementById('tpl-id').value = '';
    });
    JS);
}
