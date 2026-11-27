<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/beauftragte_jahr.php';

requireLogin();
if (!isAdmin()) { http_response_code(403); exit('Kein Zugriff.'); }

const BA_TABLES = [
    'adressen' => ['table' => 'aktionspartner_adressen', 'label' => 'Aktionspartner-Adressen'],
    'aktionsmaterial' => ['table' => 'aktionspartner_aktionsmaterial', 'label' => 'Aktionsmaterial'],
    'bestellung' => ['table' => 'aktionspartner_bestellung', 'label' => 'Bestellungen'],
    'lksk' => ['table' => 'lksk', 'label' => 'LK/SK'],
    'landkreise' => ['table' => 'landkreise', 'label' => 'Landkreise'],
];

function baTableColumns(PDO $db, string $table): array
{
    $columns = [];
    foreach ($db->query("SHOW COLUMNS FROM `{$table}`") as $column) {
        $columns[$column['Field']] = $column;
    }
    return $columns;
}

function baTablePredicate(array $row): array
{
    $parts = [];
    $params = [];
    foreach ($row as $column => $value) {
        $parts[] = "`{$column}` <=> :old_{$column}";
        $params[":old_{$column}"] = $value;
    }
    return [implode(' AND ', $parts), $params];
}

function baTableChanges(array $original, array $input, array $columns): array
{
    $changes = [];
    foreach ($columns as $name => $meta) {
        if ($name === 'ID' || $name === 'update' || str_contains((string)$meta['Extra'], 'auto_increment')) continue;
        if (!array_key_exists($name, $input) || !is_string($input[$name])) {
            throw new InvalidArgumentException('Unvollständiges Formular. Bitte Seite neu laden.');
        }
        $value = trim($input[$name]);
        $maxLength = null;
        if (preg_match('/^(?:var)?char\((\d+)\)/i', $meta['Type'], $matches)) $maxLength = (int)$matches[1];
        if ($maxLength !== null && mb_strlen($value) > $maxLength) {
            throw new InvalidArgumentException("{$name}: höchstens {$maxLength} Zeichen erlaubt.");
        }
        if ($meta['Type'] === 'date' && $value !== '0000-00-00' && $value !== '') {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if (!$date || $date->format('Y-m-d') !== $value) throw new InvalidArgumentException("{$name}: ungültiges Datum.");
        }
        if (preg_match('/^int\b/i', $meta['Type']) && !preg_match('/^-?\d+$/', $value)) {
            throw new InvalidArgumentException("{$name}: ganze Zahl erforderlich.");
        }
        if ($value === '' && $meta['Null'] === 'YES') $value = null;
        if ($value === '' && $meta['Null'] === 'NO' && $meta['Type'] === 'date') {
            throw new InvalidArgumentException("{$name}: Datum erforderlich.");
        }
        if ((string)($original[$name] ?? '') !== (string)($value ?? '')) $changes[$name] = $value;
    }
    return $changes;
}

