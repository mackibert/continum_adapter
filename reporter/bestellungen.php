<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/lib/order_transfer_status.php';
requireModule('bestellungen');
require_once __DIR__ . '/layout.php';

const ORD_TABLE    = 'z2';
const ORD_STATUS   = 'orderstatus';
const ORD_PER_PAGE = 50;
const ORD_SORT_WL  = ['id', 'timestamp', 'nachname', 'email', 'betrag', 'zahlungsmethode', 'medium'];
const ORD_SEARCH_COLS = ['email', 'vorname', 'nachname', 'identifikation', 'ort', 'plz', 'medium', 'mnr'];

// Bezahlartikel: fest benannte kostenpflichtige Prämien (gegen z2.medium via LIKE geprüft,
// unabhängig von der ## / Anführungszeichen-Schreibweise im gepflegten Medium-Text).
const ORD_PAID_ARTICLE_PATTERNS = [
    'Kochen fürs Herz',
    'Mediterrane Küche',
    'Orgelmusik: Herztöne',
];

$action = $_GET['action'] ?? 'list';
if ($action === 'view') { handleOrderView(); exit; }
if ($action === 'edit') { handleOrderEdit(); exit; }
if ($action === 'save' && $_SERVER['REQUEST_METHOD'] === 'POST') { handleOrderSave(); exit; }
if (in_array($action,['push','push_group'],true)) { http_response_code(410); header('Content-Type: application/json'); echo json_encode(['error'=>'Übertragungen bitte im Bereich BC-Übertragung starten.']); exit; }
if ($action === 'status_history') { handleOrderStatusHistory(); exit; }
if ($action === 'resend_mail' && $_SERVER['REQUEST_METHOD'] === 'POST') { handleOrderResendMail(); exit; }
handleOrderList();

// ============================================================
// HELPERS
// ============================================================

function ordColLabel(string $col): string
{
    static $map = [
        'id'                   => 'ID',
        'adresszusatz'         => 'Adresszusatz',
        'anrede'               => 'Anrede',
        'anzahlprivate'        => 'Anzahl Privat',
        'bank'                 => 'Bank',
        'bearbeitet'           => 'Bearbeitet',
        'betrag'               => 'Betrag',
        'blz'                  => 'BLZ',
        'email'                => 'E-Mail',
        'firmaprivat'          => 'Firma / Privat',
        'identifikation'       => 'Identifikation',
        'institution'          => 'Institution',
        'konto'                => 'Konto',
        'kontoinhaber'         => 'Kontoinhaber',
        'land'                 => 'Land',
        'medium'               => 'Medium',
        'mediumcodierung'      => 'Medium-Codierung',
        'mitgliedchecked'      => 'Mitglied geprüft',
        'nachname'             => 'Nachname',
        'ort'                  => 'Ort',
        'plz'                  => 'PLZ',
        'strasse'              => 'Straße',
        'timestamp'            => 'Datum',
        'titel'                => 'Titel',
        'vorname'              => 'Vorname',
        'weitere_bestellungen' => 'Weitere Bestellungen',
        'zahlungsmethode'      => 'Zahlungsmethode',
        'transferred'          => 'Übertragen',
        'mnr'                  => 'Mitglieds-Nr.',
        'street_alt'           => 'Straße (alt)',
        'city_alt'             => 'Stadt (alt)',
        'land_altdc                           d'             => 'Land (alt)',
        'ort_alt'              => 'Ort (alt)',
        'strasse_alt'          => 'Straße (alt)',
        'plz_al         2d  t'              => 'PLZ (alt)',
        'hausnummer_alt'       => 'Hausnummer (alt)',
    ];
    return $map[$col] ?? $col;
}

function ordBetrag(?float $v): string
{
    if ($v === null || $v == 0.0) return '—';
    return number_format($v, 2, ',', '.') . ' €';
}

/**
 * SQL-Fragment + gebundene Parameter, die per Spalte (z.B. "z.medium") prüfen, ob sie
 * eine der fest benannten Bezahlartikel-Bezeichnungen enthält (case-insensitive LIKE).
 *
 * @return array{0: string, 1: array<string,string>}
 */
function ordPaidArticleMatchSql(string $col): array
{
    $clauses = [];
    $params  = [];
    foreach (ORD_PAID_ARTICLE_PATTERNS as $i => $pattern) {
        $clauses[]              = "LOWER({$col}) LIKE :paidpat{$i}";
        $params[":paidpat{$i}"] = '%' . strtolower($pattern) . '%';
    }
    return [implode(' OR ', $clauses), $params];
}

/** Prüft einen einzelnen Medium-Text (PHP-seitig, z.B. für bereits geladene Zeilen) gegen ORD_PAID_ARTICLE_PATTERNS. */
function ordIsPaidArticleName(?string $medium): bool
{
    $medium = strtolower((string)$medium);
    if ($medium === '') return false;
    foreach (ORD_PAID_ARTICLE_PATTERNS as $pattern) {
        if (str_contains($medium, strtolower($pattern))) return true;
    }
    return false;
}

function ordStatusBadge(?string $status): string
{
    if ($status === null || $status === '') {
        return '<span class="badge bg-secondary" style="font-size:.7rem;">—</span>';
    }
    // Statuswerte tragen teils einen Suffix (z.B. "error 401", "error retry_range"),
    // daher Präfix-Abgleich statt exaktem Match.
    $s = strtolower(trim($status));

    // Sonderfall: fehlendes Medium→Artikel-Mapping (vom Order-Sync als "error item_id"
    // geschrieben). Eigener Badge-Text + orange Farbe, damit dieser Daten-/Mapping-Fehler
    // sich klar von echten Übertragungsfehlern (rot) abhebt.
    if (str_starts_with($s, 'error item_id') || $s === 'error item' || str_contains($s, 'item_id')) {
        return '<span class="badge" style="font-size:.7rem;background:#fd7e14;color:#fff;" '
             . 'title="' . e($status) . '"><i class="bi bi-box-seam me-1"></i>Artikel fehlt</span>';
    }

    if (str_starts_with($s, 'error') || $s === 'failed' || $s === 'failure') {
        $class = 'bg-danger';
    } else {
        $class = match ($s) {
            'success', 'ok', 'transferred', 'done', 'sent' => 'bg-success',
            'queued', 'transmitting', 'retry'              => 'bg-info text-dark',
            'pending'                                       => 'bg-warning text-dark',
            default                                         => 'bg-secondary',
        };
    }
    return '<span class="badge ' . $class . '" style="font-size:.7rem;">' . e($status) . '</span>';
}

/**
 * Navision-Spalte: zeigt den HTTP-Status des zugeordneten (neuesten) orderstatus.
 * Ohne HTTP-Code (z.B. queued/transmitting/pending) wird ersatzweise der Status-Text gezeigt.
 *
 * @param array{http:?int, status:string}|null $nav
 */
function ordNavCell(?array $nav): string
{
    if ($nav === null) {
        return '<span class="badge bg-secondary" style="font-size:.7rem;">—</span>';
    }
    if (isset($nav['total'])) return orderTransferBadge($nav);
    $http = $nav['http'] ?? null;
    if ($http !== null) {
        $cls = ($http >= 200 && $http < 300) ? 'bg-success' : 'bg-danger';
        return '<span class="badge ' . $cls . '" style="font-size:.72rem;" title="' . e((string)($nav['status'] ?? '')) . '">'
             . (int)$http . '</span>';
    }
    return ordStatusBadge((string)($nav['status'] ?? ''));
}

function ordVal(?string $v): string
{
    if ($v === null || $v === '') return '<em class="text-muted">—</em>';
    return e($v);
}

function ordMailReturnUrl(): string
{
    $url = trim((string)($_POST['return_url'] ?? ''));
    if ($url === '' || !str_starts_with($url, 'bestellungen.php')) {
        return 'bestellungen.php';
    }
    return $url;
}

