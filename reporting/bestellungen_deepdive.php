<?php
require_once __DIR__ . '/config.php';
requireModule('bestellungen');
require_once __DIR__ . '/layout.php';

// ════════════════════════════════════════════════════════════════════════════
// HELPERS
// ════════════════════════════════════════════════════════════════════════════

function ddQ(PDO $db, string $sql, array $p = []): array
{
    try {
        $s = $db->prepare($sql);
        $s->execute($p);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return [];
    }
}

function ddVal(?string $v): string
{
    if ($v === null || $v === '') return '<span class="text-muted">—</span>';
    return e($v);
}

function ddStatusBadge(?string $status): string
{
    if ($status === null || $status === '') return '<span class="badge bg-secondary">—</span>';
    $st = strtolower($status);
    $cl = match (true) {
        str_contains($st, 'success') || str_contains($st, 'ok') || str_contains($st, 'done') || str_contains($st, 'transferred') || str_contains($st, 'completed') => 'bg-success',
        str_contains($st, 'error')   || str_contains($st, 'fail') => 'bg-danger',
        str_contains($st, 'pending') || str_contains($st, 'processing') || str_contains($st, 'waiting') => 'bg-warning text-dark',
        default => 'bg-secondary',
    };
    return '<span class="badge ' . $cl . '">' . e($status) . '</span>';
}

function ddLabel(string $col): string
{
    static $map = [
        'id' => 'ID', 'identifikation' => 'Identifikation', 'anrede' => 'Anrede', 'titel' => 'Titel',
        'vorname' => 'Vorname', 'nachname' => 'Nachname', 'email' => 'E-Mail',
        'betrag' => 'Betrag', 'zahlungsmethode' => 'Zahlungsmethode',
        'medium' => 'Medium', 'mediumcodierung' => 'Medium-Codierung',
        'mnr' => 'Mitgliedsnr.', 'strasse' => 'Straße', 'plz' => 'PLZ',
        'ort' => 'Ort', 'land' => 'Land', 'adresszusatz' => 'Adresszusatz',
        'institution' => 'Institution', 'firmaprivat' => 'Firma/Privat',
        'bank' => 'Bank', 'blz' => 'BLZ', 'konto' => 'Konto', 'kontoinhaber' => 'Kontoinhaber',
        'anzahlprivate' => 'Anzahl Privat', 'weitere_bestellungen' => 'Weitere Bestellungen',
        'bearbeitet' => 'Bearbeitet', 'mitgliedchecked' => 'Mitglied geprüft',
        'transferred' => 'Übertragen', 'timestamp' => 'Datum',
        'street_alt' => 'Straße (alt)', 'hausnummer_alt' => 'Hausnr. (alt)',
        'plz_alt' => 'PLZ (alt)', 'ort_alt' => 'Ort (alt)', 'land_alt' => 'Land (alt)',
    ];
    return $map[$col] ?? $col;
}

// ════════════════════════════════════════════════════════════════════════════
// DATA LOADING
// ════════════════════════════════════════════════════════════════════════════

$q     = trim($_GET['q'] ?? '');
$order = null;
$error = null;
$sects = [
    'orderstatus' => [],
    'z2_changes'  => [],
    'shopping'    => [],
    'items'       => [],
    'mailer'      => [],
];