function baTableUpdate(PDO $db, string $table, array $original, array $changes): void
{
    if (!$changes) return;
    [$where, $params] = baTablePredicate($original);
    $db->beginTransaction();
    try {
        $matching = $db->prepare("SELECT 1 FROM `{$table}` WHERE {$where} LIMIT 2 FOR UPDATE");
        $matching->execute($params);
        if (count($matching->fetchAll(PDO::FETCH_COLUMN)) !== 1) {
            throw new RuntimeException('Datensatz geändert oder nicht eindeutig. Bitte Liste neu laden.');
        }
        $set = [];
        foreach ($changes as $name => $value) {
            $set[] = "`{$name}` = :new_{$name}";
            $params[":new_{$name}"] = $value;
        }
        $statement = $db->prepare("UPDATE `{$table}` SET " . implode(', ', $set) . " WHERE {$where} LIMIT 1");
        $statement->execute($params);
        if ($statement->rowCount() !== 1) throw new RuntimeException('Speichern fehlgeschlagen. Bitte Datensatz neu laden.');
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

$kind = (string)($_GET['table'] ?? 'adressen');
if (!isset(BA_TABLES[$kind])) { http_response_code(404); exit('Unbekannte Tabelle.'); }
$table = BA_TABLES[$kind]['table'];
$db = getDb();
$year = baSelectedYear();
$columns = baTableColumns($db, $table);
$tokens = $_SESSION['ba_table_rows'] ?? [];
$token = (string)($_GET['row'] ?? $_POST['row'] ?? '');
$original = isset($tokens[$token]) && $tokens[$token]['table'] === $kind ? $tokens[$token]['data'] : null;
$error = $token !== '' && $original === null ? 'Datensatz nicht mehr verfügbar. Bitte Liste neu laden.' : '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!verifyCsrf()) { http_response_code(403); exit('Ungültiges CSRF-Token.'); }
    try {
        if (!is_array($original)) throw new RuntimeException('Datensatz nicht mehr verfügbar. Bitte Liste neu laden.');
        $input = $_POST['fields'] ?? null;
        if (!is_array($input)) throw new InvalidArgumentException('Unvollständiges Formular. Bitte Seite neu laden.');
        $changes = baTableChanges($original, $input, $columns);
        baTableUpdate($db, $table, $original, $changes);
        unset($_SESSION['ba_table_rows'][$token]);
        setFlash('success', $changes ? 'Datensatz gespeichert.' : 'Keine Änderungen.');
        header('Location: beauftragte_tabellen.php?table=' . urlencode($kind));
        exit;
    } catch (Throwable $exception) {
        $error = $exception->getMessage();
    }
}

$query = trim((string)($_GET['q'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$rows = [];
$total = 0;
if ($original === null || $token === '') {
    $filters = [];
    $params = [];
    foreach (['ID', 'memberid', 'kdnr', 'email', 'blkr', 'BLKR', 'KREIS', 'SITZ', 'B_NR', 'B_NAME'] as $field) {
        if ($query !== '' && isset($columns[$field])) {
            $filters[] = "`{$field}` LIKE :{$field}";
            $params[":{$field}"] = '%' . $query . '%';
        }
    }
    $where = $filters ? ' WHERE (' . implode(' OR ', $filters) . ')' : ' WHERE 1=1';
    $where .= baYearPredicate($table, array_keys($columns), $year, $params);
    $count = $db->prepare("SELECT COUNT(*) FROM `{$table}`{$where}");
    $count->execute($params);
    $total = (int)$count->fetchColumn();
    $sortColumns = isset($columns['ID']) ? ['ID'] : (isset($columns['blkr']) ? ['blkr'] : ['BLKR', 'KREIS', 'SITZ', 'B_NR', 'B_NAME', 'UMGEBUNG']);
    $order = implode(', ', array_map(static fn(string $field): string => "`{$field}`", $sortColumns));
    $list = $db->prepare("SELECT * FROM `{$table}`{$where} ORDER BY {$order} DESC LIMIT 30 OFFSET :offset");
    foreach ($params as $key => $value) $list->bindValue($key, $value);
    $list->bindValue(':offset', ($page - 1) * 30, PDO::PARAM_INT);
    $list->execute();
    $rows = $list->fetchAll(PDO::FETCH_ASSOC);
    $_SESSION['ba_table_rows'] = array_slice($_SESSION['ba_table_rows'] ?? [], -120, null, true);
    $pageTokens = [];
    foreach ($rows as $row) {
        $rowToken = bin2hex(random_bytes(16));
        $_SESSION['ba_table_rows'][$rowToken] = ['table' => $kind, 'data' => $row];
        $pageTokens[] = $rowToken;
    }
}

layoutStart(BA_TABLES[$kind]['label'], 'beauftragte_tabellen', 'beauftragte_tabellen');
?>
<h1 class="h4 mb-3"><?= e(BA_TABLES[$kind]['label']) ?></h1>
<?php baYearSelect($db); ?>
<?php if ($year !== null && !baYearFields($table, array_keys($columns))): ?><p class="small text-muted">Diese Tabelle hat keinen Jahresbezug und bleibt ungefiltert.</p><?php endif; ?>
<nav class="nav nav-tabs mb-3" aria-label="Beauftragten-Tabellen">
    <?php foreach (BA_TABLES as $key => $info): ?>
    <a class="nav-link <?= $kind === $key ? 'active' : '' ?>" href="beauftragte_tabellen.php?table=<?= e($key) ?>"><?= e($info['label']) ?></a>
    <?php endforeach; ?>
</nav>
<?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if (is_array($original) && $token !== ''): ?>
    <a class="btn btn-outline-secondary btn-sm mb-3" href="beauftragte_tabellen.php?table=<?= e($kind) ?>"><i class="bi bi-arrow-left"></i> Zurück</a>
    <form method="post" action="beauftragte_tabellen.php?table=<?= e($kind) ?>" class="form-section">
        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
        <input type="hidden" name="row" value="<?= e($token) ?>">
        <div class="row g-3">
        <?php foreach ($columns as $name => $meta): ?>
            <?php if ($name === 'update') continue; ?>
            <?php $maxLength = preg_match('/^(?:var)?char\((\d+)\)/i', $meta['Type'], $lengthMatch) ? (int)$lengthMatch[1] : null; ?>
            <div class="col-12 col-md-6 col-xl-4">
                <label class="form-label" for="ba-field-<?= e($name) ?>"><?= e($name) ?></label>
                <?php if ($name === 'ID'): ?>
                    <input id="ba-field-ID" class="form-control" value="<?= e($original[$name] ?? '') ?>" disabled>
                <?php elseif ($maxLength !== null && $maxLength > 512): ?>
                    <textarea id="ba-field-<?= e($name) ?>" class="form-control" name="fields[<?= e($name) ?>]" rows="3" maxlength="<?= $maxLength ?>"><?= e(is_string($_POST['fields'][$name] ?? null) ? $_POST['fields'][$name] : ($original[$name] ?? '')) ?></textarea>
                <?php else: ?>
                    <input id="ba-field-<?= e($name) ?>" class="form-control" name="fields[<?= e($name) ?>]" value="<?= e(is_string($_POST['fields'][$name] ?? null) ? $_POST['fields'][$name] : ($original[$name] ?? '')) ?>" <?= $maxLength !== null ? 'maxlength="' . $maxLength . '"' : '' ?>>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
        </div>
        <?php if (isAdmin()): ?><button class="btn btn-primary mt-3" type="submit"><i class="bi bi-floppy me-1"></i>Speichern</button><?php endif; ?>
    </form>
<?php else: ?>
    <form method="get" class="d-flex gap-2 mb-3">
        <input type="hidden" name="table" value="<?= e($kind) ?>">
        <input class="form-control" name="q" value="<?= e($query) ?>" placeholder="ID, Mitgliedsnummer, Kreis oder E-Mail" aria-label="Datensätze suchen">
        <button class="btn btn-primary" type="submit"><i class="bi bi-search"></i> Suchen</button>
    </form>
    <div class="table-responsive"><table class="table table-sm table-hover align-middle">
        <?php $district = in_array($kind, ['lksk', 'landkreise'], true); ?>
        <thead><tr>
            <?php if ($district): ?><th>BLKR</th><th>Kreis</th><th>Sitz</th><th>B-Nr.</th><th>Beauftragter</th>
            <?php else: ?><th>ID</th><th>Mitglied</th><th>Kunde</th><th>Name / E-Mail</th><th>Versanddatum</th><?php endif; ?>
            <th></th></tr></thead>
        <tbody>
        <?php foreach ($rows as $index => $row): ?>
        <tr>
            <?php if ($district): ?>
            <td><?= e($row['blkr'] ?? $row['BLKR'] ?? '') ?></td><td><?= e($row['KREIS'] ?? '') ?></td>
            <td><?= e($row['SITZ'] ?? '') ?></td><td><?= e($row['B_NR'] ?? '') ?></td><td><?= e($row['B_NAME'] ?? '') ?></td>
            <?php else: ?>
            <td><?= e($row['ID']) ?></td><td><?= e($row['memberid'] ?? '') ?></td><td><?= e($row['kdnr'] ?? '') ?></td>
            <td><?= e(trim(($row['firstname'] ?? '') . ' ' . ($row['lastname'] ?? '')) ?: ($row['email'] ?? '')) ?></td>
            <td><?= e($row['versanddatum'] ?? '') ?></td>
            <?php endif; ?>
            <td><a class="btn btn-outline-primary btn-sm" href="beauftragte_tabellen.php?table=<?= e($kind) ?>&row=<?= e($pageTokens[$index]) ?>">Öffnen</a></td></tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="6" class="text-muted text-center">Keine Datensätze gefunden.</td></tr><?php endif; ?>
        </tbody>
    </table></div>
    <div class="small text-muted"><?= number_format($total, 0, ',', '.') ?> Datensätze · Seite <?= $page ?> / <?= max(1, (int)ceil($total / 30)) ?></div>
    <nav class="d-flex gap-2 mt-2" aria-label="Seiten">
        <?php if ($page > 1): ?><a class="btn btn-outline-secondary btn-sm" href="beauftragte_tabellen.php?table=<?= e($kind) ?>&q=<?= urlencode($query) ?>&page=<?= $page - 1 ?>">Zurück</a><?php endif; ?>
        <?php if ($page * 30 < $total): ?><a class="btn btn-outline-secondary btn-sm" href="beauftragte_tabellen.php?table=<?= e($kind) ?>&q=<?= urlencode($query) ?>&page=<?= $page + 1 ?>">Weiter</a><?php endif; ?>
    </nav>
<?php endif; ?>
<?php layoutEnd(); ?>