function ordLoadMailRows(PDO $db, array $order): array
{
    $ident = trim((string)($order['identifikation'] ?? ''));
    if ($ident !== '') {
        $st = $db->prepare(
            "SELECT id, identifikation, vorname, nachname, email, medium, mediumcodierung, anzahlprivate, betrag
             FROM `" . ORD_TABLE . "`
             WHERE identifikation = :idf
             ORDER BY id ASC"
        );
        $st->execute([':idf' => $ident]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($rows)) return $rows;
    }

    return [[
        'id'             => $order['id'] ?? null,
        'identifikation' => $order['identifikation'] ?? '',
        'vorname'        => $order['vorname'] ?? '',
        'nachname'       => $order['nachname'] ?? '',
        'email'          => $order['email'] ?? '',
        'medium'         => $order['medium'] ?? '',
        'mediumcodierung'=> $order['mediumcodierung'] ?? '',
        'anzahlprivate'  => $order['anzahlprivate'] ?? 1,
        'betrag'         => $order['betrag'] ?? 0,
    ]];
}

/**
 * Baut den {{BASKET}}-Inhalt fuer die Bestellbestaetigung.
 *
 * Einfache Positionsliste, eine Zeile je Artikel im Format "{Anzahl}x {Medium}"
 * (wie im Original-Bestell-Mail-Layout), ohne Tabelle/Preis-Spalten.
 *
 * @param array<int, array{name:string,item_id:string,qty:int,line:float}> $lineItems
 */
function ordBuildBasketHtml(array $lineItems, float $sum): string
{
    $lines = [];
    foreach ($lineItems as $entry) {
        $name = trim((string)($entry['name'] ?? 'Artikel'));
        if ($name === '') $name = 'Artikel';
        $qty  = max(1, (int)($entry['qty'] ?? 1));
        $lines[] = '&nbsp;' . $qty . 'x ' . e($name);
    }
    if (empty($lines)) {
        $lines[] = '&nbsp;Keine Positionen vorhanden.';
    }
    // Zusaetzliche Leerzeile zwischen letztem Artikel und Lieferadresse
    return implode('<br />', $lines) . '<br />';
}

function ordBuildConfirmationMail(array $order, array $rows): array
{
    $ident = trim((string)($order['identifikation'] ?? ''));
    if ($ident === '') {
        $ident = 'MANUELL-' . (int)($order['id'] ?? 0);
    }

    $recipient = '';
    foreach ($rows as $r) {
        $candidate = trim((string)($r['email'] ?? ''));
        if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
            $recipient = $candidate;
            break;
        }
    }
    if ($recipient === '') {
        throw new RuntimeException('Keine gueltige Empfaenger-E-Mail in der Bestellung gefunden.');
    }

    $fullName = trim(((string)($order['vorname'] ?? '')) . ' ' . ((string)($order['nachname'] ?? '')));
    if ($fullName === '') {
        foreach ($rows as $r) {
            $n = trim(((string)($r['vorname'] ?? '')) . ' ' . ((string)($r['nachname'] ?? '')));
            if ($n !== '') {
                $fullName = $n;
                break;
            }
        }
    }
    if ($fullName === '') {
        $fullName = $recipient;
    }

    $lineItems = [];
    $sum = 0.0;
    foreach ($rows as $r) {
        $qty = max(1, (int)($r['anzahlprivate'] ?? 1));
        $name = trim((string)($r['medium'] ?? 'Artikel'));
        if ($name === '') $name = 'Artikel';
        $itemId = trim((string)($r['mediumcodierung'] ?? ''));
        $line = round((float)($r['betrag'] ?? 0), 2);
        $sum += $line;
        $lineItems[] = [
            'name' => $name,
            'item_id' => $itemId,
            'qty' => $qty,
            'line' => $line,
        ];
    }

    $anrede = trim((string)($order['anrede'] ?? ''));
    $titel = trim((string)($order['titel'] ?? ''));
    $vorname = trim((string)($order['vorname'] ?? ''));
    $nachname = trim((string)($order['nachname'] ?? ''));
    $nameLine = trim(implode(' ', array_filter([$anrede, $titel, $vorname, $nachname], static fn($v) => $v !== '')));
    if ($nameLine === '') {
        $nameLine = $fullName;
    }

    $addrParts = [];
    if ($nameLine !== '') $addrParts[] = e($nameLine);
    $street = trim((string)($order['strasse'] ?? ''));
    if ($street !== '') $addrParts[] = e($street);
    $cityLine = trim((string)($order['plz'] ?? '') . ' ' . (string)($order['ort'] ?? ''));
    if ($cityLine !== '') $addrParts[] = e($cityLine);
    $country = trim((string)($order['land'] ?? ''));
    if ($country !== '') $addrParts[] = e($country);
    if ($recipient !== '') $addrParts[] = e($recipient);
    $userBlock = implode('<br />', $addrParts);

    $paymentMethod = trim((string)($order['zahlungsmethode'] ?? ''));
    if ($paymentMethod === '') {
        foreach ($rows as $r) {
            $candidatePm = trim((string)($r['zahlungsmethode'] ?? ''));
            if ($candidatePm !== '') {
                $paymentMethod = $candidatePm;
                break;
            }
        }
    }

    $subject = 'Bestellbestaetigung ' . $ident;
    $html = buildOrderConfirmationHtml($fullName, $ident, $lineItems, $sum, [
        'salutation' => $nameLine,
        'title' => 'Lieferadresse',
        'user' => $userBlock,
        'payment_method' => $paymentMethod,
    ]);

    return [
        'recipient' => $recipient,
        'subject' => $subject,
        'html' => $html,
        'ident' => $ident,
    ];
}

// ============================================================
// HANDLERS
// ============================================================

function handleOrderList(): void
{
    $q    = trim($_GET['q'] ?? '');
    $page = max(1, (int)($_GET['page'] ?? 1));
    $sort = in_array($_GET['sort'] ?? '', ORD_SORT_WL, true) ? $_GET['sort'] : 'id';
    $dir  = strtoupper($_GET['dir'] ?? 'DESC') === 'ASC' ? 'ASC' : 'DESC';
    // Bezahlartikel-Filter: 1 = nur Bestellungen mit mind. einer der fest benannten
    // Bezahlartikel-Positionen (ORD_PAID_ARTICLE_PATTERNS), 0 = nur ohne diese
    $paid = in_array($_GET['paid'] ?? '', ['1', '0'], true) ? $_GET['paid'] : '';

    try {
        $db = getDb();
    } catch (Throwable $e) {
        renderOrdError('Datenbankverbindung fehlgeschlagen: ' . $e->getMessage());
        return;
    }

    [$where, $params]       = ordBuildWhere($q);
    [$paidExpr, $paidParams] = ordPaidArticleMatchSql('z.medium');
    $offset = ($page - 1) * ORD_PER_PAGE;
    $havingParts = [];
    $filterParams = [];
    if ($paid === '1') $havingParts[] = 'paid_line_count > 0';
    elseif ($paid === '0') $havingParts[] = 'paid_line_count = 0';
    $having = $havingParts ? 'HAVING ' . implode(' AND ', $havingParts) : '';

    try {
        $sql = "SELECT SQL_CALC_FOUND_ROWS
                    z.identifikation,
                    COALESCE(z.identifikation, '__null__') AS idf_key,
                    MIN(z.id)              AS first_id,
                    COUNT(*)               AS line_count,
                    MIN(z.vorname)         AS vorname,
                    MIN(z.nachname)        AS nachname,
                    MIN(z.email)           AS email,
                    MIN(z.mnr)             AS mnr,
                    SUM(z.betrag)          AS total_betrag,
                    SUM(CASE WHEN {$paidExpr} THEN 1 ELSE 0 END) AS paid_line_count,
                    MIN(z.zahlungsmethode) AS zahlungsmethode,
                    MIN(z.medium)          AS medium,
                    MIN(z.timestamp)       AS timestamp
                FROM `" . ORD_TABLE . "` z
                {$where}
                GROUP BY z.identifikation
                {$having}
                ORDER BY MIN(z.`{$sort}`) {$dir}
                LIMIT " . ORD_PER_PAGE . " OFFSET {$offset}";
        $stmt = $db->prepare($sql);
        $stmt->execute(array_merge($params, $paidParams, $filterParams));
        $groups = $stmt->fetchAll();

        // FOUND_ROWS muss direkt folgen; SQL_CALC_FOUND_ROWS verarbeitet auch Gruppen außerhalb der Seite.
        $total      = (int)$db->query("SELECT FOUND_ROWS()")->fetchColumn();
        $totalPages = max(1, (int)ceil($total / ORD_PER_PAGE));
        $page       = min($page, $totalPages);

        $navInfoByIdf=orderTransferStates($db,array_column($groups,'identifikation'));

        // Einzelzeilen für die aktuelle Seite — zwei Queries statt N+1
        $lines = [];
        if (!empty($groups)) {
            $idfs    = array_values(array_filter(array_column($groups, 'identifikation'), static fn($idf) => $idf !== null));
            $hasNull = count($idfs) < count($groups);

            if (!empty($idfs)) {
                $ph    = implode(',', array_fill(0, count($idfs), '?'));
                $lstmt = $db->prepare(
                    "SELECT id, identifikation, vorname, nachname, betrag, zahlungsmethode, medium, timestamp
                     FROM `" . ORD_TABLE . "` WHERE identifikation IN ({$ph}) ORDER BY id ASC"
                );
                $lstmt->execute($idfs);
                foreach ($lstmt->fetchAll() as $line) {
                    $lines[$line['identifikation']][] = $line;
                }
            }
            if ($hasNull) {
                $lstmt = $db->prepare(
                    "SELECT id, identifikation, vorname, nachname, betrag, zahlungsmethode, medium, timestamp
                     FROM `" . ORD_TABLE . "` WHERE identifikation IS NULL ORDER BY id ASC LIMIT 500"
                );
                $lstmt->execute();
                foreach ($lstmt->fetchAll() as $line) {
                    $lines['__null__'][] = $line;
                }
            }
        }
    } catch (Throwable $e) {
        renderOrdError('Datenbankfehler: ' . $e->getMessage());
        return;
    }

    renderOrdList($groups, $lines, $navInfoByIdf, $total, $page, $totalPages, $q, $sort, $dir, $paid);
}

