<?php
require_once __DIR__ . '/config.php';
requireLogin();
if (!isAdmin()) {
    setFlash('danger', 'Nur Administratoren dürfen Klinikmitgliedschaften verwalten.');
    header('Location: index.php?action=dashboard');
    exit;
}
require_once __DIR__ . '/layout.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'import') {
    handleKlinikImport();
    exit;
}
renderKlinikPage();

// ════════════════════════════════════════════════════════════════════════════
// PARSER
// ════════════════════════════════════════════════════════════════════════════
function parseKlinikIds(string $raw): array
{
    // Trennzeichen: Zeilenumbruch, Komma, Semikolon, Tab, Pipe
    $parts = preg_split('/[\r\n,;|\t]+/', $raw);
    $ids   = [];
    foreach ($parts as $p) {
        $p = trim(str_replace('"', '', $p)); // CSV-Anführungszeichen entfernen
        if ($p === '' || $p === '0') continue;
        $ids[] = $p;
    }
    return array_values(array_unique($ids));
}

// ════════════════════════════════════════════════════════════════════════════
// IMPORT
// ════════════════════════════════════════════════════════════════════════════
function handleKlinikImport(): void
{
    if (!verifyCsrf()) {
        setFlash('danger', 'Ungültiges CSRF-Token.');
        header('Location: klinikmitglieder.php');
        exit;
    }
    $raw = trim($_POST['ids'] ?? '');
    if ($raw === '') {
        setFlash('warning', 'Keine IDs eingegeben.');
        header('Location: klinikmitglieder.php');
        exit;
    }

    $ids = parseKlinikIds($raw);
    if (empty($ids)) {
        setFlash('warning', 'Keine gültigen IDs erkannt.');
        header('Location: klinikmitglieder.php');
        exit;
    }

    $db           = getDb();
    $updated      = [];
    $alreadyKlinik = [];
    $notFound     = [];

    foreach ($ids as $inputId) {
        $stmt = $db->prepare(
            "SELECT uid, id, firstname, lastname, email, status
             FROM user WHERE id = :id LIMIT 1"
        );
        $stmt->execute([':id' => $inputId]);
        $row = $stmt->fetch();

        if (!$row) {
            $notFound[] = $inputId;
            continue;
        }
        if (strtolower(trim($row['status'] ?? '')) === 'klinik') {
            $alreadyKlinik[] = $row;
            continue;
        }
        $db->prepare(
            "UPDATE user
             SET status = 'Klinik', access_token = NULL, onetimetoken = NULL
             WHERE uid = :uid"
        )->execute([':uid' => $row['uid']]);
        $updated[] = $row;
    }

    $_SESSION['klinik_import_result'] = compact('updated', 'alreadyKlinik', 'notFound', 'ids');
    header('Location: klinikmitglieder.php?imported=1');
    exit;
}