if ($q !== '') {
    try {
        $db = getDb();

        // 1 — Bestellung (z2) auflösen
        if (ctype_digit($q)) {
            $s = $db->prepare("SELECT * FROM `z2` WHERE id = :id LIMIT 1");
            $s->execute([':id' => (int)$q]);
        } else {
            $s = $db->prepare(
                "SELECT * FROM `z2`
                 WHERE identifikation = :idf OR email = :em
                 ORDER BY id DESC LIMIT 1"
            );
            $s->execute([':idf' => $q, ':em' => $q]);
        }
        $order = $s->fetch(PDO::FETCH_ASSOC) ?: null;

        if ($order) {
            $idf   = (string)($order['identifikation'] ?? '');
            $email = (string)($order['email'] ?? '');
            $mnr   = (string)($order['mnr'] ?? '');
            $zId   = (int)($order['id'] ?? 0);

            // 2 — Übertragungsstatus
            $sects['orderstatus'] = ddQ($db,
                "SELECT * FROM `orderstatus` WHERE identifikation = :idf ORDER BY id ASC",
                [':idf' => $idf]
            );

            // 3 — Bearbeitungshistorie
            $sects['z2_changes'] = ddQ($db,
                "SELECT * FROM `z2_changes` WHERE order_id = :id ORDER BY id DESC",
                [':id' => $zId]
            );

            // 4 — Shopping-Sessions (Verknüpfung über memberid = mnr)
            if ($mnr !== '') {
                // Probiere shoppingsession, dann shopping_session
                $shopRows = ddQ($db,
                    "SELECT * FROM `shoppingsession` WHERE memberid = :mid ORDER BY id DESC LIMIT 30",
                    [':mid' => $mnr]
                );
                if (empty($shopRows)) {
                    $shopRows = ddQ($db,
                        "SELECT * FROM `shopping_session` WHERE memberid = :mid ORDER BY id DESC LIMIT 30",
                        [':mid' => $mnr]
                    );
                }
                $sects['shopping'] = $shopRows;

                // 5 — Warenkorb-Artikel (über Session-IDs)
                if (!empty($shopRows)) {
                    $sids = array_values(array_filter(array_column($shopRows, 'id'), fn($v) => $v !== null));
                    if ($sids) {
                        $ph = implode(',', array_fill(0, count($sids), '?'));
                        // Probiere verschiedene Tabellen- und Spaltennamen
                        $items = ddQ($db,
                            "SELECT * FROM `shopping_item` WHERE shoppingsession_id IN ($ph) ORDER BY id",
                            $sids
                        );
                        if (empty($items)) {
                            $items = ddQ($db,
                                "SELECT * FROM `shoppingitem` WHERE shoppingsession_id IN ($ph) ORDER BY id",
                                $sids
                            );
                        }
                        if (empty($items)) {
                            $items = ddQ($db,
                                "SELECT * FROM `php_adapter_basket_items` WHERE session_id IN ($ph) ORDER BY id",
                                $sids
                            );
                        }
                        $sects['items'] = $items;
                    }
                }
            }

            // 6 — Mailer-Einträge (nach E-Mail)
            if ($email !== '') {
                $sects['mailer'] = ddQ($db,
                    "SELECT id, timestamp, address, subject, content, smtp_response
                     FROM `mailer` WHERE address = :em ORDER BY timestamp DESC LIMIT 200",
                    [':em' => $email]
                );
            }
        }
    } catch (Throwable $ex) {
        $error = $ex->getMessage();
    }
}

// ════════════════════════════════════════════════════════════════════════════
// RENDER
// ════════════════════════════════════════════════════════════════════════════

renderDdPage($q, $order, $sects, $error);

// ── Section wrapper ──────────────────────────────────────────────────────────
function renderDdSection(string $id, string $icon, string $title, int $count, callable $body, bool $open = true): void
{
    ?>
    <div class="dd-section-card">
        <div class="dd-section-hdr" data-bs-toggle="collapse" data-bs-target="#dds-<?= $id ?>">
            <span>
                <i class="bi <?= $icon ?> me-2"></i>
                <strong><?= e($title) ?></strong>
                <span class="badge bg-secondary bg-opacity-10 text-secondary ms-2"><?= $count ?></span>
            </span>
            <i class="bi bi-chevron-down" style="font-size:.8rem;"></i>
        </div>
        <div class="collapse <?= ($open && $count > 0) ? 'show' : '' ?>" id="dds-<?= $id ?>">
            <?php $body(); ?>
        </div>
    </div>
    <?php
}