function handleOrderView(): void
{
    $id = (int)($_GET['id'] ?? 0);
    if ($id <= 0) { header('Location: bestellungen.php'); exit; }

    try {
        $db   = getDb();
        $stmt = $db->prepare("SELECT * FROM `" . ORD_TABLE . "` WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $id]);
        $order = $stmt->fetch();

        if (!$order) { renderOrdError('Bestellung nicht gefunden.'); return; }

        $stmt2 = $db->prepare(
            "SELECT * FROM `" . ORD_STATUS . "`
             WHERE identifikation = :idf
             ORDER BY id DESC"
        );
        $stmt2->execute([':idf' => $order['identifikation']]);
        $statuses = $stmt2->fetchAll();

        $changeLogs = [];
        try {
            $stmt3 = $db->prepare(
                "SELECT * FROM `z2_changes` WHERE order_id = :oid ORDER BY id DESC"
            );
            $stmt3->execute([':oid' => $id]);
            $changeLogs = $stmt3->fetchAll();
        } catch (Throwable) {
            // Tabelle existiert noch nicht — kein Fehler
        }
    } catch (Throwable $e) {
        renderOrdError('Datenbankfehler: ' . $e->getMessage());
        return;
    }

    renderOrdView($order, $statuses, $changeLogs);
}

function handleOrderEdit(): void
{
    $id = (int)($_GET['id'] ?? 0);
    if ($id <= 0) { header('Location: bestellungen.php'); exit; }

    try {
        $db   = getDb();
        $stmt = $db->prepare("SELECT * FROM `" . ORD_TABLE . "` WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $id]);
        $order = $stmt->fetch();
        if (!$order) { renderOrdError('Bestellung nicht gefunden.'); return; }
    } catch (Throwable $e) {
        renderOrdError('Datenbankfehler: ' . $e->getMessage());
        return;
    }

    renderOrdEdit($order);
}

function handleOrderSave(): void
{
    if (!verifyCsrf()) { http_response_code(403); exit('CSRF'); }
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) { header('Location: bestellungen.php'); exit; }

    $editFields = [
        'anrede', 'titel', 'vorname', 'nachname', 'email',
        'adresszusatz', 'institution', 'firmaprivat', 'mnr',
        'strasse', 'plz', 'ort', 'land',
        'street_alt', 'plz_alt', 'ort_alt', 'land_alt',
        'betrag', 'zahlungsmethode', 'medium', 'mediumcodierung',
        'anzahlprivate', 'weitere_bestellungen', 'bearbeitet',
        'mitgliedchecked', 'transferred',
        'bank', 'blz', 'konto', 'kontoinhaber',
    ];

    $set    = [];
    $params = [':id' => $id];
    foreach ($editFields as $f) {
        $val = isset($_POST[$f]) ? trim($_POST[$f]) : '';
        if ($f === 'betrag') {
            $params[":$f"] = ($val !== '') ? (float)str_replace(',', '.', $val) : null;
        } else {
            $params[":$f"] = ($val !== '') ? $val : null;
        }
        $set[] = "`{$f}` = :{$f}";
    }

    // Bankdaten löschen wenn Zahlungsmethode VORKASSE
    if (strtoupper(trim((string)($params[':zahlungsmethode'] ?? ''))) === 'VORKASSE') {
        foreach (['bank', 'blz', 'konto', 'kontoinhaber'] as $bf) {
            $params[":{$bf}"] = null;
        }
    }

    try {
        $db = getDb();

        // Aktuellen Stand vor dem Update laden (für Diff)
        $oldStmt = $db->prepare("SELECT * FROM `" . ORD_TABLE . "` WHERE id = :id LIMIT 1");
        $oldStmt->execute([':id' => $id]);
        $oldRow = $oldStmt->fetch() ?: [];

        $stmt = $db->prepare("UPDATE `" . ORD_TABLE . "` SET " . implode(', ', $set) . " WHERE id = :id");
        $stmt->execute($params);

        // Änderungen berechnen und loggen
        $diff = [];
        foreach ($editFields as $f) {
            $oldVal = isset($oldRow[$f]) ? (string)$oldRow[$f] : '';
            $newVal = ($params[":{$f}"] !== null) ? (string)$params[":{$f}"] : '';
            if ($oldVal !== $newVal) {
                $diff[] = [
                    'field' => $f,
                    'label' => ordColLabel($f),
                    'from'  => $oldVal,
                    'to'    => $newVal,
                ];
            }
        }
        if (!empty($diff)) {
            ordLogChanges($db, $id, $diff);
        }
    } catch (Throwable $e) {
        renderOrdError('Fehler beim Speichern: ' . $e->getMessage());
        return;
    }

    header('Location: bestellungen.php?action=view&id=' . $id . '&saved=1');
    exit;
}

function ordFetchStatusHistory(PDO $db, string $idf): array
{
    $st = $db->prepare(
        "SELECT id, order_id, status, http_code, error_message, created_at, updated_at
         FROM `" . ORD_STATUS . "`
         WHERE identifikation = :idf
         ORDER BY id DESC
         LIMIT 200"
    );
    $st->execute([':idf' => $idf]);
    return array_map(static function (array $r): array {
        return [
            'id'            => (int)$r['id'],
            'order_id'      => (int)$r['order_id'],
            'status'        => (string)$r['status'],
            'http_code'     => $r['http_code'] !== null ? (int)$r['http_code'] : null,
            'error_message' => $r['error_message'] !== null ? mb_substr((string)$r['error_message'], 0, 300) : null,
            'created_at'    => $r['created_at'],
            'updated_at'    => $r['updated_at'],
        ];
    }, $st->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Ermittelt den CLI-PHP-Pfad für den order.php-Subprozess (analog ordersync.php).
 */
function handleOrderStatusHistory(): void
{
    header('Content-Type: application/json; charset=utf-8');
    $idf = trim((string)($_GET['idf'] ?? ''));
    if ($idf === '') { echo json_encode(['ok' => false, 'error' => 'Keine Identifikation']); exit; }
    try {
        $db = getDb();
        echo json_encode(['ok' => true, 'identifikation' => $idf, 'history' => ordFetchStatusHistory($db, $idf)], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

function handleOrderResendMail(): void
{
    if (!verifyCsrf()) {
        setFlash('danger', 'Ungueltiges CSRF-Token.');
        header('Location: ' . ordMailReturnUrl());
        exit;
    }

    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        setFlash('danger', 'Keine gueltige Bestell-ID uebergeben.');
        header('Location: ' . ordMailReturnUrl());
        exit;
    }

    try {
        $db = getDb();
        $st = $db->prepare("SELECT * FROM `" . ORD_TABLE . "` WHERE id = :id LIMIT 1");
        $st->execute([':id' => $id]);
        $order = $st->fetch(PDO::FETCH_ASSOC);
        if (!$order) {
            setFlash('danger', 'Bestellung nicht gefunden.');
            header('Location: ' . ordMailReturnUrl());
            exit;
        }

        $rows = ordLoadMailRows($db, $order);

        // Empfaenger ermitteln (erste gueltige E-Mail aus den Positionen)
        $recipient = '';
        foreach ($rows as $r) {
            $cand = trim((string)($r['email'] ?? ''));
            if ($cand !== '' && filter_var($cand, FILTER_VALIDATE_EMAIL)) {
                $recipient = $cand;
                break;
            }
        }
        if ($recipient === '') {
            throw new RuntimeException('Keine gueltige Empfaenger-E-Mail in der Bestellung gefunden.');
        }

        // Bestellnummer / Ident
        $ident = trim((string)($order['identifikation'] ?? ''));
        if ($ident === '') {
            $ident = 'MANUELL-' . (int)($order['id'] ?? 0);
        }

        // Anrede-Zeile fuer {{ANREDE}}
        $anrede   = trim((string)($order['anrede'] ?? ''));
        $titel    = trim((string)($order['titel'] ?? ''));
        $vorname  = trim((string)($order['vorname'] ?? ''));
        $nachname = trim((string)($order['nachname'] ?? ''));
        $nameLine = trim(implode(' ', array_filter([$anrede, $titel, $vorname, $nachname], static fn($v) => $v !== '')));
        if ($nameLine === '') {
            $nameLine = $recipient;
        }

        // Adressblock fuer {{USER}}
        $addrParts = [e($nameLine)];
        $street = trim((string)($order['strasse'] ?? ''));
        if ($street !== '') $addrParts[] = e($street);
        $cityLine = trim((string)($order['plz'] ?? '') . ' ' . (string)($order['ort'] ?? ''));
        if ($cityLine !== '') $addrParts[] = e($cityLine);
        $country = trim((string)($order['land'] ?? ''));
        if ($country !== '') $addrParts[] = e($country);
        $addrParts[] = e($recipient);
        $userBlock = implode('<br />', $addrParts);

        // Positionen + Summe fuer {{BASKET}}
        $lineItems = [];
        $sum = 0.0;
        foreach ($rows as $r) {
            $qty  = max(1, (int)($r['anzahlprivate'] ?? 1));
            $name = trim((string)($r['medium'] ?? 'Artikel'));
            if ($name === '') $name = 'Artikel';
            $itemId = trim((string)($r['mediumcodierung'] ?? ''));
            $line   = round((float)($r['betrag'] ?? 0), 2);
            $sum   += $line;
            $lineItems[] = ['name' => $name, 'item_id' => $itemId, 'qty' => $qty, 'line' => $line];
        }
        $basketHtml = ordBuildBasketHtml($lineItems, $sum);

        // Zahlungsart auf die von MailController erwarteten Werte mappen
        $pmRaw = strtoupper(trim((string)($order['zahlungsmethode'] ?? '')));
        if ($pmRaw === '') {
            foreach ($rows as $r) {
                $c = strtoupper(trim((string)($r['zahlungsmethode'] ?? '')));
                if ($c !== '') { $pmRaw = $c; break; }
            }
        }
        if ($pmRaw === 'LASTDEB' || $pmRaw === 'LASTSCHRIFT' || $pmRaw === 'LAST') {
            $paymentMode = 'Lastschrift';
        } elseif ($pmRaw === '') {
            $paymentMode = '';
        } else {
            $paymentMode = 'Vorkasse';
        }

        // Summe als Flag-String: exakt "0.0" loest den Kostenfrei-Zweig aus
        $summeStr = ($sum <= 0.0) ? '0.0' : number_format($sum, 2, '.', '');
        $kosten   = '<b>Gesamtbetrag: ' . number_format($sum, 2, ',', '.') . ' EUR</b><br/>';

        $source = 'bestellungen/resend_mail | ' . ($_SESSION['admin_user'] ?? 'admin')
            . ' | id:' . $id . ' | ident:' . $ident;

        $mc = new MailController($db, $source);
        $ok = $mc->orderMailFull(
            $recipient,
            e($nameLine),
            $userBlock,
            $basketHtml,
            e($ident),
            $paymentMode,
            $summeStr,
            $kosten
        );

        if ($ok) {
            setFlash('success', 'Bestellbestaetigung wurde erneut an ' . $recipient . ' gesendet.');
        } else {
            $errs = $mc->getErrors();
            $msg = !empty($errs) ? implode('; ', $errs) : 'SMTP-Versand fehlgeschlagen.';
            setFlash('danger', 'Bestellbestaetigung konnte nicht gesendet werden: ' . $msg);
        }
    } catch (Throwable $e) {
        setFlash('danger', 'Erneutes Senden fehlgeschlagen: ' . $e->getMessage());
    }

    header('Location: ' . ordMailReturnUrl());
    exit;
}

function ordLogChanges(PDO $db, int $orderId, array $diff): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS `z2_changes` (
        `id`         INT AUTO_INCREMENT PRIMARY KEY,
        `order_id`   INT NOT NULL,
        `changed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `changed_by` VARCHAR(255) NOT NULL DEFAULT '',
        `changes`    TEXT NOT NULL,
        INDEX `idx_z2ch_order` (`order_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $stmt = $db->prepare(
        "INSERT INTO `z2_changes` (`order_id`, `changed_by`, `changes`) VALUES (:oid, :by, :ch)"
    );
    $stmt->execute([
        ':oid' => $orderId,
        ':by'  => $_SESSION['admin_user'] ?? 'System',
        ':ch'  => json_encode($diff, JSON_UNESCAPED_UNICODE),
    ]);
}

// ============================================================
// SQL HELPERS
// ============================================================

function ordBuildWhere(string $q): array
{
    if ($q === '') return ['', []];
    $parts  = [];
    $params = [];
    foreach (ORD_SEARCH_COLS as $i => $col) {
        $parts[]          = "LOWER(z.`{$col}`) LIKE :q{$i}";
        $params[":q{$i}"] = '%' . strtolower($q) . '%';
    }
    return ['WHERE (' . implode(' OR ', $parts) . ')', $params];
}

function ordSortUrl(string $col, string $cur, string $curDir, string $q, string $paid = '', string $navStatusKey = ''): string
{
    $dir = ($col === $cur && $curDir === 'DESC') ? 'ASC' : 'DESC';
    return 'bestellungen.php?q=' . urlencode($q) . '&sort=' . urlencode($col) . '&dir=' . $dir
         . ($paid !== '' ? '&paid=' . urlencode($paid) : '')
         . ($navStatusKey !== '' ? '&nav_status_key=' . urlencode($navStatusKey) : '');
}

function ordSortIcon(string $col, string $cur, string $dir): string
{
    if ($col !== $cur) return '';
    return ' <i class="bi ' . ($dir === 'ASC' ? 'bi-sort-up' : 'bi-sort-down') . '"></i>';
}

// ============================================================
// ERROR PAGE
// ============================================================

function renderOrdError(string $msg): void
{
    layoutStart('Bestellungen', 'bestellungen', 'bestellungen');
    ?>
    <div class="alert alert-danger d-flex align-items-center gap-2">
        <i class="bi bi-exclamation-triangle-fill"></i><?= e($msg) ?>
    </div>
    <?php
    layoutEnd();
}

// ============================================================
// LIST VIEW
// ============================================================

function renderOrdList(array $groups, array $lines, array $navInfoByIdf, int $total, int $page, int $totalPages, string $q, string $sort, string $dir, string $paid = ''): void
{
    layoutStart('Bestellungen', 'bestellungen', 'bestellungen');
    $csrf = csrfToken();
    $returnUrl = 'bestellungen.php?q=' . urlencode($q) . '&sort=' . urlencode($sort) . '&dir=' . urlencode($dir)
               . ($paid !== '' ? '&paid=' . urlencode($paid) : '')
               . '&page=' . (int)$page;
    ?>
    <style>
        .ord-paid-row { box-shadow: inset 3px 0 0 #C8001A; background: #fff5f6; }
        .ord-paid-row:hover { background: #fde9eb; }
    </style>
    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <span class="text-muted"><?= number_format($total, 0, ',', '.') ?> Bestellungen</span>
        <a href="bestellungen_live.php" class="btn btn-outline-primary btn-sm"><i class="bi bi-activity me-1"></i>Live-Übersicht</a>
        <form method="get" action="bestellungen.php" class="d-flex gap-2 flex-wrap">

            <input type="text" name="q" value="<?= e($q) ?>"
                   class="form-control form-control-sm" style="min-width:280px;"
                   placeholder="Suche nach Name, E-Mail, Identifikation, Ort…" autocomplete="off">
            <select name="paid" class="form-select form-select-sm" style="width:auto;" onchange="this.form.submit()" title="Nach Bezahlartikeln filtern">
                <option value="" <?= $paid === '' ? 'selected' : '' ?>>Alle Bestellungen</option>
                <option value="1" <?= $paid === '1' ? 'selected' : '' ?>>Nur mit Bezahlartikel</option>
                <option value="0" <?= $paid === '0' ? 'selected' : '' ?>>Nur kostenlose Artikel</option>
            </select>
            <button class="btn btn-primary btn-sm" type="submit"><i class="bi bi-search"></i></button>
            <?php if ($q !== '' || $paid !== ''): ?>
            <a href="bestellungen.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-x-lg"></i></a>
            <?php endif; ?>
        </form>
    </div>

    <div class="card">
        <div class="card-body p-0">
            <div class="table-responsive">
            <table class="table table-sm mb-0" style="border-collapse:collapse;">
                <thead>
                    <tr>
                        <th class="ps-3" style="width:1.8rem;"></th>
                        <th>
                            <a href="<?= ordSortUrl('nachname', $sort, $dir, $q, $paid, '') ?>" class="text-decoration-none text-muted">
                                Name<?= ordSortIcon('nachname', $sort, $dir) ?>
                            </a>
                        </th>
                        <th>
                            <a href="<?= ordSortUrl('email', $sort, $dir, $q, $paid, '') ?>" class="text-decoration-none text-muted">
                                E-Mail<?= ordSortIcon('email', $sort, $dir) ?>
                            </a>
                        </th>
                        <th>Identifikation</th>
                        <th>
                            <a href="<?= ordSortUrl('betrag', $sort, $dir, $q, $paid, '') ?>" class="text-decoration-none text-muted">
                                Betrag<?= ordSortIcon('betrag', $sort, $dir) ?>
                            </a>
                        </th>
                        <th>
                            <a href="<?= ordSortUrl('medium', $sort, $dir, $q, $paid, '') ?>" class="text-decoration-none text-muted">
                                Medium<?= ordSortIcon('medium', $sort, $dir) ?>
                            </a>
                        </th>
                        <th>
                            <a href="<?= ordSortUrl('timestamp', $sort, $dir, $q, $paid, '') ?>" class="text-decoration-none text-muted">
                                Datum<?= ordSortIcon('timestamp', $sort, $dir) ?>
                            </a>
                        </th>
                        <th>BC-Übertragung</th>
                        <th class="text-end pe-3"></th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($groups)): ?>
                    <tr><td colspan="9" class="text-center text-muted py-4">Keine Bestellungen gefunden.</td></tr>
                <?php else: ?>
                    <?php foreach ($groups as $gi => $grp):
                        $idfKey   = $grp['idf_key'];
                        $colId    = 'grp-' . $gi;
                        $name     = trim(($grp['vorname'] ?? '') . ' ' . ($grp['nachname'] ?? ''));
                        $cnt      = (int)$grp['line_count'];
                        $grpLines = $lines[$idfKey] ?? [];
                        $href     = 'bestellungen.php?action=view&id=' . (int)$grp['first_id'];
                        $hasPaid  = ((int)($grp['paid_line_count'] ?? 0)) > 0;
                    ?>
                    <!-- Bestellungs-Zusammenfassung -->
                    <tr class="ord-group-row<?= $hasPaid ? ' ord-paid-row' : '' ?>" style="cursor:pointer;border-top:1px solid #dee2e6;"
                        data-bs-toggle="collapse" data-bs-target="#<?= $colId ?>">
                        <td class="ps-3 text-muted align-middle">
                            <i class="bi bi-chevron-right ord-chevron" style="font-size:.75rem;transition:transform .2s;"></i>
                        </td>
                        <td class="align-middle">
                            <?= $name !== '' ? e($name) : '<span class="text-muted">—</span>' ?>
                            <?php if (!empty($grp['mnr'])): ?>
                                <br><small class="text-muted"><?= e($grp['mnr']) ?></small>
                            <?php endif; ?>
                        </td>
                        <td class="align-middle">
                            <?php if (!empty($grp['email'])): ?>
                                <span data-email="<?= e($grp['email']) ?>"><?= e($grp['email']) ?></span>
                            <?php else: ?>
                                <span class="text-muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td class="align-middle text-muted small font-monospace" style="max-width:160px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">
                            <?= e($grp['identifikation'] ?? '—') ?>
                        </td>
                        <td class="align-middle fw-semibold">
                            <?= ordBetrag($grp['total_betrag'] !== null ? (float)$grp['total_betrag'] : null) ?>
                            <?php if ($hasPaid): ?>
                            <br><span class="badge" style="font-size:.65rem;background:#C8001A;color:#fff;" title="Enthält einen Bezahlartikel (Kochbuch/CD Herztöne)"><i class="bi bi-cash-coin me-1"></i>Bezahlartikel</span>
                            <?php endif; ?>
                            <?php if ($cnt > 1): ?>
                            <br><span class="badge bg-secondary" style="font-size:.65rem;"><?= $cnt ?> Zeilen</span>
                            <?php endif; ?>
                        </td>
                        <td class="align-middle"><small><?= $grp['medium'] ? e($grp['medium']) : '<span class="text-muted">—</span>' ?></small></td>
                        <td class="align-middle text-muted small">
                            <?= $grp['timestamp'] ? date('d.m.Y H:i', strtotime($grp['timestamp'])) : '—' ?>
                        </td>
                        <?php
                        $nav   = $navInfoByIdf[$idfKey] ?? null;
                        $navHttp = $nav['http'] ?? null;
                        // Für den Sync-Button: bereits gesendet, wenn HTTP 2xx vorliegt.
                        $navBtnStatus = ($navHttp !== null && $navHttp >= 200 && $navHttp < 300)
                            ? 'sent' : (string)($nav['status'] ?? '');
                        ?>
                        <td class="align-middle"><span class="ord-nav-badge"><?= ordNavCell($nav) ?></span></td>
                        <td class="align-middle text-end pe-3" onclick="event.stopPropagation()">
                            <?php if (!empty($grp['identifikation'])): ?>
                            <a class="btn btn-outline-secondary btn-action" href="orderstatus.php?<?= e(http_build_query(['q'=>$grp['identifikation'],'exact'=>'1'])) ?>" title="BC-Übertragung und Verlauf"><i class="bi bi-arrow-repeat"></i></a>
                            <?php endif; ?>
                            <a href="<?= e($href) ?>" class="btn btn-outline-primary btn-action">Details</a>
                            <?php if (!empty($grp['email'])): ?>
                            <form method="post" action="bestellungen.php?action=resend_mail" class="d-inline" onsubmit="return confirm('Bestellbestaetigung erneut an <?= e(addslashes($grp['email'])) ?> senden?');">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="id" value="<?= (int)$grp['first_id'] ?>">
                                <input type="hidden" name="return_url" value="<?= e($returnUrl) ?>">
                                <button type="submit" class="btn btn-outline-success btn-action" title="Bestellmail erneut senden">
                                    <i class="bi bi-envelope-check"></i>
                                </button>
                            </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <!-- Aufgeklappte Bestellzeilen -->
                    <tr>
                        <td colspan="9" class="p-0" style="border:none;">
                            <div class="collapse" id="<?= $colId ?>">
                                <div class="px-5 py-2" style="background:#f0f2f5;border-bottom:2px solid #dee2e6;">
                                <table class="table table-sm table-bordered mb-0 bg-white" style="font-size:.82rem;">
                                    <thead class="table-light">
                                        <tr class="text-muted">
                                            <th>ID</th>
                                            <th>Name</th>
                                            <th>Betrag</th>
                                            <th>Zahlungsart</th>
                                            <th>Medium</th>
                                            <th>Datum</th>
                                            <th class="text-end" style="width:130px;"></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                    <?php foreach ($grpLines as $line):
                                        $lname = trim(($line['vorname'] ?? '') . ' ' . ($line['nachname'] ?? ''));
                                        $linePaid = ordIsPaidArticleName($line['medium'] ?? null);
                                    ?>
                                    <tr<?= $linePaid ? ' class="ord-paid-row"' : '' ?>>
                                        <td class="text-muted"><?= (int)$line['id'] ?></td>
                                        <td><?= $lname !== '' ? e($lname) : '<span class="text-muted">—</span>' ?></td>
                                        <td class="fw-semibold"><?= ordBetrag($line['betrag'] !== null ? (float)$line['betrag'] : null) ?></td>
                                        <td><?= $line['zahlungsmethode'] ? e($line['zahlungsmethode']) : '<span class="text-muted">—</span>' ?></td>
                                        <td><?= $line['medium'] ? e($line['medium']) : '<span class="text-muted">—</span>' ?><?php if ($linePaid): ?> <span class="badge" style="font-size:.62rem;background:#C8001A;color:#fff;"><i class="bi bi-cash-coin"></i></span><?php endif; ?></td>
                                        <td class="text-muted"><?= $line['timestamp'] ? date('d.m.Y H:i', strtotime($line['timestamp'])) : '—' ?></td>
                                        <td class="text-end">
                                            <a href="bestellungen.php?action=view&id=<?= (int)$line['id'] ?>"
                                               class="btn btn-outline-primary btn-action py-0 px-2">Details</a>
                                            <a href="bestellungen.php?action=edit&id=<?= (int)$line['id'] ?>"
                                               class="btn btn-outline-secondary btn-action py-0 px-2 ms-1">Bearb.</a>
                                            <?php if (!empty($grp['email'])): ?>
                                            <form method="post" action="bestellungen.php?action=resend_mail" class="d-inline" onsubmit="return confirm('Bestellbestaetigung erneut an <?= e(addslashes($grp['email'])) ?> senden?');">
                                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                                <input type="hidden" name="id" value="<?= (int)$line['id'] ?>">
                                                <input type="hidden" name="return_url" value="<?= e($returnUrl) ?>">
                                                <button type="submit" class="btn btn-outline-success btn-action py-0 px-2 ms-1" title="Bestellmail erneut senden">
                                                    <i class="bi bi-envelope-check"></i>
                                                </button>
                                            </form>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                                </div>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
            </div>
        </div>
    </div>

    <?php ordRenderPagination($page, $totalPages, $q, $sort, $dir, $paid, ''); ?>

    <?php layoutEnd();
}

// ============================================================
// DETAIL VIEW
// ============================================================

function renderOrdView(array $order, array $statuses, array $changeLogs = []): void
{
    $id   = (int)$order['id'];
    $name = trim(($order['vorname'] ?? '') . ' ' . ($order['nachname'] ?? ''));
    $email = trim((string)($order['email'] ?? ''));
    layoutStart('Bestellung #' . $id . ($name ? ' — ' . $name : ''), 'bestellungen', 'bestellungen');
    $csrf = csrfToken();
    ?>
    <?php if (!empty($_GET['saved'])): ?>
    <div class="alert alert-success alert-dismissible d-flex align-items-center gap-2 mb-3 py-2" role="alert">
        <i class="bi bi-check-circle-fill"></i>
        <span>Bestellung wurde gespeichert.</span>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    <?php endif; ?>

    <div class="mb-3 d-flex align-items-center gap-2 flex-wrap">
        <a href="javascript:history.back()" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i>Zurück
        </a>
        <a href="bestellungen.php?action=edit&id=<?= $id ?>" class="btn btn-sm btn-primary">
            <i class="bi bi-pencil me-1"></i>Bearbeiten
        </a>
        <?php if ($email !== ''): ?>
        <form method="post" action="bestellungen.php?action=resend_mail" class="d-inline" onsubmit="return confirm('Bestellbestaetigung erneut an <?= e(addslashes($email)) ?> senden?');">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="id" value="<?= $id ?>">
            <input type="hidden" name="return_url" value="<?= e('bestellungen.php?action=view&id=' . $id) ?>">
            <button type="submit" class="btn btn-sm btn-success">
                <i class="bi bi-envelope-check me-1"></i>Bestellmail erneut senden
            </button>
        </form>
        <?php endif; ?>
        <a class="btn btn-sm btn-outline-secondary" href="orderstatus.php?<?= e(http_build_query(['q'=>$order['identifikation'],'exact'=>'1'])) ?>">BC-Übertragung und Verlauf</a>
    </div>

    <div class="row g-4">

        <!-- Persönliche Daten -->
        <div class="col-md-6">
            <div class="form-section">
                <h6><i class="bi bi-person me-2"></i>Persönliche Daten</h6>
                <?php
                $personal = ['anrede', 'titel', 'vorname', 'nachname', 'email', 'adresszusatz', 'institution', 'firmaprivat', 'mnr'];
                ordRenderFields($order, $personal);
                ?>
            </div>
        </div>

        <!-- Adresse -->
        <div class="col-md-6">
            <div class="form-section">
                <h6><i class="bi bi-geo-alt me-2"></i>Adresse</h6>
                <?php ordRenderFields($order, ['strasse', 'plz', 'ort', 'land']); ?>

                <?php
                $altFields = ['strasse_alt', 'street_alt', 'hausnummer_alt', 'plz_alt', 'ort_alt', 'city_alt', 'land_alt'];
                $hasAlt    = array_filter($altFields, fn($f) => !empty($order[$f]));
                if ($hasAlt): ?>
                <hr class="my-3">
                <div class="small fw-semibold text-muted text-uppercase mb-2" style="letter-spacing:.05em;">Alternative Adresse</div>
                <?php ordRenderFields($order, $altFields); ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- Bestelldetails -->
        <div class="col-md-6">
            <div class="form-section">
                <h6><i class="bi bi-cart me-2"></i>Bestelldetails</h6>
                <?php
                $details = ['id', 'identifikation', 'betrag', 'zahlungsmethode', 'medium', 'mediumcodierung',
                            'anzahlprivate', 'weitere_bestellungen', 'timestamp', 'bearbeitet',
                            'mitgliedchecked', 'transferred'];
                ?>
                <dl style="display:grid;grid-template-columns:max-content 1fr;gap:.25rem .75rem;font-size:.85rem;">
                <?php foreach ($details as $col):
                    $val = $order[$col] ?? null;
                    if ($col === 'betrag' && $val !== null) {
                        $display = '<strong>' . ordBetrag((float)$val) . '</strong>';
                    } elseif ($col === 'timestamp' && $val) {
                        $display = e(date('d.m.Y H:i', strtotime((string)$val)));
                    } else {
                        $display = ordVal($val !== null ? (string)$val : null);
                    }
                ?>
                <dt class="text-muted fw-semibold" style="white-space:nowrap;"><?= e(ordColLabel($col)) ?></dt>
                <dd class="mb-0 word-break-all"><?= $display ?></dd>
                <?php endforeach; ?>
                </dl>
            </div>
        </div>

        <!-- Bankverbindung -->
        <?php
        $bankFields = ['bank', 'blz', 'konto', 'kontoinhaber'];
        $hasBank    = array_filter($bankFields, fn($f) => !empty($order[$f]));
        if ($hasBank): ?>
        <div class="col-md-6">
            <div class="form-section">
                <h6><i class="bi bi-bank me-2"></i>Bankverbindung</h6>
                <?php ordRenderFields($order, $bankFields); ?>
            </div>
        </div>
        <?php endif; ?>

    </div><!-- /row -->

    <!-- Änderungshistorie -->
    <?php if (!empty($changeLogs)): ?>
    <div class="form-section mt-4">
        <h6><i class="bi bi-clock-history me-2"></i>Änderungshistorie
            <span class="badge bg-secondary ms-2" style="font-size:.72rem;"><?= count($changeLogs) ?></span>
        </h6>
        <div class="accordion accordion-flush" id="ord-changes-accordion">
        <?php foreach ($changeLogs as $ci => $log):
            $entries = json_decode($log['changes'], true) ?: [];
        ?>
        <div class="accordion-item" style="border:none;border-bottom:1px solid #f1f5f9;">
            <h2 class="accordion-header">
                <button class="accordion-button collapsed px-0 py-2 bg-transparent shadow-none"
                        style="font-size:.83rem;"
                        type="button" data-bs-toggle="collapse"
                        data-bs-target="#ord-ch-<?= $ci ?>">
                    <span class="text-muted me-2">
                        <?= e(date('d.m.Y H:i', strtotime($log['changed_at']))) ?>
                    </span>
                    <span class="fw-semibold me-2"><?= e($log['changed_by']) ?></span>
                    <span class="badge bg-light text-dark border" style="font-size:.7rem;">
                        <?= count($entries) ?> Feld<?= count($entries) !== 1 ? 'er' : '' ?>
                    </span>
                </button>
            </h2>
            <div id="ord-ch-<?= $ci ?>" class="accordion-collapse collapse">
                <div class="accordion-body px-0 pt-1 pb-3">
                    <table class="table table-sm mb-0" style="font-size:.82rem;">
                        <thead>
                            <tr class="text-muted">
                                <th style="width:160px;">Feld</th>
                                <th>Vorher</th>
                                <th>Nachher</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($entries as $entry): ?>
                        <tr>
                            <td class="fw-semibold text-muted"><?= e($entry['label'] ?? $entry['field']) ?></td>
                            <td class="text-danger" style="word-break:break-all;">
                                <?= $entry['from'] !== '' ? e($entry['from']) : '<em class="text-muted">—</em>' ?>
                            </td>
                            <td class="text-success" style="word-break:break-all;">
                                <?= $entry['to'] !== '' ? e($entry['to']) : '<em class="text-muted">—</em>' ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- BC-Übertragungsversuchesstatus -->
    <div class="form-section mt-4">
        <h6><i class="bi bi-arrow-left-right me-2"></i>BC-Übertragungsversuche
            <small class="text-muted fw-normal ms-2" style="font-size:.78rem;">
                Identifikation: <code><?= e($order['identifikation'] ?? '—') ?></code>
            </small>
        </h6>
        <?php if (empty($statuses)): ?>
        <p class="text-muted small mb-0">Keine Übertragungseinträge vorhanden.</p>
        <?php else: ?>
        <div class="table-responsive">
        <table class="table table-sm mb-0" style="font-size:.82rem;">
            <thead>
                <tr>
                    <th>ID</th><th>Status</th><th>HTTP</th>
                    <th>Erstellt</th><th>Aktualisiert</th>
                    <th>Fehlermeldung</th><th>Antwort</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($statuses as $s): ?>
            <tr>
                <td class="text-muted"><?= (int)$s['id'] ?></td>
                <td><?= ordStatusBadge($s['status']) ?></td>
                <td>
                    <?php if ($s['http_code']): ?>
                    <span class="badge <?= (int)$s['http_code'] >= 200 && (int)$s['http_code'] < 300 ? 'bg-success' : 'bg-danger' ?>"
                          style="font-size:.7rem;"><?= (int)$s['http_code'] ?></span>
                    <?php else: ?>—<?php endif; ?>
                </td>
                <td class="text-muted"><?= $s['created_at'] ? date('d.m.Y H:i', strtotime($s['created_at'])) : '—' ?></td>
                <td class="text-muted"><?= $s['updated_at'] ? date('d.m.Y H:i', strtotime($s['updated_at'])) : '—' ?></td>
                <td>
                    <?php if (!empty($s['error_message'])): ?>
                    <span class="text-danger"><?= e(mb_substr($s['error_message'], 0, 120)) ?></span>
                    <?php else: ?>—<?php endif; ?>
                </td>
                <td>
                    <?php if (!empty($s['response_body'])): ?>
                    <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-1"
                            style="font-size:.72rem;"
                            onclick="this.nextElementSibling.classList.toggle('d-none');this.textContent=this.textContent==='▼ anzeigen'?'▲ ausblenden':'▼ anzeigen'">
                        ▼ anzeigen
                    </button>
                    <pre class="d-none mt-1 mb-0 p-2 rounded" style="font-size:.72rem;background:#f8fafc;max-height:200px;overflow:auto;white-space:pre-wrap;word-break:break-all;"><?= e(mb_substr($s['response_body'], 0, 2000)) ?></pre>
                    <?php else: ?>—<?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </div>

    <?php
    layoutEnd();
}

// ============================================================
// EDIT FORM
// ============================================================

function renderOrdEdit(array $order): void
{
    $id   = (int)$order['id'];
    $name = trim(($order['vorname'] ?? '') . ' ' . ($order['nachname'] ?? ''));
    layoutStart('Bestellung bearbeiten #' . $id . ($name ? ' — ' . $name : ''), 'bestellungen', 'bestellungen');

    $v = fn(string $col) => e((string)($order[$col] ?? ''));
    $isBankless = strtoupper(trim($order['zahlungsmethode'] ?? '')) === 'VORKASSE';
    ?>
    <div class="mb-3 d-flex align-items-center gap-2">
        <a href="bestellungen.php?action=view&id=<?= $id ?>" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i>Zurück
        </a>
        <span class="text-muted small">Bestellung #<?= $id ?></span>
    </div>

    <form method="post" action="bestellungen.php?action=save" id="ord-edit-form">
        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
        <input type="hidden" name="id" value="<?= $id ?>">

        <div class="row g-4">

            <!-- Persönliche Daten -->
            <div class="col-md-6">
                <div class="form-section">
                    <h6 class="mb-3"><i class="bi bi-person me-2"></i>Persönliche Daten</h6>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Anrede</label>
                            <input type="text" name="anrede" class="form-control form-control-sm" value="<?= $v('anrede') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Titel</label>
                            <input type="text" name="titel" class="form-control form-control-sm" value="<?= $v('titel') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Vorname</label>
                            <input type="text" name="vorname" class="form-control form-control-sm" value="<?= $v('vorname') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Nachname</label>
                            <input type="text" name="nachname" class="form-control form-control-sm" value="<?= $v('nachname') ?>">
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold">E-Mail</label>
                            <input type="email" name="email" class="form-control form-control-sm" value="<?= $v('email') ?>">
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold">Adresszusatz</label>
                            <input type="text" name="adresszusatz" class="form-control form-control-sm" value="<?= $v('adresszusatz') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Institution</label>
                            <input type="text" name="institution" class="form-control form-control-sm" value="<?= $v('institution') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Firma / Privat</label>
                            <input type="text" name="firmaprivat" class="form-control form-control-sm" value="<?= $v('firmaprivat') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Mitglieds-Nr.</label>
                            <input type="text" name="mnr" class="form-control form-control-sm" value="<?= $v('mnr') ?>">
                        </div>
                    </div>
                </div>
            </div>

            <!-- Adresse -->
            <div class="col-md-6">
                <div class="form-section">
                    <h6 class="mb-3"><i class="bi bi-geo-alt me-2"></i>Adresse</h6>
                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label small fw-semibold">Straße</label>
                            <input type="text" name="strasse" class="form-control form-control-sm" value="<?= $v('strasse') ?>">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">PLZ</label>
                            <input type="text" name="plz" class="form-control form-control-sm" value="<?= $v('plz') ?>">
                        </div>
                        <div class="col-md-8">
                            <label class="form-label small fw-semibold">Ort</label>
                            <input type="text" name="ort" class="form-control form-control-sm" value="<?= $v('ort') ?>">
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold">Land</label>
                            <input type="text" name="land" class="form-control form-control-sm" value="<?= $v('land') ?>">
                        </div>
                    </div>

                    <hr class="my-3">
                    <div class="small fw-semibold text-muted text-uppercase mb-3" style="letter-spacing:.05em;">Alternative Adresse</div>
                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label small fw-semibold">Straße (alt)</label>
                            <input type="text" name="street_alt" class="form-control form-control-sm" value="<?= $v('street_alt') ?>">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">PLZ (alt)</label>
                            <input type="text" name="plz_alt" class="form-control form-control-sm" value="<?= $v('plz_alt') ?>">
                        </div>
                        <div class="col-md-8">
                            <label class="form-label small fw-semibold">Ort (alt)</label>
                            <input type="text" name="ort_alt" class="form-control form-control-sm" value="<?= $v('ort_alt') ?>">
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold">Land (alt)</label>
                            <input type="text" name="land_alt" class="form-control form-control-sm" value="<?= $v('land_alt') ?>">
                        </div>
                    </div>
                </div>
            </div>

            <!-- Bestelldetails -->
            <div class="col-md-6">
                <div class="form-section">
                    <h6 class="mb-3"><i class="bi bi-cart me-2"></i>Bestelldetails</h6>
                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label small fw-semibold">Identifikation <span class="text-muted fw-normal">(nur lesend)</span></label>
                            <input type="text" class="form-control form-control-sm bg-light" value="<?= $v('identifikation') ?>" readonly>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Betrag</label>
                            <div class="input-group input-group-sm">
                                <input type="text" name="betrag" class="form-control form-control-sm"
                                       value="<?= $order['betrag'] !== null ? e(number_format((float)$order['betrag'], 2, ',', '.')) : '' ?>">
                                <span class="input-group-text">€</span>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Zahlungsmethode</label>
                            <input type="text" name="zahlungsmethode" id="ord-zahlungsmethode"
                                   class="form-control form-control-sm" value="<?= $v('zahlungsmethode') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Medium</label>
                            <input type="text" name="medium" class="form-control form-control-sm" value="<?= $v('medium') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Medium-Codierung</label>
                            <input type="text" name="mediumcodierung" class="form-control form-control-sm" value="<?= $v('mediumcodierung') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Anzahl Privat</label>
                            <input type="text" name="anzahlprivate" class="form-control form-control-sm" value="<?= $v('anzahlprivate') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Weitere Bestellungen</label>
                            <input type="text" name="weitere_bestellungen" class="form-control form-control-sm" value="<?= $v('weitere_bestellungen') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Mitglied geprüft</label>
                            <input type="text" name="mitgliedchecked" class="form-control form-control-sm" value="<?= $v('mitgliedchecked') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Bearbeitet</label>
                            <input type="text" name="bearbeitet" class="form-control form-control-sm" value="<?= $v('bearbeitet') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Übertragen</label>
                            <input type="text" name="transferred" class="form-control form-control-sm" value="<?= $v('transferred') ?>">
                        </div>
                    </div>
                </div>
            </div>

            <!-- Bankverbindung -->
            <div class="col-md-6" id="ord-bank-section"<?= $isBankless ? ' style="display:none;"' : '' ?>>
                <div class="form-section">
                    <h6 class="mb-3"><i class="bi bi-bank me-2"></i>Bankverbindung</h6>
                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label small fw-semibold">Bank</label>
                            <input type="text" name="bank" class="form-control form-control-sm" value="<?= $v('bank') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">BLZ</label>
                            <input type="text" name="blz" class="form-control form-control-sm" value="<?= $v('blz') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Konto / IBAN</label>
                            <input type="text" name="konto" class="form-control form-control-sm" value="<?= $v('konto') ?>">
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold">Kontoinhaber</label>
                            <input type="text" name="kontoinhaber" class="form-control form-control-sm" value="<?= $v('kontoinhaber') ?>">
                        </div>
                    </div>
                </div>
            </div>

        </div><!-- /row -->

        <div class="d-flex gap-2 mt-4 mb-4">
            <button type="submit" class="btn btn-primary">
                <i class="bi bi-check-lg me-1"></i>Speichern
            </button>
            <a href="bestellungen.php?action=view&id=<?= $id ?>" class="btn btn-outline-secondary">Abbrechen</a>
        </div>
    </form>

    <script>
    (function () {
        var zmField   = document.getElementById('ord-zahlungsmethode');
        var bankSect  = document.getElementById('ord-bank-section');
        function toggleBank() {
            bankSect.style.display = zmField.value.trim().toUpperCase() === 'VORKASSE' ? 'none' : '';
        }
        zmField.addEventListener('input', toggleBank);
    })();
    </script>
    <?php
    layoutEnd();
}

// ============================================================
// SHARED FIELD RENDERER
// ============================================================

function ordRenderFields(array $row, array $cols): void
{
    echo '<dl style="display:grid;grid-template-columns:max-content 1fr;gap:.25rem .75rem;font-size:.85rem;">';
    foreach ($cols as $col) {
        if (!array_key_exists($col, $row)) continue;
        $val = $row[$col];
        if ($col === 'email' && !empty($val)) {
            $display = '<a href="mailto:' . e($val) . '" data-email="' . e($val) . '">' . e($val) . '</a>';
        } else {
            $display = ordVal($val !== null ? (string)$val : null);
        }
        echo '<dt class="text-muted fw-semibold" style="white-space:nowrap;">' . e(ordColLabel($col)) . '</dt>';
        echo '<dd class="mb-0" style="word-break:break-all;">' . $display . '</dd>';
    }
    echo '</dl>';
}

// ============================================================
// PAGINATION
// ============================================================

function ordRenderPagination(int $page, int $totalPages, string $q, string $sort, string $dir, string $paid = '', string $navStatusKey = ''): void
{
    if ($totalPages <= 1) return;
    $base = 'bestellungen.php?q=' . urlencode($q) . '&sort=' . urlencode($sort) . '&dir=' . $dir
          . ($paid !== '' ? '&paid=' . urlencode($paid) : '')
          . ($navStatusKey !== '' ? '&nav_status_key=' . urlencode($navStatusKey) : '') . '&page=';
    ?>
    <nav class="mt-3 d-flex justify-content-center">
        <ul class="pagination pagination-sm">
            <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                <a class="page-link" href="<?= $base . ($page - 1) ?>">‹</a>
            </li>
            <?php
            $start = max(1, $page - 2);
            $end   = min($totalPages, $page + 2);
            if ($start > 1) echo '<li class="page-item disabled"><span class="page-link">…</span></li>';
            for ($i = $start; $i <= $end; $i++):
            ?>
            <li class="page-item <?= $i === $page ? 'active' : '' ?>">
                <a class="page-link" href="<?= $base . $i ?>"><?= $i ?></a>
            </li>
            <?php endfor;
            if ($end < $totalPages) echo '<li class="page-item disabled"><span class="page-link">…</span></li>';
            ?>
            <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
                <a class="page-link" href="<?= $base . ($page + 1) ?>">›</a>
            </li>
        </ul>
    </nav>
    <?php
}