// ════════════════════════════════════════════════════════════════════════════
// RENDER
// ════════════════════════════════════════════════════════════════════════════
function renderKlinikPage(): void
{
    $result = null;
    if (isset($_GET['imported'], $_SESSION['klinik_import_result'])) {
        $result = $_SESSION['klinik_import_result'];
        unset($_SESSION['klinik_import_result']);
    }

    layoutStart('Klinikmitgliedschaften', 'klinikmitglieder', 'mitglieder');
    ?>
    <style>
        .klinik-textarea {
            font-family: monospace;
            font-size: .82rem;
            resize: vertical;
            min-height: 200px;
        }
        .klinik-result-table td, .klinik-result-table th {
            font-size: .82rem;
            vertical-align: middle;
        }
        .klinik-not-found-list {
            font-family: monospace;
            font-size: .8rem;
            max-height: 180px;
            overflow-y: auto;
            background: #f8f9fa;
            border: 1px solid #dee2e6;
            border-radius: 6px;
            padding: .5rem .75rem;
            line-height: 1.7;
        }
    </style>

    <div class="d-flex align-items-center gap-3 mb-4">
        <h5 class="mb-0 fw-bold">
            <i class="bi bi-hospital me-2 text-primary"></i>Klinikmitgliedschaften
        </h5>
        <span class="text-muted small">Massenimport: Status auf <code>Klinik</code> setzen</span>
    </div>

    <?php if ($result !== null): ?>
    <?php
        $cntUpdated  = count($result['updated']);
        $cntSkipped  = count($result['alreadyKlinik']);
        $cntNotFound = count($result['notFound']);
        $cntTotal    = count($result['ids']);
    ?>

    <!-- Ergebnis-Summary -->
    <div class="row g-3 mb-4">
        <div class="col-sm-4">
            <div class="p-3 rounded text-center" style="background:#d1e7dd;border:1px solid #a3cfbb;">
                <div style="font-size:2rem;font-weight:700;color:#0a3622;"><?= $cntUpdated ?></div>
                <div class="small fw-semibold text-success">Aktualisiert</div>
            </div>
        </div>
        <div class="col-sm-4">
            <div class="p-3 rounded text-center" style="background:#fff3cd;border:1px solid #ffda6a;">
                <div style="font-size:2rem;font-weight:700;color:#664d03;"><?= $cntSkipped ?></div>
                <div class="small fw-semibold text-warning-emphasis">Bereits Klinik</div>
            </div>
        </div>
        <div class="col-sm-4">
            <div class="p-3 rounded text-center" style="background:#f8d7da;border:1px solid #f1aeb5;">
                <div style="font-size:2rem;font-weight:700;color:#58151c;"><?= $cntNotFound ?></div>
                <div class="small fw-semibold text-danger">Nicht gefunden</div>
            </div>
        </div>
    </div>

    <?php if ($cntNotFound > 0): ?>
    <div class="mb-4">
        <div class="fw-semibold small text-danger mb-1">
            <i class="bi bi-exclamation-triangle me-1"></i><?= $cntNotFound ?> ID<?= $cntNotFound !== 1 ? 's' : '' ?> nicht in der Datenbank gefunden:
        </div>
        <div class="klinik-not-found-list"><?= implode(' &nbsp;·&nbsp; ', array_map('e', $result['notFound'])) ?></div>
    </div>
    <?php endif; ?>

    <?php if (!empty($result['updated'])): ?>
    <div class="mb-4">
        <div class="fw-semibold small mb-2"><i class="bi bi-check-circle text-success me-1"></i>Aktualisierte Mitglieder</div>
        <div class="table-responsive">
            <table class="table table-sm table-hover klinik-result-table">
                <thead class="table-light">
                    <tr>
                        <th>ID</th>
                        <th>Name</th>
                        <th>E-Mail</th>
                        <th>Status (alt)</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($result['updated'] as $u): ?>
                    <tr>
                        <td><code><?= e($u['id'] ?? '–') ?></code></td>
                        <td><?= e(trim(($u['firstname'] ?? '') . ' ' . ($u['lastname'] ?? '')) ?: '–') ?></td>
                        <td class="text-muted"><?= e($u['email'] ?? '–') ?></td>
                        <td><span class="badge bg-secondary bg-opacity-75"><?= e($u['status'] ?? '–') ?></span></td>
                        <td>
                            <a href="index.php?action=view&uid=<?= (int)$u['uid'] ?>"
                               class="btn btn-outline-secondary btn-sm py-0 px-2" target="_blank">
                                <i class="bi bi-box-arrow-up-right"></i>
                            </a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <?php if (!empty($result['alreadyKlinik'])): ?>
    <details class="mb-4">
        <summary class="small text-muted" style="cursor:pointer;">
            <i class="bi bi-skip-forward me-1"></i><?= $cntSkipped ?> bereits als Klinik gesetzt (übersprungen)
        </summary>
        <div class="table-responsive mt-2">
            <table class="table table-sm klinik-result-table">
                <thead class="table-light">
                    <tr><th>ID</th><th>Name</th><th>E-Mail</th></tr>
                </thead>
                <tbody>
                <?php foreach ($result['alreadyKlinik'] as $u): ?>
                    <tr>
                        <td><code><?= e($u['id'] ?? '–') ?></code></td>
                        <td><?= e(trim(($u['firstname'] ?? '') . ' ' . ($u['lastname'] ?? '')) ?: '–') ?></td>
                        <td class="text-muted"><?= e($u['email'] ?? '–') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </details>
    <?php endif; ?>

    <hr class="my-4">
    <?php endif; /* result */ ?>

    <!-- Import-Formular -->
    <div class="form-section p-4" style="background:#fff;border:1px solid #dee2e6;border-radius:10px;max-width:680px;">
        <h6 class="fw-semibold mb-1">IDs importieren</h6>
        <p class="text-muted small mb-3">
            Mitgliedsnummern (Feld <code>id</code>) einfügen — eine pro Zeile oder komma-/semikolon-getrennt.
            CSV wird ebenfalls erkannt (erste Spalte).
            Mitglieder erhalten Status <code>Klinik</code>, aktive Login-Tokens werden invalidiert.
        </p>
        <form method="POST" action="klinikmitglieder.php?action=import">
            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
            <div class="mb-3">
                <textarea name="ids" class="form-control klinik-textarea"
                          placeholder="12345&#10;67890&#10;11111&#10;oder: 12345, 67890, 11111"></textarea>
            </div>
            <button type="submit" class="btn btn-primary">
                <i class="bi bi-cloud-upload me-2"></i>Importieren
            </button>
        </form>
    </div>
    <?php
    layoutEnd();
}