function renderDdPage(string $q, ?array $order, array $sects, ?string $error): void
{
    layoutStart('Deep-Dive Bestellung', 'bestellungen_deepdive', 'bestellungen');
    ?>
    <style>
        .dd-section-card { border-radius: 10px; border: 1px solid #dee2e6; margin-bottom: 1rem; overflow: hidden; }
        .dd-section-hdr  { background: #f8f9fa; padding: .65rem 1rem; border-bottom: 1px solid #dee2e6;
                           display: flex; justify-content: space-between; align-items: center; cursor: pointer;
                           user-select: none; }
        .dd-section-hdr:hover { background: #f1f3f5; }
        .dd-section-hdr[aria-expanded="true"] .bi-chevron-down { transform: rotate(180deg); }
        .dd-kv th { width: 150px; color: #6c757d; font-weight: 500; vertical-align: top; white-space: nowrap; }
        .dd-kv td { font-weight: 500; word-break: break-word; }
        .dd-group-label { font-size: .67rem; font-weight: 700; text-transform: uppercase;
                          letter-spacing: .07em; color: #adb5bd; margin-bottom: .4rem; }
        .dd-timeline { list-style: none; padding: .75rem 1rem .25rem 2.5rem; margin: 0; position: relative; }
        .dd-timeline::before { content: ''; position: absolute; left: 1.5rem; top: 0; bottom: 0; width: 2px; background: #dee2e6; }
        .dd-timeline li { position: relative; padding: .3rem 0 .6rem 1rem; font-size: .82rem; }
        .dd-timeline li::before { content: ''; position: absolute; left: -1.25rem; top: .55rem;
                                   width: 11px; height: 11px; border-radius: 50%;
                                   background: #adb5bd; border: 2px solid #fff; box-shadow: 0 0 0 1px #adb5bd; }
        .dd-timeline li.tl-ok::before     { background: #198754; box-shadow: 0 0 0 1px #198754; }
        .dd-timeline li.tl-err::before    { background: #dc3545; box-shadow: 0 0 0 1px #dc3545; }
        .dd-timeline li.tl-pend::before   { background: #ffc107; box-shadow: 0 0 0 1px #ffc107; }
        .dd-empty { padding: 1.2rem 1rem; text-align: center; color: #adb5bd; font-size: .82rem; }
        .mail-frame { width: 100%; height: 300px; border: 0; display: block; }
    </style>

    <div class="d-flex align-items-center gap-3 mb-4">
        <h5 class="mb-0 fw-bold">
            <i class="bi bi-layers-half me-2 text-primary"></i>Deep-Dive Bestellung
        </h5>
        <?php if ($order !== null): ?>
        <a href="bestellungen.php" class="btn btn-outline-secondary btn-sm ms-auto">
            <i class="bi bi-arrow-left me-1"></i>Zur Liste
        </a>
        <?php endif; ?>
    </div>

    <!-- Search -->
    <form method="GET" action="bestellungen_deepdive.php" class="mb-4">
        <div class="input-group" style="max-width:540px;">
            <span class="input-group-text bg-white"><i class="bi bi-search text-muted"></i></span>
            <input type="text" name="q" class="form-control"
                   placeholder="Bestell-ID, Identifikation oder E-Mail-Adresse"
                   value="<?= e($q) ?>" autofocus>
            <button type="submit" class="btn btn-primary"><i class="bi bi-search me-1"></i>Suchen</button>
            <?php if ($q !== ''): ?>
            <a href="bestellungen_deepdive.php" class="btn btn-outline-secondary" title="Zurücksetzen"><i class="bi bi-x-lg"></i></a>
            <?php endif; ?>
        </div>
        <div class="form-text mt-1 text-muted" style="font-size:.77rem;">
            Numerisch → Bestell-ID &nbsp;·&nbsp; Sonst → Identifikation oder E-Mail
        </div>
    </form>

    <?php if ($error !== null): ?>
    <div class="alert alert-danger small"><i class="bi bi-exclamation-triangle me-2"></i><?= e($error) ?></div>
    <?php elseif ($q !== '' && $order === null): ?>
    <div class="alert alert-warning small">
        <i class="bi bi-search me-2"></i>Keine Bestellung für <strong><?= e($q) ?></strong> gefunden.
    </div>
    <?php elseif ($order !== null):

        $latestStatus = !empty($sects['orderstatus']) ? end($sects['orderstatus']) : null;
        $name         = trim(($order['vorname'] ?? '') . ' ' . ($order['nachname'] ?? ''));
    ?>

    <!-- ── Header-Bar ─────────────────────────────────────────────────────── -->
    <div class="p-3 rounded mb-4 d-flex align-items-center gap-3 flex-wrap"
         style="background:#fff;border:1px solid #dee2e6;">
        <div>
            <div class="fw-bold fs-6"><?= $name !== '' ? e($name) : '<span class="text-muted">—</span>' ?></div>
            <?php if (!empty($order['email'])): ?>
            <div class="small text-muted"><i class="bi bi-envelope me-1"></i><?= e($order['email']) ?></div>
            <?php endif; ?>
        </div>
        <div class="vr d-none d-sm-block mx-1"></div>
        <div class="small">
            <div class="text-muted">Identifikation</div>
            <code><?= ddVal($order['identifikation'] ?? null) ?></code>
        </div>
        <div class="vr d-none d-sm-block mx-1"></div>
        <div class="small">
            <div class="text-muted">Betrag</div>
            <strong><?= $order['betrag'] !== null ? number_format((float)$order['betrag'], 2, ',', '.') . ' €' : '—' ?></strong>
        </div>
        <div class="vr d-none d-sm-block mx-1"></div>
        <div class="small">
            <div class="text-muted">Datum</div>
            <?= $order['timestamp'] ? e(date('d.m.Y H:i', strtotime($order['timestamp']))) : '—' ?>
        </div>
        <?php if ($latestStatus): ?>
        <div class="vr d-none d-sm-block mx-1"></div>
        <div class="small">
            <div class="text-muted">Navision-Status</div>
            <?= ddStatusBadge($latestStatus['status'] ?? null) ?>
        </div>
        <?php endif; ?>
        <div class="ms-auto d-flex gap-2">
            <a href="bestellungen.php?action=view&id=<?= (int)$order['id'] ?>"
               class="btn btn-outline-secondary btn-sm" target="_blank">
                <i class="bi bi-box-arrow-up-right me-1"></i>Bestellungen
            </a>
            <?php if (!empty($order['email'])): ?>
            <a href="index.php?action=search&q=<?= urlencode($order['email']) ?>&field=email"
               class="btn btn-outline-secondary btn-sm" target="_blank">
                <i class="bi bi-person-lines-fill me-1"></i>Mitglied
            </a>
            <?php endif; ?>
        </div>
    </div>

    <!-- ═══════════════════════════════════════════════════════════════════ -->
    <!-- Section 1: Bestellung (z2)                                        -->
    <!-- ═══════════════════════════════════════════════════════════════════ -->
    <?php renderDdSection('z2', 'bi-cart3 text-primary', 'Bestellung (z2)', 1, function () use ($order) {
        $groups = [
            'Identifikation' => ['id', 'identifikation', 'timestamp', 'medium', 'mediumcodierung', 'betrag', 'zahlungsmethode'],
            'Person'         => ['anrede', 'titel', 'vorname', 'nachname', 'email', 'firmaprivat', 'institution'],
            'Adresse'        => ['strasse', 'plz', 'ort', 'land', 'adresszusatz'],
            'Adresse (alt)'  => ['street_alt', 'hausnummer_alt', 'plz_alt', 'ort_alt', 'land_alt'],
            'Mitglied'       => ['mnr', 'anzahlprivate', 'weitere_bestellungen', 'mitgliedchecked'],
            'Bankdaten'      => ['bank', 'blz', 'konto', 'kontoinhaber'],
            'Verarbeitung'   => ['transferred', 'bearbeitet'],
        ];
        ?>
        <div class="row g-0">
        <?php foreach ($groups as $grp => $cols):
            $visible = array_filter($cols, fn($c) => array_key_exists($c, $order));
            if (empty($visible)) continue; ?>
        <div class="col-md-6 p-3" style="border-bottom:1px solid #f0f0f0;border-right:1px solid #f0f0f0;">
            <div class="dd-group-label"><?= e($grp) ?></div>
            <table class="table table-sm mb-0 dd-kv" style="font-size:.81rem;">
            <?php foreach ($visible as $col): ?>
            <tr>
                <th class="border-0 ps-0 py-1"><?= e(ddLabel($col)) ?></th>
                <td class="border-0 py-1">
                <?php if ($col === 'betrag'): ?>
                    <strong><?= $order[$col] !== null ? number_format((float)$order[$col], 2, ',', '.') . ' €' : '—' ?></strong>
                <?php elseif ($col === 'timestamp'): ?>
                    <?= $order[$col] ? e(date('d.m.Y H:i', strtotime($order[$col]))) : '—' ?>
                <?php elseif ($col === 'transferred'): ?>
                    <?= (int)($order[$col] ?? 0) ? '<span class="badge bg-success">Ja</span>' : '<span class="badge bg-secondary">Nein</span>' ?>
                <?php elseif ($col === 'mitgliedchecked'): ?>
                    <?= (int)($order[$col] ?? 0) ? '<span class="badge bg-success">Ja</span>' : '<span class="badge bg-secondary">Nein</span>' ?>
                <?php elseif ($col === 'id'): ?>
                    <code><?= e((string)($order[$col] ?? '')) ?></code>
                <?php else: ?>
                    <?= ddVal((string)($order[$col] ?? '')) ?>
                <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
            </table>
        </div>
        <?php endforeach; ?>
        </div>
    <?php }); ?>

    <!-- ═══════════════════════════════════════════════════════════════════ -->
    <!-- Section 2: Übertragungsstatus (orderstatus)                       -->
    <!-- ═══════════════════════════════════════════════════════════════════ -->
    <?php renderDdSection('orderstatus', 'bi-send-check text-success', 'Übertragungsstatus (orderstatus)', count($sects['orderstatus']), function () use ($sects) {
        if (empty($sects['orderstatus'])) { echo '<div class="dd-empty"><i class="bi bi-inbox me-2"></i>Keine Einträge</div>'; return; }
        ?>
        <ul class="dd-timeline">
        <?php foreach ($sects['orderstatus'] as $s):
            $st  = strtolower((string)($s['status'] ?? ''));
            $cls = match (true) {
                str_contains($st, 'success') || str_contains($st, 'ok') || str_contains($st, 'done') || str_contains($st, 'transferred') => 'tl-ok',
                str_contains($st, 'error')   || str_contains($st, 'fail') => 'tl-err',
                str_contains($st, 'pending') => 'tl-pend',
                default => '',
            };
        ?>
        <li class="<?= $cls ?>">
            <div class="d-flex align-items-start gap-2 flex-wrap">
                <?= ddStatusBadge($s['status'] ?? null) ?>
                <?php if (!empty($s['http_code'])): ?>
                <code class="small text-muted">HTTP&nbsp;<?= e((string)$s['http_code']) ?></code>
                <?php endif; ?>
                <span class="text-muted small ms-auto"><?= e((string)($s['updated_at'] ?? '')) ?></span>
            </div>
            <?php if (!empty($s['error_message'])): ?>
            <div class="text-danger small mt-1 font-monospace"><?= e($s['error_message']) ?></div>
            <?php endif; ?>
        </li>
        <?php endforeach; ?>
        </ul>
    <?php }); ?>

    <!-- ═══════════════════════════════════════════════════════════════════ -->
    <!-- Section 3: Bearbeitungshistorie (z2_changes)                      -->
    <!-- ═══════════════════════════════════════════════════════════════════ -->
    <?php renderDdSection('z2changes', 'bi-clock-history text-warning', 'Bearbeitungshistorie (z2_changes)', count($sects['z2_changes']), function () use ($sects) {
        if (empty($sects['z2_changes'])) { echo '<div class="dd-empty"><i class="bi bi-inbox me-2"></i>Keine Einträge</div>'; return; }
        ?>
        <div class="table-responsive">
        <table class="table table-sm table-hover mb-0" style="font-size:.82rem;">
            <thead class="table-light">
                <tr><th class="ps-3" style="width:60px;">ID</th><th style="width:160px;">Geändert von</th><th>Änderungen</th></tr>
            </thead>
            <tbody>
            <?php foreach ($sects['z2_changes'] as $c): ?>
            <tr>
                <td class="ps-3"><code><?= e((string)($c['id'] ?? '')) ?></code></td>
                <td><?= e((string)($c['changed_by'] ?? '—')) ?></td>
                <td><pre class="mb-0" style="font-size:.74rem;white-space:pre-wrap;max-height:120px;overflow-y:auto;"><?= e((string)($c['changes'] ?? '')) ?></pre></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php }); ?>

    <!-- ═══════════════════════════════════════════════════════════════════ -->
    <!-- Section 4: Shopping-Sessions (shoppingsession)                    -->
    <!-- ═══════════════════════════════════════════════════════════════════ -->
    <?php renderDdSection('shopping', 'bi-bag text-info', 'Shopping-Sessions', count($sects['shopping']), function () use ($sects, $order) {
        $mnr = (string)($order['mnr'] ?? '');
        if (empty($sects['shopping'])) {
            $hint = $mnr === '' ? 'Keine Mitgliedsnr. (mnr) vorhanden — Verknüpfung nicht möglich.' : 'Keine Sessions für Mitgliedsnr. ' . e($mnr) . ' gefunden.';
            echo '<div class="dd-empty"><i class="bi bi-bag me-2"></i>' . $hint . '</div>';
            return;
        }
        $cols = array_keys($sects['shopping'][0]);
        ?>
        <div class="table-responsive">
        <table class="table table-sm table-hover mb-0" style="font-size:.79rem;">
            <thead class="table-light">
                <tr><?php foreach ($cols as $c): ?><th><?= e($c) ?></th><?php endforeach; ?></tr>
            </thead>
            <tbody>
            <?php foreach ($sects['shopping'] as $row): ?>
            <tr><?php foreach ($cols as $c): ?><td class="text-nowrap"><?= e((string)($row[$c] ?? '')) ?></td><?php endforeach; ?></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php }, false); ?>

    <!-- ═══════════════════════════════════════════════════════════════════ -->
    <!-- Section 5: Warenkorb-Artikel (shopping_item)                      -->
    <!-- ═══════════════════════════════════════════════════════════════════ -->
    <?php renderDdSection('items', 'bi-list-ul text-secondary', 'Warenkorb-Artikel', count($sects['items']), function () use ($sects) {
        if (empty($sects['items'])) { echo '<div class="dd-empty"><i class="bi bi-inbox me-2"></i>Keine Artikel gefunden</div>'; return; }
        $cols = array_keys($sects['items'][0]);
        ?>
        <div class="table-responsive">
        <table class="table table-sm table-hover mb-0" style="font-size:.79rem;">
            <thead class="table-light">
                <tr><?php foreach ($cols as $c): ?><th><?= e($c) ?></th><?php endforeach; ?></tr>
            </thead>
            <tbody>
            <?php foreach ($sects['items'] as $row): ?>
            <tr><?php foreach ($cols as $c): ?><td><?= e((string)($row[$c] ?? '')) ?></td><?php endforeach; ?></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php }, false); ?>

    <!-- ═══════════════════════════════════════════════════════════════════ -->
    <!-- Section 6: Versendete E-Mails (mailer)                            -->
    <!-- ═══════════════════════════════════════════════════════════════════ -->
    <?php renderDdSection('mailer', 'bi-envelope-check text-danger', 'Versendete E-Mails (mailer)', count($sects['mailer']), function () use ($sects) {
        if (empty($sects['mailer'])) { echo '<div class="dd-empty"><i class="bi bi-envelope me-2"></i>Keine E-Mails gefunden</div>'; return; }
        ?>
        <div class="table-responsive">
        <table class="table table-sm table-hover mb-0" style="font-size:.82rem;">
            <thead class="table-light">
                <tr>
                    <th class="ps-3" style="width:130px;">Datum</th>
                    <th>Betreff</th>
                    <th style="width:220px;">SMTP-Antwort</th>
                    <th style="width:44px;"></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($sects['mailer'] as $i => $m): ?>
            <tr>
                <td class="ps-3 text-muted text-nowrap"><?= e((string)($m['timestamp'] ?? '')) ?></td>
                <td><?= e((string)($m['subject'] ?? '')) ?></td>
                <td class="small text-muted text-truncate" style="max-width:220px;" title="<?= e((string)($m['smtp_response'] ?? '')) ?>">
                    <?= e((string)($m['smtp_response'] ?? '')) ?>
                </td>
                <td>
                    <button class="btn btn-outline-secondary btn-sm py-0 px-1" type="button"
                            data-bs-toggle="collapse" data-bs-target="#mail-body-<?= $i ?>"
                            title="E-Mail anzeigen">
                        <i class="bi bi-eye" style="font-size:.75rem;"></i>
                    </button>
                </td>
            </tr>
            <tr>
                <td colspan="4" class="p-0 border-0">
                    <div class="collapse" id="mail-body-<?= $i ?>">
                        <div class="p-2">
                        <?php
                            $cnt = (string)($m['content'] ?? '');
                            $isHtml = str_contains(strtolower($cnt), '<html') || str_contains($cnt, '<div') || str_contains($cnt, '<p>');
                            if ($isHtml):
                        ?>
                        <iframe class="mail-frame" srcdoc="<?= htmlspecialchars($cnt, ENT_QUOTES) ?>"></iframe>
                        <?php else: ?>
                        <pre style="font-size:.75rem;white-space:pre-wrap;max-height:280px;overflow-y:auto;background:#f8f9fa;padding:.5rem;border-radius:6px;border:1px solid #dee2e6;"><?= e($cnt) ?></pre>
                        <?php endif; ?>
                        </div>
                    </div>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php }); ?>

    <?php endif; // order found ?>
    <?php
    layoutEnd();
}
