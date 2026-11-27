<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';

requireModule('development');

developmentEnsureTables();

$tab = (string)($_GET['tab'] ?? 'overview');
$allowedTabs = ['overview', 'maintenance', 'external', 'downtime', 'versions', 'deployments', 'appointments'];
if (!in_array($tab, $allowedTabs, true)) $tab = 'overview';

$action = (string)($_GET['action'] ?? '');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf()) {
        setFlash('danger', 'Ungültiges CSRF-Token.');
        header('Location: development.php?tab=' . urlencode($tab));
        exit;
    }
    developmentHandlePost((string)($_POST['form_action'] ?? ''), $tab);
}

$edit = null;
if ($action === 'edit') {
    $edit = developmentFind($tab, (int)($_GET['id'] ?? 0));
}

layoutStart('Development', $tab === 'overview' ? 'development' : 'development', 'development');
?>
<style>
.dev-hero { background: linear-gradient(120deg, #172b4d 0%, #245b70 100%); color: #fff; border-radius: 12px; padding: 1.5rem 1.75rem; }
.dev-hero h1 { font-size: 1.55rem; font-weight: 700; }
.dev-hero p { color: #dceaf0; max-width: 760px; }
.dev-tabs .nav-link { color: #495057; border: 0; border-bottom: 2px solid transparent; border-radius: 0; padding: .75rem 1rem; }
.dev-tabs .nav-link.active { color: #c8001a; border-bottom-color: #c8001a; font-weight: 700; background: transparent; }
.dev-date { white-space: nowrap; font-variant-numeric: tabular-nums; }
.dev-pre { white-space: pre-wrap; max-height: 180px; overflow: auto; background: #f8f9fa; border-radius: 6px; padding: .65rem; font-size: .85rem; }
.dev-form textarea { min-height: 120px; }
.dev-impact { white-space: nowrap; }
.dev-impact i { font-size: 1rem; vertical-align: -.08em; }
.dev-timeline { overflow-x: auto; padding: 1rem .5rem 1.25rem; }
.dev-timeline-track { position: relative; min-width: 720px; height: 235px; margin: 0 .5rem; }
.dev-timeline-axis { position: absolute; left: 0; right: 0; top: 34px; height: 2px; background: #cfd6dd; }
.dev-timeline-tick { position: absolute; top: 24px; width: 1px; height: 20px; background: #adb5bd; }
.dev-timeline-tick-label { position: absolute; top: 0; transform: translateX(-50%); font-size: .72rem; color: #6c757d; white-space: nowrap; }
.dev-timeline-event { position: absolute; top: 58px; width: 170px; transform: translateX(-50%); }
.dev-timeline-event .dev-dot { width: 12px; height: 12px; margin: -29px auto 8px; border: 2px solid #fff; border-radius: 50%; background: #c8001a; box-shadow: 0 0 0 2px #c8001a; }
.dev-timeline-event .dev-dot i { display: none; }
.dev-timeline-event.is-appointment .dev-dot { width: 24px; height: 24px; margin: -35px auto 5px; border-radius: 4px; background: #fff; color: #c8001a; box-shadow: 0 0 0 2px #c8001a; text-align: center; }
.dev-timeline-event.is-appointment .dev-dot i { display: block; font-size: .9rem; line-height: 20px; }
.dev-timeline-event .dev-event-card { min-height: 100px; padding: .55rem .65rem; border: 1px solid #dce1e6; border-radius: 7px; background: #fff; box-shadow: 0 2px 7px rgba(0,0,0,.06); font-size: .78rem; }
.dev-timeline-event:nth-of-type(even) { top: 145px; }
.dev-timeline-event:nth-of-type(even) .dev-dot { margin-top: -116px; }
.dev-event-title { display: block; font-weight: 700; line-height: 1.25; }
.dev-event-meta { color: #6c757d; font-size: .7rem; }
</style>

<div class="dev-hero mb-4">
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
        <div>
            <h1 class="mb-2"><i class="bi bi-kanban me-2"></i>Development</h1>
            <p class="mb-0">Geplante Änderungen, externe Ankündigungen, Ausfälle und Versionsstände an einem Ort. So werden Auswirkungen sichtbar und wiederkehrende Probleme nachvollziehbar.</p>
        </div>
        <?php if ($tab === 'overview'): ?><span class="badge bg-light text-dark align-self-center">Transparenz &amp; Nachvollziehbarkeit</span><?php endif; ?>
    </div>
</div>

<ul class="nav dev-tabs border-bottom mb-4 flex-wrap">
    <?php foreach (developmentTabs() as $key => $label): ?>
    <li class="nav-item"><a class="nav-link <?= $tab === $key ? 'active' : '' ?>" href="development.php?tab=<?= e($key) ?>"><i class="bi <?= e(developmentTabIcon($key)) ?> me-1"></i><?= e($label) ?></a></li>
    <?php endforeach; ?>
</ul>

<?php
if ($tab === 'overview') {
    developmentRenderOverview();
} elseif ($tab === 'maintenance') {
    developmentRenderMaintenance($edit);
} elseif ($tab === 'external') {
    developmentRenderExternal($edit);
} elseif ($tab === 'downtime') {
    developmentRenderDowntime($edit);
} elseif ($tab === 'versions') {
    developmentRenderVersions($edit);
} elseif ($tab === 'deployments') {
    developmentRenderDeployments($edit);
} else {
    developmentRenderAppointments($edit);
}
layoutEnd();

function developmentTabs(): array {
    return ['overview' => 'Übersicht', 'maintenance' => 'Wartung', 'external' => 'Externe Systeme', 'downtime' => 'Downtimes', 'versions' => 'Versionen', 'deployments' => 'Deployments', 'appointments' => 'Termine'];
}

function developmentTabIcon(string $tab): string {
    return ['overview' => 'bi-grid-1x2', 'maintenance' => 'bi-calendar2-check', 'external' => 'bi-cloud-arrow-down', 'downtime' => 'bi-broadcast-pin', 'versions' => 'bi-tags', 'deployments' => 'bi-cloud-upload', 'appointments' => 'bi-calendar-event'][ $tab ] ?? 'bi-kanban';
}

function developmentEnsureTables(): void {
    $db = getDb();
    $db->exec("CREATE TABLE IF NOT EXISTS development_maintenance (
        id INT AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(255) NOT NULL,
        scheduled_at DATETIME NOT NULL,
        expected_minutes INT NOT NULL DEFAULT 0,
        notes TEXT NOT NULL,
        status ENUM('planned','in_progress','completed','cancelled') NOT NULL DEFAULT 'planned',
        impact_level ENUM('critical','high','normal','informational') NOT NULL DEFAULT 'normal',
        created_by VARCHAR(100) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_dev_maintenance_date (scheduled_at, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS development_external (
        id INT AUTO_INCREMENT PRIMARY KEY,
        system_name VARCHAR(150) NOT NULL,
        title VARCHAR(255) NOT NULL,
        scheduled_at DATETIME NOT NULL,
        original_text TEXT NOT NULL,
        our_info TEXT NOT NULL,
        status ENUM('planned','in_progress','completed','cancelled') NOT NULL DEFAULT 'planned',
        impact_level ENUM('critical','high','normal','informational') NOT NULL DEFAULT 'normal',
        created_by VARCHAR(100) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_dev_external_date (scheduled_at, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS development_downtime (
        id INT AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(255) NOT NULL,
        started_at DATETIME NOT NULL,
        ended_at DATETIME NULL,
        cause TEXT NOT NULL,
        handling TEXT NOT NULL,
        impact TEXT NOT NULL,
        status ENUM('planned','in_progress','completed','cancelled') NOT NULL DEFAULT 'completed',
        impact_level ENUM('critical','high','normal','informational') NOT NULL DEFAULT 'normal',
        created_by VARCHAR(100) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_dev_downtime_date (started_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS development_versions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        system_name VARCHAR(150) NOT NULL,
        version VARCHAR(100) NOT NULL,
        released_at DATE NOT NULL,
        notes TEXT NOT NULL,
        status ENUM('planned','in_progress','completed','cancelled') NOT NULL DEFAULT 'completed',
        impact_level ENUM('critical','high','normal','informational') NOT NULL DEFAULT 'normal',
        created_by VARCHAR(100) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_dev_versions_date (released_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS development_deployments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        environment ENUM('live','stage') NOT NULL,
        branch VARCHAR(255) NOT NULL DEFAULT '',
        tag_commit VARCHAR(255) NOT NULL DEFAULT '',
        deployed_at DATETIME NOT NULL,
        title VARCHAR(255) NOT NULL,
        changelog TEXT NOT NULL,
        created_by VARCHAR(100) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_dev_deployments_date (deployed_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS development_appointments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(255) NOT NULL,
        scheduled_at DATETIME NOT NULL,
        notes TEXT NOT NULL,
        status ENUM('planned','in_progress','completed','cancelled') NOT NULL DEFAULT 'planned',
        impact_level ENUM('critical','high','normal','informational') NOT NULL DEFAULT 'normal',
        created_by VARCHAR(100) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_dev_appointments_date (scheduled_at, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Additive migration for tables created by earlier versions of this module.
    foreach (['development_maintenance', 'development_external'] as $table) {
        $db->exec("ALTER TABLE {$table} MODIFY status ENUM('planned','in_progress','completed','cancelled') NOT NULL DEFAULT 'planned'");
        developmentEnsureColumn($db, $table, 'impact_level', "ENUM('critical','high','normal','informational') NOT NULL DEFAULT 'normal'");
    }
    foreach (['development_downtime', 'development_versions'] as $table) {
        developmentEnsureColumn($db, $table, 'status', "ENUM('planned','in_progress','completed','cancelled') NOT NULL DEFAULT 'completed'");
        developmentEnsureColumn($db, $table, 'impact_level', "ENUM('critical','high','normal','informational') NOT NULL DEFAULT 'normal'");
    }
    developmentEnsureColumn($db, 'development_deployments', 'tag_commit', "VARCHAR(255) NOT NULL DEFAULT '' AFTER branch");
}

function developmentEnsureColumn(PDO $db, string $table, string $column, string $definition): void {
    // SHOW COLUMNS akzeptiert bei MySQL/MariaDB keinen PDO-Platzhalter im LIKE-Teil.
    $columnName = $db->quote($column);
    $stmt = $db->query("SHOW COLUMNS FROM `{$table}` LIKE {$columnName}");
    if (!$stmt->fetch()) $db->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
}

function developmentTable(string $tab): string {
    return ['maintenance' => 'development_maintenance', 'external' => 'development_external', 'downtime' => 'development_downtime', 'versions' => 'development_versions', 'deployments' => 'development_deployments', 'appointments' => 'development_appointments'][$tab] ?? '';
}

function developmentFind(string $tab, int $id): ?array {
    $table = developmentTable($tab);
    if ($id < 1 || $table === '') return null;
    $stmt = getDb()->prepare("SELECT * FROM `{$table}` WHERE id = ?");
    $stmt->execute([$id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function developmentHandlePost(string $formAction, string $tab): void {
    $table = developmentTable($tab);
    if ($formAction === 'delete' && $table !== '') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) getDb()->prepare("DELETE FROM `{$table}` WHERE id = ?")->execute([$id]);
        setFlash('success', 'Eintrag gelöscht.');
        header('Location: development.php?tab=' . urlencode($tab));
        exit;
    }
    if ($formAction !== 'save' || $table === '') return;

    $id = (int)($_POST['id'] ?? 0);
    $by = (string)($_SESSION['admin_user'] ?? 'Admin');
    $db = getDb();
    if ($tab === 'maintenance') {
        $values = [trim((string)($_POST['title'] ?? '')), developmentDate((string)($_POST['scheduled_at'] ?? '')), max(0, (int)($_POST['expected_minutes'] ?? 0)), trim((string)($_POST['notes'] ?? '')), developmentStatus((string)($_POST['status'] ?? 'planned')), developmentImpact((string)($_POST['impact_level'] ?? 'normal'))];
        if ($values[0] === '' || $values[1] === '') { setFlash('danger', 'Titel und Termin sind erforderlich.'); return; }
        $sql = $id ? "UPDATE {$table} SET title=?, scheduled_at=?, expected_minutes=?, notes=?, status=?, impact_level=? WHERE id=?" : "INSERT INTO {$table} (title,scheduled_at,expected_minutes,notes,status,impact_level,created_by) VALUES (?,?,?,?,?,?,?)";
        $db->prepare($sql)->execute($id ? [...$values, $id] : [...$values, $by]);
    } elseif ($tab === 'external') {
        $values = [trim((string)($_POST['system_name'] ?? '')), trim((string)($_POST['title'] ?? '')), developmentDate((string)($_POST['scheduled_at'] ?? '')), trim((string)($_POST['original_text'] ?? '')), trim((string)($_POST['our_info'] ?? '')), developmentStatus((string)($_POST['status'] ?? 'planned')), developmentImpact((string)($_POST['impact_level'] ?? 'normal'))];
        if ($values[0] === '' || $values[1] === '' || $values[2] === '') { setFlash('danger', 'System, Titel und Termin sind erforderlich.'); return; }
        $sql = $id ? "UPDATE {$table} SET system_name=?, title=?, scheduled_at=?, original_text=?, our_info=?, status=?, impact_level=? WHERE id=?" : "INSERT INTO {$table} (system_name,title,scheduled_at,original_text,our_info,status,impact_level,created_by) VALUES (?,?,?,?,?,?,?,?)";
        $db->prepare($sql)->execute($id ? [...$values, $id] : [...$values, $by]);
    } elseif ($tab === 'downtime') {
        $values = [trim((string)($_POST['title'] ?? '')), developmentDate((string)($_POST['started_at'] ?? '')), developmentDate((string)($_POST['ended_at'] ?? ''), true), trim((string)($_POST['cause'] ?? '')), trim((string)($_POST['handling'] ?? '')), trim((string)($_POST['impact'] ?? '')), developmentStatus((string)($_POST['status'] ?? 'completed')), developmentImpact((string)($_POST['impact_level'] ?? 'normal'))];
        if ($values[0] === '' || $values[1] === '') { setFlash('danger', 'Titel und Beginn sind erforderlich.'); return; }
        $sql = $id ? "UPDATE {$table} SET title=?, started_at=?, ended_at=?, cause=?, handling=?, impact=?, status=?, impact_level=? WHERE id=?" : "INSERT INTO {$table} (title,started_at,ended_at,cause,handling,impact,status,impact_level,created_by) VALUES (?,?,?,?,?,?,?,?,?)";
        $db->prepare($sql)->execute($id ? [...$values, $id] : [...$values, $by]);
    } elseif ($tab === 'versions') {
        $values = [trim((string)($_POST['system_name'] ?? '')), trim((string)($_POST['version'] ?? '')), (string)($_POST['released_at'] ?? ''), trim((string)($_POST['notes'] ?? '')), developmentStatus((string)($_POST['status'] ?? 'completed')), developmentImpact((string)($_POST['impact_level'] ?? 'normal'))];
        if ($values[0] === '' || $values[1] === '' || $values[2] === '') { setFlash('danger', 'System, Version und Veröffentlichungsdatum sind erforderlich.'); return; }
        $sql = $id ? "UPDATE {$table} SET system_name=?, version=?, released_at=?, notes=?, status=?, impact_level=? WHERE id=?" : "INSERT INTO {$table} (system_name,version,released_at,notes,status,impact_level,created_by) VALUES (?,?,?,?,?,?,?)";
        $db->prepare($sql)->execute($id ? [...$values, $id] : [...$values, $by]);
    } elseif ($tab === 'deployments') {
        $values = [developmentEnvironment((string)($_POST['environment'] ?? '')), trim((string)($_POST['branch'] ?? '')), trim((string)($_POST['tag_commit'] ?? '')), developmentDate((string)($_POST['deployed_at'] ?? '')), trim((string)($_POST['title'] ?? '')), trim((string)($_POST['changelog'] ?? ''))];
        if ($values[0] === '' || $values[1] === '' || $values[2] === '' || $values[3] === '' || $values[4] === '') { setFlash('danger', 'Umgebung, Branch, Tag/Commit, Datum und Thema sind erforderlich.'); return; }
        $sql = $id ? "UPDATE {$table} SET environment=?, branch=?, tag_commit=?, deployed_at=?, title=?, changelog=? WHERE id=?" : "INSERT INTO {$table} (environment,branch,tag_commit,deployed_at,title,changelog,created_by) VALUES (?,?,?,?,?,?,?)";
        $db->prepare($sql)->execute($id ? [...$values, $id] : [...$values, $by]);
    } else {
        $values = [trim((string)($_POST['title'] ?? '')), developmentDate((string)($_POST['scheduled_at'] ?? '')), trim((string)($_POST['notes'] ?? '')), developmentStatus((string)($_POST['status'] ?? 'planned')), developmentImpact((string)($_POST['impact_level'] ?? 'normal'))];
        if ($values[0] === '' || $values[1] === '') { setFlash('danger', 'Titel und Termin sind erforderlich.'); return; }
        $sql = $id ? "UPDATE {$table} SET title=?, scheduled_at=?, notes=?, status=?, impact_level=? WHERE id=?" : "INSERT INTO {$table} (title,scheduled_at,notes,status,impact_level,created_by) VALUES (?,?,?,?,?,?)";
        $db->prepare($sql)->execute($id ? [...$values, $id] : [...$values, $by]);
    }
    setFlash('success', $id ? 'Eintrag aktualisiert.' : 'Eintrag angelegt.');
    header('Location: development.php?tab=' . urlencode($tab));
    exit;
}

function developmentDate(string $value, bool $nullable = false): ?string {
    $value = trim($value);
    if ($value === '') return $nullable ? null : '';
    $ts = strtotime($value);
    return $ts === false ? '' : date('Y-m-d H:i:s', $ts);
}

function developmentStatus(string $status): string {
    return in_array($status, ['planned', 'in_progress', 'completed', 'cancelled'], true) ? $status : 'planned';
}

function developmentEnvironment(string $environment): string {
    return in_array($environment, ['live', 'stage'], true) ? $environment : '';
}

function developmentStatusLabel(string $status): string {
    return ['planned' => 'Geplant', 'in_progress' => 'In Arbeit', 'completed' => 'Erledigt', 'cancelled' => 'Abgesagt'][$status] ?? $status;
}

function developmentImpact(string $impact): string {
    return in_array($impact, ['critical', 'high', 'normal', 'informational'], true) ? $impact : 'normal';
}

function developmentImpactMeta(string $impact): array {
    return [
        'critical' => ['label' => 'Kritisch', 'icon' => 'bi-exclamation-octagon-fill', 'class' => 'text-danger'],
        'high' => ['label' => 'Hoch', 'icon' => 'bi-exclamation-triangle-fill', 'class' => 'text-warning'],
        'normal' => ['label' => 'Normal', 'icon' => 'bi-dash-circle-fill', 'class' => 'text-primary'],
        'informational' => ['label' => 'Informativ', 'icon' => 'bi-info-circle-fill', 'class' => 'text-secondary'],
    ][$impact] ?? ['label' => 'Normal', 'icon' => 'bi-dash-circle-fill', 'class' => 'text-primary'];
}

function developmentImpactField(?array $edit): void {
    $current = (string)($edit['impact_level'] ?? 'normal');
    ?><div class="col-md-4"><label class="form-label">Impact</label><select name="impact_level" class="form-select"><?php foreach (['critical' => 'Kritisch', 'high' => 'Hoch', 'normal' => 'Normal', 'informational' => 'Informativ'] as $key => $label): ?><option value="<?= $key ?>" <?= $current === $key ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></div><?php
}

function developmentImpactBadge(?string $impact): void {
    $meta = developmentImpactMeta((string)$impact);
    ?><span class="dev-impact <?= e($meta['class']) ?>" title="Impact: <?= e($meta['label']) ?>"><i class="bi <?= e($meta['icon']) ?> me-1" aria-hidden="true"></i><?= e($meta['label']) ?></span><?php
}

function developmentStatusBadge(?string $status): void {
    $class = ['planned' => 'warning', 'in_progress' => 'info', 'completed' => 'success', 'cancelled' => 'secondary'][(string)$status] ?? 'secondary';
    ?><span class="badge text-bg-<?= e($class) ?>"><?= e(developmentStatusLabel((string)$status)) ?></span><?php
}

function developmentDateLabel(?string $value, bool $withTime = true): string {
    if (!$value) return '—';
    return date($withTime ? 'd.m.Y H:i' : 'd.m.Y', strtotime($value));
}

function developmentInputDate(?string $value, bool $withTime = true): string {
    return $value ? date($withTime ? 'Y-m-d\\TH:i' : 'Y-m-d', strtotime($value)) : '';
}

function developmentRows(string $tab, string $order = 'scheduled_at ASC'): array {
    $table = developmentTable($tab);
    if ($table === '') return [];
    $allowed = ['scheduled_at ASC', 'started_at DESC', 'released_at DESC', 'deployed_at DESC'];
    $order = in_array($order, $allowed, true) ? $order : $allowed[0];
    return getDb()->query("SELECT * FROM `{$table}` ORDER BY {$order}")->fetchAll(PDO::FETCH_ASSOC);
}

function developmentUpcoming(string $table): ?array {
    $stmt = getDb()->prepare("SELECT * FROM `{$table}` WHERE scheduled_at >= NOW() AND status = 'planned' ORDER BY scheduled_at ASC LIMIT 1");
    $stmt->execute();
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function developmentInProgress(): array {
    $sources = [
        ['table' => 'development_maintenance', 'tab' => 'maintenance', 'date' => 'scheduled_at'],
        ['table' => 'development_external', 'tab' => 'external', 'date' => 'scheduled_at'],
        ['table' => 'development_downtime', 'tab' => 'downtime', 'date' => 'started_at'],
        ['table' => 'development_versions', 'tab' => 'versions', 'date' => 'released_at'],
    ];
    $items = [];
    $db = getDb();
    foreach ($sources as $source) {
        $titleExpression = $source['table'] === 'development_versions'
            ? "CONCAT(system_name, ' ', version)"
            : 'title';
        $stmt = $db->query("SELECT id, {$titleExpression} AS title, `{$source['date']}` AS event_date, status, impact_level FROM `{$source['table']}` WHERE status = 'in_progress' ORDER BY `{$source['date']}` ASC");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $items[] = $row + ['tab' => $source['tab']];
        }
    }
    usort($items, static fn(array $a, array $b): int => strcmp((string)$a['event_date'], (string)$b['event_date']));
    return $items;
}

function developmentTimelineItems(): array {
    $sources = [
        ['table' => 'development_maintenance', 'tab' => 'maintenance', 'date' => 'scheduled_at', 'label' => 'Wartung', 'icon' => 'bi-calendar2-check'],
        ['table' => 'development_external', 'tab' => 'external', 'date' => 'scheduled_at', 'label' => 'Extern', 'icon' => 'bi-cloud-arrow-down'],
        ['table' => 'development_deployments', 'tab' => 'deployments', 'date' => 'deployed_at', 'label' => 'Deployment', 'icon' => 'bi-cloud-upload'],
        ['table' => 'development_appointments', 'tab' => 'appointments', 'date' => 'scheduled_at', 'label' => 'Termin', 'icon' => 'bi-calendar-event'],
    ];
    $from = new DateTimeImmutable('now');
    $until = $from->modify('+2 months');
    $items = [];
    $db = getDb();
    foreach ($sources as $source) {
        $statusExpression = $source['table'] === 'development_deployments' ? "'completed' AS status" : 'status';
        $statusFilter = $source['table'] === 'development_deployments' ? '1=1' : "status <> 'cancelled'";
        $stmt = $db->query("SELECT id, title, `{$source['date']}` AS event_date, {$statusExpression}, " . ($source['table'] === 'development_deployments' ? "environment, branch, tag_commit" : "NULL AS environment, NULL AS branch, NULL AS tag_commit") . " FROM `{$source['table']}` WHERE `{$source['date']}` >= NOW() AND `{$source['date']}` <= DATE_ADD(NOW(), INTERVAL 2 MONTH) AND {$statusFilter} ORDER BY `{$source['date']}` ASC");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $eventDate = new DateTimeImmutable((string)$row['event_date']);
            $items[] = $row + ['tab' => $source['tab'], 'label' => $source['label'], 'icon' => $source['icon'], 'event_object' => $eventDate];
        }
    }
    usort($items, static fn(array $a, array $b): int => $a['event_object'] <=> $b['event_object']);
    return ['from' => $from, 'until' => $until, 'items' => $items];
}

function developmentRenderTimeline(): void {
    $timeline = developmentTimelineItems();
    $fromTs = $timeline['from']->getTimestamp();
    $span = max(1, $timeline['until']->getTimestamp() - $fromTs);
    ?>
    <div class="card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center"><span><i class="bi bi-calendar3 me-2"></i>Zeitstrahl: nächste 2 Monate</span><span class="text-muted small"><?= e($timeline['from']->format('d.m.Y')) ?> bis <?= e($timeline['until']->format('d.m.Y')) ?></span></div>
        <?php if ($timeline['items']): ?><div class="dev-timeline"><div class="dev-timeline-track"><div class="dev-timeline-axis"></div><span class="dev-timeline-tick-label" style="left:0%">Heute</span><span class="dev-timeline-tick" style="left:0%"></span><span class="dev-timeline-tick-label" style="left:50%"><?= e($timeline['from']->modify('+1 month')->format('d.m.')) ?></span><span class="dev-timeline-tick" style="left:50%"></span><span class="dev-timeline-tick-label" style="left:100%"><?= e($timeline['until']->format('d.m.')) ?></span><span class="dev-timeline-tick" style="left:100%"></span><?php foreach ($timeline['items'] as $index => $item): $position = min(100, max(0, (($item['event_object']->getTimestamp() - $fromTs) / $span) * 100)); $appointmentClass = $item['tab'] === 'appointments' ? ' is-appointment' : ''; ?><a class="dev-timeline-event text-decoration-none<?= $appointmentClass ?>" style="left:<?= e(number_format($position, 3, '.', '')) ?>%" href="development.php?tab=<?= e($item['tab']) ?>&action=edit&id=<?= (int)$item['id'] ?>"><div class="dev-dot"><i class="bi <?= e($item['icon']) ?>"></i></div><div class="dev-event-card"><span class="dev-event-meta"><i class="bi <?= e($item['icon']) ?> me-1"></i><?= e($item['label']) ?> · <?= e($item['event_object']->format('d.m.Y H:i')) ?></span><span class="dev-event-title text-dark mt-1"><?= e($item['title']) ?></span><?php if ($item['tab'] === 'deployments'): ?><span class="dev-event-meta d-block mt-1"><?= e(ucfirst((string)$item['environment'])) ?> · <?= e((string)$item['branch']) ?> · <?= e((string)$item['tag_commit']) ?></span><?php endif; ?><?php if ($item['status'] === 'in_progress'): ?><span class="badge text-bg-info mt-2">In Arbeit</span><?php endif; ?></div></a><?php endforeach; ?></div></div><?php else: ?><div class="card-body text-muted">Keine Termine in den nächsten zwei Monaten.</div><?php endif; ?>
    </div>
    <?php
}

function developmentRenderOverview(): void {
    $maintenance = developmentUpcoming('development_maintenance');
    $external = developmentUpcoming('development_external');
    $inProgress = developmentInProgress();
    $downtimeCount = (int)getDb()->query("SELECT COUNT(*) FROM development_downtime")->fetchColumn();
    $versionCount = (int)getDb()->query("SELECT COUNT(*) FROM development_versions")->fetchColumn();
    ?>
    <?php developmentRenderTimeline(); ?>
    <div class="row g-4 mb-4">
        <?php developmentRenderNextCard('Nächste Wartung', $maintenance, 'maintenance', 'bi-calendar2-check', 'Keine geplante Wartung vorhanden.'); ?>
        <?php developmentRenderNextCard('Nächster externer Hinweis', $external, 'external', 'bi-cloud-arrow-down', 'Keine externe Wartung angekündigt.'); ?>
    </div>
    <div class="card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center"><span><i class="bi bi-hourglass-split me-2"></i>In Arbeit</span><span class="badge text-bg-info"><?= count($inProgress) ?></span></div>
        <div class="list-group list-group-flush">
            <?php foreach ($inProgress as $item): ?><a class="list-group-item list-group-item-action d-flex align-items-center gap-3" href="development.php?tab=<?= e($item['tab']) ?>&action=edit&id=<?= (int)$item['id'] ?>"><span class="flex-grow-1 fw-semibold"><?= e($item['title']) ?></span><span class="text-muted small dev-date"><?= e(developmentDateLabel($item['event_date'], $item['tab'] !== 'versions')) ?></span><?php developmentImpactBadge($item['impact_level']); ?><i class="bi bi-chevron-right text-muted"></i></a><?php endforeach; ?>
            <?php if (!$inProgress): ?><div class="list-group-item text-muted">Keine Punkte sind aktuell in Arbeit.</div><?php endif; ?>
        </div>
    </div>
    <div class="row g-3">
        <div class="col-md-6"><div class="card h-100"><div class="card-body"><div class="text-muted small">Dokumentierte Downtimes</div><div class="display-6 fw-semibold"><?= $downtimeCount ?></div><a href="development.php?tab=downtime" class="stretched-link">Ursachen und Bearbeitung ansehen</a></div></div></div>
        <div class="col-md-6"><div class="card h-100"><div class="card-body"><div class="text-muted small">Versionsstände</div><div class="display-6 fw-semibold"><?= $versionCount ?></div><a href="development.php?tab=versions" class="stretched-link">Versionshistorie ansehen</a></div></div></div>
    </div>
    <?php
}

function developmentRenderNextCard(string $heading, ?array $row, string $tab, string $icon, string $empty): void {
    ?>
    <div class="col-lg-6"><div class="card h-100"><div class="card-body">
        <div class="d-flex justify-content-between align-items-center mb-2"><h2 class="h6 mb-0"><i class="bi <?= e($icon) ?> me-2 text-danger"></i><?= e($heading) ?></h2><a href="development.php?tab=<?= e($tab) ?>" class="btn btn-sm btn-outline-secondary">Verwalten</a></div>
        <?php if ($row): ?><div class="h5 mb-1"><?= e($row['title']) ?></div><div class="dev-date text-danger fw-semibold"><?= e(developmentDateLabel($row['scheduled_at'])) ?></div><div class="d-flex gap-3 align-items-center mt-2"><?php developmentStatusBadge($row['status']); ?><?php developmentImpactBadge($row['impact_level']); ?></div><?php if ($tab === 'external'): ?><div class="small text-muted mt-1"><?= e($row['system_name']) ?></div><?php endif; ?><?php else: ?><p class="text-muted mb-0"><?= e($empty) ?></p><?php endif; ?>
    </div></div></div>
    <?php
}

function developmentFormStart(string $tab, ?array $edit): void {
    $id = (int)($edit['id'] ?? 0);
    ?><div class="card mb-4"><div class="card-header d-flex justify-content-between align-items-center"><span><?= $id ? 'Eintrag bearbeiten' : 'Neuen Eintrag anlegen' ?></span><?php if ($id): ?><a class="btn btn-sm btn-outline-secondary" href="development.php?tab=<?= e($tab) ?>">Abbrechen</a><?php endif; ?></div><div class="card-body dev-form"><form method="post" class="row g-3"><input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="form_action" value="save"><input type="hidden" name="id" value="<?= $id ?>">
    <?php
}

function developmentFormEnd(): void { ?></form></div></div><?php }

function developmentStatusField(?array $edit): void { ?><div class="col-md-4"><label class="form-label">Status</label><select name="status" class="form-select"><?php foreach (['planned' => 'Geplant', 'in_progress' => 'In Arbeit', 'completed' => 'Erledigt', 'cancelled' => 'Abgesagt'] as $key => $label): ?><option value="<?= $key ?>" <?= (($edit['status'] ?? 'planned') === $key) ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></div><?php }
function developmentSubmit(): void { ?><div class="col-12"><button class="btn btn-primary"><i class="bi bi-check2 me-1"></i>Speichern</button></div><?php }
function developmentDeleteForm(int $id, string $tab): void { ?><form method="post" class="d-inline" onsubmit="return confirm('Diesen Eintrag wirklich löschen?');"><input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="form_action" value="delete"><input type="hidden" name="id" value="<?= $id ?>"><button class="btn btn-sm btn-outline-danger" title="Löschen"><i class="bi bi-trash"></i></button></form><?php }
function developmentTableWrapStart(): void { ?><div class="card"><div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead><?php }
function developmentTableWrapEnd(): void { ?></tbody></table></div></div><?php }
function developmentEmpty(string $text): void { ?><tr><td colspan="8" class="text-center text-muted py-4"><?= e($text) ?></td></tr><?php }

function developmentRenderMaintenance(?array $edit): void {
    developmentFormStart('maintenance', $edit); ?>
    <div class="col-md-8"><label class="form-label">Thema / Titel</label><input name="title" required maxlength="255" class="form-control" value="<?= e($edit['title'] ?? '') ?>" placeholder="z. B. Software-Update X"></div>
    <div class="col-md-4"><label class="form-label">Termin</label><input type="datetime-local" name="scheduled_at" required class="form-control" value="<?= e(developmentInputDate($edit['scheduled_at'] ?? null)) ?>"></div>
    <div class="col-md-4"><label class="form-label">Erwartetes Zeitfenster in Minuten</label><input type="number" min="0" max="10080" name="expected_minutes" class="form-control" value="<?= e($edit['expected_minutes'] ?? '0') ?>"></div>
    <?php developmentStatusField($edit); developmentImpactField($edit); ?><div class="col-md-12"><label class="form-label">Hinweise</label><textarea name="notes" class="form-control" placeholder="Was ist zu beachten? Was wird vorbereitet?"><?= e($edit['notes'] ?? '') ?></textarea></div><?php developmentSubmit(); developmentFormEnd();
    $rows = developmentRows('maintenance'); developmentTableWrapStart(); ?><tr><th>Thema</th><th>Termin</th><th>Zeitfenster</th><th>Status</th><th>Impact</th><th>Hinweise</th><th class="text-end">Aktionen</th></tr></thead><tbody><?php foreach ($rows as $row): ?><tr><td class="fw-semibold"><?= e($row['title']) ?></td><td class="dev-date"><?= e(developmentDateLabel($row['scheduled_at'])) ?></td><td><?= (int)$row['expected_minutes'] > 0 ? (int)$row['expected_minutes'] . ' Min.' : '—' ?></td><td><?php developmentStatusBadge($row['status']); ?></td><td><?php developmentImpactBadge($row['impact_level']); ?></td><td><?= nl2br(e($row['notes'])) ?></td><td class="text-end text-nowrap"><a class="btn btn-sm btn-outline-secondary" href="development.php?tab=maintenance&action=edit&id=<?= (int)$row['id'] ?>"><i class="bi bi-pencil"></i></a> <?php developmentDeleteForm((int)$row['id'], 'maintenance'); ?></td></tr><?php endforeach; if (!$rows) developmentEmpty('Noch keine Wartungsthemen erfasst.'); developmentTableWrapEnd();
}

function developmentRenderExternal(?array $edit): void {
    developmentFormStart('external', $edit); ?>
    <div class="col-md-4"><label class="form-label">Externes System</label><input name="system_name" required maxlength="150" class="form-control" value="<?= e($edit['system_name'] ?? '') ?>" placeholder="z. B. hostEurope"></div>
    <div class="col-md-5"><label class="form-label">Titel</label><input name="title" required maxlength="255" class="form-control" value="<?= e($edit['title'] ?? '') ?>"></div>
    <div class="col-md-3"><label class="form-label">Termin</label><input type="datetime-local" name="scheduled_at" required class="form-control" value="<?= e(developmentInputDate($edit['scheduled_at'] ?? null)) ?>"></div>
    <?php developmentStatusField($edit); developmentImpactField($edit); ?><div class="col-md-8"><label class="form-label">Original-Ankündigungstext</label><textarea name="original_text" class="form-control"><?= e($edit['original_text'] ?? '') ?></textarea></div><div class="col-md-12"><label class="form-label">Unsere Informationen</label><textarea name="our_info" class="form-control" placeholder="Was ist bei uns betroffen, was ist zu tun und wann?"><?= e($edit['our_info'] ?? '') ?></textarea></div><?php developmentSubmit(); developmentFormEnd();
    $rows = developmentRows('external'); developmentTableWrapStart(); ?><tr><th>System</th><th>Titel</th><th>Termin</th><th>Status</th><th>Impact</th><th>Unsere Informationen</th><th class="text-end">Aktionen</th></tr></thead><tbody><?php foreach ($rows as $row): ?><tr><td><span class="badge text-bg-light border"><?= e($row['system_name']) ?></span></td><td class="fw-semibold"><?= e($row['title']) ?></td><td class="dev-date"><?= e(developmentDateLabel($row['scheduled_at'])) ?></td><td><?php developmentStatusBadge($row['status']); ?></td><td><?php developmentImpactBadge($row['impact_level']); ?></td><td><?= nl2br(e($row['our_info'])) ?></td><td class="text-end text-nowrap"><a class="btn btn-sm btn-outline-secondary" href="development.php?tab=external&action=edit&id=<?= (int)$row['id'] ?>"><i class="bi bi-pencil"></i></a> <?php developmentDeleteForm((int)$row['id'], 'external'); ?></td></tr><?php endforeach; if (!$rows) developmentEmpty('Noch keine externen Hinweise erfasst.'); developmentTableWrapEnd();
}

function developmentRenderDowntime(?array $edit): void {
    developmentFormStart('downtime', $edit); ?>
    <div class="col-md-8"><label class="form-label">Downtime / Ereignis</label><input name="title" required maxlength="255" class="form-control" value="<?= e($edit['title'] ?? '') ?>" placeholder="z. B. Website nicht erreichbar"></div>
    <div class="col-md-4"><label class="form-label">Beginn</label><input type="datetime-local" name="started_at" required class="form-control" value="<?= e(developmentInputDate($edit['started_at'] ?? null)) ?>"></div>
    <div class="col-md-4"><label class="form-label">Ende</label><input type="datetime-local" name="ended_at" class="form-control" value="<?= e(developmentInputDate($edit['ended_at'] ?? null)) ?>"></div>
    <div class="col-md-8"><label class="form-label">Betroffenheit</label><input name="impact" maxlength="1000" class="form-control" value="<?= e($edit['impact'] ?? '') ?>" placeholder="Welche Systeme, Nutzer oder Prozesse waren betroffen?"></div>
    <?php developmentStatusField($edit); developmentImpactField($edit); ?><div class="col-md-4"><label class="form-label">Ursache</label><textarea name="cause" class="form-control" required placeholder="Technische oder organisatorische Ursache"><?= e($edit['cause'] ?? '') ?></textarea></div><div class="col-md-8"><label class="form-label">Bearbeitungshinweise / Lessons Learned</label><textarea name="handling" class="form-control" required placeholder="Was wurde getan? Was verhindert eine Wiederholung?"><?= e($edit['handling'] ?? '') ?></textarea></div><?php developmentSubmit(); developmentFormEnd();
    $rows = developmentRows('downtime', 'started_at DESC'); developmentTableWrapStart(); ?><tr><th>Ereignis</th><th>Zeitraum</th><th>Status</th><th>Impact</th><th>Betroffenheit</th><th>Ursache</th><th>Bearbeitung / Lessons Learned</th><th class="text-end">Aktionen</th></tr></thead><tbody><?php foreach ($rows as $row): ?><tr><td class="fw-semibold"><?= e($row['title']) ?></td><td class="dev-date"><?= e(developmentDateLabel($row['started_at'])) ?><br><span class="text-muted">bis <?= e(developmentDateLabel($row['ended_at'])) ?></span></td><td><?php developmentStatusBadge($row['status']); ?></td><td><?php developmentImpactBadge($row['impact_level']); ?></td><td><?= e($row['impact']) ?></td><td><?= nl2br(e($row['cause'])) ?></td><td><?= nl2br(e($row['handling'])) ?></td><td class="text-end text-nowrap"><a class="btn btn-sm btn-outline-secondary" href="development.php?tab=downtime&action=edit&id=<?= (int)$row['id'] ?>"><i class="bi bi-pencil"></i></a> <?php developmentDeleteForm((int)$row['id'], 'downtime'); ?></td></tr><?php endforeach; if (!$rows) developmentEmpty('Noch keine Downtimes dokumentiert.'); developmentTableWrapEnd();
}

function developmentRenderVersions(?array $edit): void {
    developmentFormStart('versions', $edit); ?>
    <div class="col-md-5"><label class="form-label">System / Komponente</label><input name="system_name" required maxlength="150" class="form-control" value="<?= e($edit['system_name'] ?? '') ?>" placeholder="z. B. Adapter, Drupal, FundraisingBox"></div>
    <div class="col-md-3"><label class="form-label">Version</label><input name="version" required maxlength="100" class="form-control" value="<?= e($edit['version'] ?? '') ?>" placeholder="z. B. 3.4.1"></div>
    <div class="col-md-4"><label class="form-label">Veröffentlichungsdatum</label><input type="date" name="released_at" required class="form-control" value="<?= e(developmentInputDate($edit['released_at'] ?? null, false)) ?>"></div>
    <?php developmentStatusField($edit); developmentImpactField($edit); ?><div class="col-12"><label class="form-label">Änderungen / Hinweise</label><textarea name="notes" class="form-control" placeholder="Was wurde geändert? Gibt es Abhängigkeiten oder bekannte Einschränkungen?"><?= e($edit['notes'] ?? '') ?></textarea></div><?php developmentSubmit(); developmentFormEnd();
    $rows = developmentRows('versions', 'released_at DESC'); developmentTableWrapStart(); ?><tr><th>System / Komponente</th><th>Version</th><th>Veröffentlicht</th><th>Status</th><th>Impact</th><th>Änderungen / Hinweise</th><th class="text-end">Aktionen</th></tr></thead><tbody><?php foreach ($rows as $row): ?><tr><td class="fw-semibold"><?= e($row['system_name']) ?></td><td><span class="badge text-bg-dark"><?= e($row['version']) ?></span></td><td class="dev-date"><?= e(developmentDateLabel($row['released_at'], false)) ?></td><td><?php developmentStatusBadge($row['status']); ?></td><td><?php developmentImpactBadge($row['impact_level']); ?></td><td><?= nl2br(e($row['notes'])) ?></td><td class="text-end text-nowrap"><a class="btn btn-sm btn-outline-secondary" href="development.php?tab=versions&action=edit&id=<?= (int)$row['id'] ?>"><i class="bi bi-pencil"></i></a> <?php developmentDeleteForm((int)$row['id'], 'versions'); ?></td></tr><?php endforeach; if (!$rows) developmentEmpty('Noch keine Versionen erfasst.'); developmentTableWrapEnd();
}

function developmentRenderDeployments(?array $edit): void {
    developmentFormStart('deployments', $edit); ?>
    <div class="col-md-3"><label class="form-label">Umgebung</label><select name="environment" required class="form-select"><option value="">Bitte wählen</option><?php foreach (['live' => 'Live', 'stage' => 'Stage'] as $key => $label): ?><option value="<?= $key ?>" <?= (($edit['environment'] ?? '') === $key) ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></div>
    <div class="col-md-3"><label class="form-label">Branch</label><input name="branch" required maxlength="255" class="form-control" value="<?= e($edit['branch'] ?? '') ?>" placeholder="z. B. main oder adress-fix"></div>
    <div class="col-md-3"><label class="form-label">Tag/Commit</label><input name="tag_commit" required maxlength="255" class="form-control" value="<?= e($edit['tag_commit'] ?? '') ?>" placeholder="z. B. v4 oder 31b05c586"></div>
    <div class="col-md-3"><label class="form-label">Datum</label><input type="datetime-local" name="deployed_at" required class="form-control" value="<?= e(developmentInputDate($edit['deployed_at'] ?? null)) ?>"></div>
    <div class="col-12"><label class="form-label">Thema</label><input name="title" required maxlength="255" class="form-control" value="<?= e($edit['title'] ?? '') ?>" placeholder="z. B. Adressdatenbank auf Live ausgerollt"></div>
    <div class="col-12"><label class="form-label">Changelog</label><textarea name="changelog" class="form-control" placeholder="Welche Änderungen wurden deployed?"><?= e($edit['changelog'] ?? '') ?></textarea></div><?php developmentSubmit(); developmentFormEnd();
    $rows = developmentRows('deployments', 'deployed_at DESC'); developmentTableWrapStart(); ?><tr><th>Umgebung</th><th>Branch</th><th>Tag/Commit</th><th>Datum</th><th>Thema</th><th>Changelog</th><th class="text-end">Aktionen</th></tr></thead><tbody><?php foreach ($rows as $row): ?><tr><td><span class="badge text-bg-<?= $row['environment'] === 'live' ? 'danger' : 'info' ?>"><?= e(ucfirst($row['environment'])) ?></span></td><td><code><?= e($row['branch']) ?></code></td><td><code><?= e($row['tag_commit']) ?></code></td><td class="dev-date"><?= e(developmentDateLabel($row['deployed_at'])) ?></td><td class="fw-semibold"><?= e($row['title']) ?></td><td><?= nl2br(e($row['changelog'])) ?></td><td class="text-end text-nowrap"><a class="btn btn-sm btn-outline-secondary" href="development.php?tab=deployments&action=edit&id=<?= (int)$row['id'] ?>"><i class="bi bi-pencil"></i></a> <?php developmentDeleteForm((int)$row['id'], 'deployments'); ?></td></tr><?php endforeach; if (!$rows) developmentEmpty('Noch keine Deployments dokumentiert.'); developmentTableWrapEnd();
}

function developmentRenderAppointments(?array $edit): void {
    developmentFormStart('appointments', $edit); ?>
    <div class="col-md-8"><label class="form-label">Termin / Titel</label><input name="title" required maxlength="255" class="form-control" value="<?= e($edit['title'] ?? '') ?>" placeholder="z. B. Review der letzten Deployments"></div>
    <div class="col-md-4"><label class="form-label">Datum und Uhrzeit</label><input type="datetime-local" name="scheduled_at" required class="form-control" value="<?= e(developmentInputDate($edit['scheduled_at'] ?? null)) ?>"></div>
    <?php developmentStatusField($edit); developmentImpactField($edit); ?><div class="col-12"><label class="form-label">Beschreibung / Hinweise</label><textarea name="notes" class="form-control" placeholder="Was soll bei diesem Termin besprochen oder erledigt werden?"><?= e($edit['notes'] ?? '') ?></textarea></div><?php developmentSubmit(); developmentFormEnd();
    $rows = developmentRows('appointments', 'scheduled_at ASC'); developmentTableWrapStart(); ?><tr><th>Termin</th><th>Status</th><th>Impact</th><th>Beschreibung / Hinweise</th><th class="text-end">Aktionen</th></tr></thead><tbody><?php foreach ($rows as $row): ?><tr><td><span class="fw-semibold"><?= e($row['title']) ?></span><br><span class="dev-date text-muted"><?= e(developmentDateLabel($row['scheduled_at'])) ?></span></td><td><?php developmentStatusBadge($row['status']); ?></td><td><?php developmentImpactBadge($row['impact_level']); ?></td><td><?= nl2br(e($row['notes'])) ?></td><td class="text-end text-nowrap"><a class="btn btn-sm btn-outline-secondary" href="development.php?tab=appointments&action=edit&id=<?= (int)$row['id'] ?>"><i class="bi bi-pencil"></i></a> <?php developmentDeleteForm((int)$row['id'], 'appointments'); ?></td></tr><?php endforeach; if (!$rows) developmentEmpty('Noch keine Termine erfasst.'); developmentTableWrapEnd();
}
