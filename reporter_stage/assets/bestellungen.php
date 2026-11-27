<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/mailer.php';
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
if ($action === 'push' && $_SERVER['REQUEST_METHOD'] === 'POST') { handleOrderPush(); exit; }
if ($action === 'push_group' && $_SERVER['REQUEST_METHOD'] === 'POST') { handleOrderPushGroup(); exit; }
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
    $http = $nav['http'] ?? null;
    if ($http !== null) {
        $cls = ($http >= 200 && $http < 300) ? 'bg-success' : 'bg-danger';
        return '<span class="badge ' . $cls . '" style="font-size:.72rem;" title="' . e((string)($nav['status'] ?? '')) . '">'
             . (int)$http . '</span>';
    }
    return ordStatusBadge((string)($nav['status'] ?? ''));
}

function ordRecentStatusSummary(PDO $db): array
{
    $from = (new DateTimeImmutable('today'))->modify('-13 days')->format('Y-m-d 00:00:00');
    $to = (new DateTimeImmutable('tomorrow'))->format('Y-m-d 00:00:00');
    $stmt = $db->prepare(
        "SELECT latest.status, latest.http_code, COUNT(*) AS order_count
         FROM (
             SELECT z.identifikation
             FROM `" . ORD_TABLE . "` z
             WHERE z.`timestamp` >= :from_ts AND z.`timestamp` < :to_ts
             GROUP BY z.identifikation
         ) recent
         LEFT JOIN `" . ORD_STATUS . "` latest
           ON latest.id = (
               SELECT os2.id
               FROM `" . ORD_STATUS . "` os2
               INNER JOIN `" . ORD_TABLE . "` z2 ON z2.id = os2.order_id
               WHERE z2.identifikation <=> recent.identifikation
               ORDER BY os2.id DESC
               LIMIT 1
           )
         GROUP BY latest.status, latest.http_code"
    );
    $stmt->execute([':from_ts' => $from, ':to_ts' => $to]);

    $counts = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $statusText = trim((string)($row['status'] ?? ''));
        $status = strtolower($statusText);
        $http = $row['http_code'] !== null ? (int)$row['http_code'] : null;
        $label = $http !== null
            ? 'HTTP ' . $http . ($statusText !== '' ? ' · ' . $statusText : '')
            : ($statusText !== '' ? $statusText : 'Kein Status');

        if ($http !== null) {
            $tone = $http >= 200 && $http < 300 ? 'success' : 'danger';
        } elseif (str_contains($status, 'item_id')) {
            $tone = 'warning';
        } elseif (str_starts_with($status, 'error') || in_array($status, ['failed', 'failure', 'aborted'], true)) {
            $tone = 'danger';
        } elseif (in_array($status, ['sent', 'success', 'ok', 'transferred', 'done'], true)) {
            $tone = 'success';
        } elseif ($status !== '') {
            $tone = 'info';
        } else {
            $tone = 'secondary';
        }
        $filterJson = json_encode([$http, $row['status']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $filterKey = rtrim(strtr(base64_encode($filterJson), '+/', '-_'), '=');
        $counts[$label] ??= ['count' => 0, 'tone' => $tone, 'filter_key' => $filterKey];
        $counts[$label]['count'] += (int)$row['order_count'];
    }

    uksort($counts, 'strnatcasecmp');
    return [
        'from' => $from,
        'to' => $to,
        'total' => array_sum(array_column($counts, 'count')),
        'counts' => $counts,
    ];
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
    $navStatusKey = is_string($_GET['nav_status_key'] ?? null) ? (string)$_GET['nav_status_key'] : '';
    $navStatusFilter = null;
    if ($navStatusKey !== '') {
        $decoded = base64_decode(strtr($navStatusKey, '-_', '+/'), true);
        $filter = is_string($decoded) ? json_decode($decoded, true) : null;
        if (is_array($filter) && array_is_list($filter) && count($filter) === 2
            && ($filter[0] === null || is_int($filter[0]))
            && ($filter[1] === null || is_string($filter[1]))) {
            $navStatusFilter = $filter;
        } else {
            $navStatusKey = '';
        }
    }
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
    try {
        $statusSummary = ordRecentStatusSummary($db);
    } catch (Throwable $e) {
        error_log('Bestellungen 14-Tage-Navision-Status: ' . $e->getMessage());
        $statusSummary = null;
    }
    $offset = ($page - 1) * ORD_PER_PAGE;
    $havingParts = [];
    $filterParams = [];
    if ($paid === '1') $havingParts[] = 'paid_line_count > 0';
    elseif ($paid === '0') $havingParts[] = 'paid_line_count = 0';
    if ($navStatusFilter !== null) {
        $havingParts[] = 'nav_http_code <=> :nav_http_code AND nav_status <=> :nav_status';
        $filterParams[':nav_http_code'] = $navStatusFilter[0];
        $filterParams[':nav_status'] = $navStatusFilter[1];
    }
    $having = $havingParts ? 'HAVING ' . implode(' AND ', $havingParts) : '';

    try {
        // SQL_CALC_FOUND_ROWS: Daten + Gesamtzahl in einem Query-Pass statt separatem COUNT.
        // orderstatus wird hier NICHT gejoint — wird separat für die 50 sichtbaren Zeilen geladen.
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
                    MIN(z.timestamp)       AS timestamp,
                    (SELECT os.status FROM `" . ORD_STATUS . "` os INNER JOIN `" . ORD_TABLE . "` zs ON zs.id = os.order_id WHERE zs.identifikation <=> z.identifikation ORDER BY os.id DESC LIMIT 1) AS nav_status,
                    (SELECT os.http_code FROM `" . ORD_STATUS . "` os INNER JOIN `" . ORD_TABLE . "` zs ON zs.id = os.order_id WHERE zs.identifikation <=> z.identifikation ORDER BY os.id DESC LIMIT 1) AS nav_http_code
                FROM `" . ORD_TABLE . "` z
                {$where}
                GROUP BY z.identifikation
                {$having}
                ORDER BY MIN(z.`{$sort}`) {$dir}
                LIMIT " . ORD_PER_PAGE . " OFFSET {$offset}";
        $stmt = $db->prepare($sql);
        $stmt->execute(array_merge($params, $paidParams, $filterParams));
        $groups = $stmt->fetchAll();

        // Gesamtzahl der Gruppen — kostenlos nach SQL_CALC_FOUND_ROWS, kein separater COUNT-Scan
        $total      = (int)$db->query("SELECT FOUND_ROWS()")->fetchColumn();
        $totalPages = max(1, (int)ceil($total / ORD_PER_PAGE));
        $page       = min($page, $totalPages);

        // Navision: HTTP-Status des zugeordneten (neuesten) orderstatus pro Identifikation.
        // Verknüpfung über order_id (z2.id = orderstatus.order_id) — zuverlässiger als über die
        // identifikation-Spalte in orderstatus, die nicht durchgängig gefüllt ist. Es zählt der
        // jeweils jüngste Statuseintrag (MAX(id)) über alle Bestellzeilen der Identifikation.
        $navInfoByIdf = [];
        $visibleIdfs = array_values(array_filter(array_column($groups, 'identifikation')));
        if (!empty($visibleIdfs)) {
            $ph    = implode(',', array_fill(0, count($visibleIdfs), '?'));
            $sstmt = $db->prepare(
                "SELECT t.identifikation, os.http_code, os.status
                 FROM (
                        SELECT z.identifikation AS identifikation, MAX(os2.id) AS max_id
                        FROM `" . ORD_TABLE . "` z
                        INNER JOIN `" . ORD_STATUS . "` os2 ON os2.order_id = z.id
                        WHERE z.identifikation IN ({$ph})
                        GROUP BY z.identifikation
                      ) t
                 INNER JOIN `" . ORD_STATUS . "` os ON os.id = t.max_id"
            );
            $sstmt->execute($visibleIdfs);
            foreach ($sstmt->fetchAll() as $r) {
                $navInfoByIdf[$r['identifikation']] = [
                    'http'   => $r['http_code'] !== null ? (int)$r['http_code'] : null,
                    'status' => (string)$r['status'],
                ];
            }
        }

        // Einzelzeilen für die aktuelle Seite — zwei Queries statt N+1
        $lines = [];
        if (!empty($groups)) {
            $idfs    = array_values(array_filter(array_column($groups, 'identifikation')));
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

    renderOrdList($groups, $lines, $navInfoByIdf, $total, $page, $totalPages, $q, $sort, $dir, $paid, $statusSummary, $navStatusKey);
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
    verifyCsrf();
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

function handleOrderPush(): void
{
    if (!verifyCsrf()) { http_response_code(403); echo 'CSRF'; exit; }
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) { header('Location: bestellungen.php'); exit; }

    header('Content-Type: application/json; charset=utf-8');

    try {
        $db   = getDb();
        $stmt = $db->prepare("SELECT * FROM `" . ORD_TABLE . "` WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $id]);
        $order = $stmt->fetch();
        if (!$order) { echo json_encode(['ok' => false, 'error' => 'Bestellung nicht gefunden']); exit; }
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        exit;
    }

    $pushUrl = env('Z2_PUSH_URL', '');
    if ($pushUrl === '') {
        echo json_encode(['ok' => false, 'error' => 'Z2_PUSH_URL nicht in .env konfiguriert']);
        exit;
    }

    $res = ordPerformPush($pushUrl, $order);
    ordPersistStatus($db, $order, $res);

    echo json_encode([
        'ok'       => $res['status'] === 'success',
        'status'   => $res['status'],
        'http'     => $res['http'],
        'error'    => $res['error'],
        'response' => $res['body'] !== null ? mb_substr($res['body'], 0, 2000) : null,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Führt den HTTP-POST an die Navision-/Z2-Push-URL aus.
 *
 * @return array{status:string, http:?int, body:?string, error:?string}
 */
function ordPerformPush(string $pushUrl, array $order): array
{
    $payload = json_encode($order, JSON_UNESCAPED_UNICODE);
    $ctx = stream_context_create(['http' => [
        'method'  => 'POST',
        'header'  => "Content-Type: application/json\r\nContent-Length: " . strlen($payload) . "\r\n",
        'content' => $payload,
        'timeout' => 15,
        'ignore_errors' => true,
    ]]);

    $httpStatus = null;
    $body       = null;
    $errMsg     = null;

    set_error_handler(function () {});
    $raw = @file_get_contents($pushUrl, false, $ctx);
    restore_error_handler();

    if ($raw === false) {
        $errMsg = error_get_last()['message'] ?? 'HTTP-Verbindung fehlgeschlagen';
        $status = 'error';
    } else {
        $body = $raw;
        // HTTP-Status aus response headers auslesen
        foreach ((array)($http_response_header ?? []) as $h) {
            if (preg_match('/^HTTP\/\S+\s+(\d+)/', $h, $m)) {
                $httpStatus = (int)$m[1];
            }
        }
        $status = ($httpStatus >= 200 && $httpStatus < 300) ? 'success' : 'error';
    }

    return ['status' => $status, 'http' => $httpStatus, 'body' => $body, 'error' => $errMsg];
}

/**
 * Speichert das Push-Ergebnis in orderstatus (Schema = order.php: order_id INT PK).
 */
function ordPersistStatus(PDO $db, array $order, array $res): void
{
    try {
        $ins = $db->prepare(
            "INSERT INTO `" . ORD_STATUS . "`
                (order_id, identifikation, status, http_code, error_message, response_body)
             VALUES (:oid, :idf, :st, :hc, :em, :rb)
             ON DUPLICATE KEY UPDATE
                identifikation = VALUES(identifikation),
                status         = VALUES(status),
                http_code      = VALUES(http_code),
                error_message  = VALUES(error_message),
                response_body  = VALUES(response_body)"
        );
        $ins->execute([
            ':oid' => $order['id'],
            ':idf' => $order['identifikation'],
            ':st'  => $res['status'],
            ':hc'  => $res['http'],
            ':em'  => $res['error'],
            ':rb'  => $res['body'] !== null ? mb_substr($res['body'], 0, 65535) : null,
        ]);
    } catch (Throwable $e) {
        // Status-Speichern schlägt fehl → trotzdem Ergebnis zurückgeben
    }
}

/**
 * Liefert den Übertragungs-Verlauf (orderstatus-Einträge) einer Identifikation.
 *
 * @return array<int,array<string,mixed>>
 */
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
function ordResolvePhpBin(): string
{
    $configured = env('ORDER_SYNC_PHP_BIN', '');
    if ($configured !== '' && is_executable($configured)) {
        return $configured;
    }
    foreach ([
        '/usr/bin/php8.4', '/usr/bin/php8.3', '/usr/bin/php8.2',
        '/usr/bin/php8.1', '/usr/bin/php8.0', '/usr/bin/php',
        '/usr/local/bin/php',
    ] as $path) {
        if (is_executable($path)) {
            return $path;
        }
    }
    return 'php';
}

/**
 * AJAX: Startet den echten Order-Sync (order.php) eingegrenzt auf eine identifikation
 * und liefert Ergebnis + aktualisierten Verlauf als JSON.
 *
 * Nutzt dieselbe BC-/OAuth-/Payload-Logik wie der Nightly-Cron (keine Duplizierung).
 * Eigener Lock-/Log-Pfad, damit der reguläre Sync nicht blockiert wird.
 */
function handleOrderPushGroup(): void
{
    if (!verifyCsrf()) { http_response_code(403); echo 'CSRF'; exit; }
    header('Content-Type: application/json; charset=utf-8');
    @set_time_limit(300);   // BC-Throttle (5s/Order) einkalkuliert

    $idf = trim((string)($_POST['identifikation'] ?? ''));
    if ($idf === '') { echo json_encode(['ok' => false, 'error' => 'Keine Identifikation übergeben']); exit; }

    $scriptPath = env('ORDER_SYNC_SCRIPT', '');
    if ($scriptPath === '' || !is_readable($scriptPath)) {
        echo json_encode(['ok' => false, 'error' => 'ORDER_SYNC_SCRIPT nicht konfiguriert oder nicht lesbar: ' . ($scriptPath ?: '(leer)')]);
        exit;
    }

    try {
        $db = getDb();
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        exit;
    }

    $dir      = dirname($scriptPath);
    $phpBin   = ordResolvePhpBin();
    $childEnv = array_merge($_ENV, $_SERVER, [
        'ORDER_SYNC_IDENTIFIKATION' => $idf,
        'ORDER_SYNC_FORCE' => '1',
        // Eigener Lock/Log → kollidiert nicht mit dem nächtlichen Lauf
        'LOCK_FILE'  => $dir . '/order_manual.lock',
        'LOG_FILE'   => $dir . '/order_manual_run.log',
        // Zielschnittstelle wie in ordersync.php (DHS_PRD), per .env umstellbar
        'BC_API_URL' => env(
            'ORDER_SYNC_BC_API_URL',
            'https://api.businesscentral.dynamics.com/v2.0/DHS_PRD/api/gob/dhs/v1.0/companies(3eb770b0-2d60-f111-ab09-70a8a511e376)/orders'
        ),
    ]);
    $sharedOrderEnvFile = env('ORDER_SYNC_ENV_FILE', '');
    if ($sharedOrderEnvFile !== '') $childEnv['ORDER_SYNC_ENV_FILE'] = $sharedOrderEnvFile;
    if (env('ORDER_CT_EVENT_URL') !== '') $childEnv['ORDER_CT_EVENT_URL'] = env('ORDER_CT_EVENT_URL');
    if (env('ORDER_CT_EVENT_TOKEN') !== '') $childEnv['ORDER_CT_EVENT_TOKEN'] = env('ORDER_CT_EVENT_TOKEN');

    $desc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open([$phpBin, $scriptPath], $desc, $pipes, $dir, $childEnv);
    if (!is_resource($proc)) {
        echo json_encode(['ok' => false, 'error' => 'order.php konnte nicht gestartet werden.']);
        exit;
    }

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $stdout = '';
    $stderr = '';
    while (true) {
        $status = proc_get_status($proc);
        $o = fread($pipes[1], 8192);
        $e = fread($pipes[2], 8192);
        if ($o !== false) { $stdout .= $o; }
        if ($e !== false) { $stderr .= $e; }
        if (!$status['running']) {
            while (($o = fread($pipes[1], 8192)) !== false && $o !== '') { $stdout .= $o; }
            while (($e = fread($pipes[2], 8192)) !== false && $e !== '') { $stderr .= $e; }
            break;
        }
        usleep(50000);
    }
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($proc);

    // Aktuellen Verlauf nachladen und daraus das Ergebnis je Order ableiten
    $history = ordFetchStatusHistory($db, $idf);
    $latestByOrder = [];
    foreach ($history as $h) {                 // History ist DESC nach id → erster Treffer = neuester
        $oid = (int)$h['order_id'];
        if (!isset($latestByOrder[$oid])) { $latestByOrder[$oid] = $h; }
    }
    $sent = $errc = $other = 0;
    foreach ($latestByOrder as $h) {
        $hc = $h['http_code'];
        if ($hc !== null && $hc >= 200 && $hc < 300)            { $sent++; }
        elseif (stripos((string)$h['status'], 'error') === 0)   { $errc++; }
        else                                                    { $other++; }
    }

    // order.php beendet sich auch bei Fatal/Lock mit Exit 0 → Output zusätzlich prüfen
    $output = trim($stdout . ($stderr !== '' ? "\n[STDERR] " . $stderr : ''));
    $fatal  = (stripos($output, 'Fataler Fehler') !== false) || (stripos($output, 'anderer Order-Sync-Prozess') !== false);

    echo json_encode([
        'ok'             => !$fatal && $errc === 0,
        'identifikation' => $idf,
        'fatal'          => $fatal,
        'summary'        => ['sent' => $sent, 'error' => $errc, 'other' => $other, 'total' => count($latestByOrder)],
        'output'         => mb_substr($output, 0, 4000),
        'history'        => $history,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * AJAX: Liefert nur den Übertragungs-Verlauf einer Identifikation (ohne Versand).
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

function renderOrdList(array $groups, array $lines, array $navInfoByIdf, int $total, int $page, int $totalPages, string $q, string $sort, string $dir, string $paid = '', array $statusSummary = [], string $navStatusKey = ''): void
{
    layoutStart('Bestellungen', 'bestellungen', 'bestellungen');
    $csrf = csrfToken();
    $returnUrl = 'bestellungen.php?q=' . urlencode($q) . '&sort=' . urlencode($sort) . '&dir=' . urlencode($dir)
               . ($paid !== '' ? '&paid=' . urlencode($paid) : '')
               . ($navStatusKey !== '' ? '&nav_status_key=' . urlencode($navStatusKey) : '')
               . '&page=' . (int)$page;
    ?>
    <style>
        .ord-paid-row { box-shadow: inset 3px 0 0 #C8001A; background: #fff5f6; }
        .ord-paid-row:hover { background: #fde9eb; }
    </style>
    <?php if (isAdmin()): ?>
    <form method="get" action="ordersync.php" class="d-flex align-items-end gap-2 flex-wrap mb-3 p-2 border rounded bg-light">
        <div class="me-auto">
            <strong class="small d-block">Bereich erneut synchronisieren</strong>
            <small class="text-muted">Erfolgreich übertragene Bestellungen werden nicht doppelt gesendet.</small>
        </div>
        <div><label class="form-label small mb-1" for="order-sync-from">Von</label><input class="form-control form-control-sm" type="date" id="order-sync-from" name="from" required></div>
        <div><label class="form-label small mb-1" for="order-sync-to">Bis</label><input class="form-control form-control-sm" type="date" id="order-sync-to" name="to" required></div>
        <button class="btn btn-sm btn-outline-warning" type="submit"><i class="bi bi-calendar-range me-1"></i>Zeitraum wählen</button>
    </form>
    <?php endif; ?>
    <section class="mb-3 p-2 border rounded bg-white" aria-label="Bestellstatus der letzten 14 Tage">
        <?php if ($statusSummary === null): ?>
            <span class="small text-muted">Navision-Statusstatistik ist derzeit nicht verfügbar.</span>
        <?php else: ?>
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <strong class="small me-1">Navision-Status · letzte 14 Tage (<?= e(date('d.m.Y', strtotime($statusSummary['from']))) ?>–<?= e(date('d.m.Y', strtotime($statusSummary['to'] . ' -1 day'))) ?>)</strong>
            <span class="small text-muted"><?= number_format((int)($statusSummary['total'] ?? 0), 0, ',', '.') ?> Bestellungen</span>
            <?php foreach (($statusSummary['counts'] ?? []) as $statusLabel => $summaryItem): ?>
                <a class="badge text-decoration-none bg-<?= e($summaryItem['tone']) ?><?= $summaryItem['tone'] === 'warning' ? ' text-dark' : '' ?>" title="Bestellungen mit diesem Navision-Status anzeigen" href="bestellungen.php?nav_status_key=<?= e(urlencode($summaryItem['filter_key'])) ?>"><?= e($statusLabel) ?>: <?= number_format((int)$summaryItem['count'], 0, ',', '.') ?></a>
            <?php endforeach; ?>
        </div>
        <?php if ($navStatusKey !== ''): ?>
            <div class="small mt-1">Statusfilter aktiv · <a href="bestellungen.php">Filter entfernen</a></div>
        <?php endif; ?>
        <?php endif; ?>
    </section>
    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <span class="text-muted"><?= number_format($total, 0, ',', '.') ?> Bestellungen</span>
        <form method="get" action="bestellungen.php" class="d-flex gap-2 flex-wrap">
            <?php if ($navStatusKey !== ''): ?><input type="hidden" name="nav_status_key" value="<?= e($navStatusKey) ?>"><?php endif; ?>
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

    <div class="d-flex align-items-center gap-2 flex-wrap mb-2" onclick="event.stopPropagation()">
        <label class="form-check d-flex align-items-center gap-2 mb-0 small text-muted">
            <input class="form-check-input m-0" type="checkbox" id="ord-select-all-page">
            Für alle auf dieser Seite
        </label>
        <button type="button" class="btn btn-sm btn-outline-warning" id="ord-push-selected" disabled>
            <i class="bi bi-cloud-upload me-1"></i>Markierte erneut übertragen (<span id="ord-selected-count">0</span>)
        </button>
        <span class="small text-muted" id="ord-push-progress" role="status" aria-live="polite"></span>
    </div>

    <div class="card">
        <div class="card-body p-0">
            <div class="table-responsive">
            <table class="table table-sm mb-0" style="border-collapse:collapse;">
                <thead>
                    <tr>
                        <th class="ps-2" style="width:2rem;"><input class="form-check-input m-0" type="checkbox" id="ord-select-all-head" aria-label="Alle Bestellungen dieser Seite auswählen"></th>
                        <th class="ps-3" style="width:1.8rem;"></th>
                        <th>
                            <a href="<?= ordSortUrl('nachname', $sort, $dir, $q, $paid, $navStatusKey) ?>" class="text-decoration-none text-muted">
                                Name<?= ordSortIcon('nachname', $sort, $dir) ?>
                            </a>
                        </th>
                        <th>
                            <a href="<?= ordSortUrl('email', $sort, $dir, $q, $paid, $navStatusKey) ?>" class="text-decoration-none text-muted">
                                E-Mail<?= ordSortIcon('email', $sort, $dir) ?>
                            </a>
                        </th>
                        <th>Identifikation</th>
                        <th>
                            <a href="<?= ordSortUrl('betrag', $sort, $dir, $q, $paid, $navStatusKey) ?>" class="text-decoration-none text-muted">
                                Betrag<?= ordSortIcon('betrag', $sort, $dir) ?>
                            </a>
                        </th>
                        <th>
                            <a href="<?= ordSortUrl('medium', $sort, $dir, $q, $paid, $navStatusKey) ?>" class="text-decoration-none text-muted">
                                Medium<?= ordSortIcon('medium', $sort, $dir) ?>
                            </a>
                        </th>
                        <th>
                            <a href="<?= ordSortUrl('timestamp', $sort, $dir, $q, $paid, $navStatusKey) ?>" class="text-decoration-none text-muted">
                                Datum<?= ordSortIcon('timestamp', $sort, $dir) ?>
                            </a>
                        </th>
                        <th>Navision</th>
                        <th class="text-end pe-3"></th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($groups)): ?>
                    <tr><td colspan="10" class="text-center text-muted py-4">Keine Bestellungen gefunden.</td></tr>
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
                        <td class="ps-2 align-middle" onclick="event.stopPropagation()">
                            <input class="form-check-input ord-select-order m-0" type="checkbox" value="<?= e((string)($grp['identifikation'] ?? '')) ?>" aria-label="Bestellung <?= e((string)($grp['identifikation'] ?? 'ohne Identifikation')) ?> auswählen" <?= empty($grp['identifikation']) ? 'disabled' : '' ?>>
                        </td>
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
                        $nav   = $navInfoByIdf[$grp['identifikation'] ?? ''] ?? null;
                        $navHttp = $nav['http'] ?? null;
                        // Für den Sync-Button: bereits gesendet, wenn HTTP 2xx vorliegt.
                        $navBtnStatus = ($navHttp !== null && $navHttp >= 200 && $navHttp < 300)
                            ? 'sent' : (string)($nav['status'] ?? '');
                        ?>
                        <td class="align-middle"><span class="ord-nav-badge"><?= ordNavCell($nav) ?></span></td>
                        <td class="align-middle text-end pe-3" onclick="event.stopPropagation()">
                            <?php if (!empty($grp['identifikation'])): ?>
                            <button type="button" class="btn btn-outline-warning btn-action ord-sync-btn"
                                    data-idf="<?= e($grp['identifikation']) ?>"
                                    data-status="<?= e($navBtnStatus) ?>"
                                    title="Manuelle Synchronisation zu Navision starten">
                                <i class="bi bi-arrow-repeat me-1"></i>Sync
                            </button>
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
                        <td colspan="10" class="p-0" style="border:none;">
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

    <?php ordRenderPagination($page, $totalPages, $q, $sort, $dir, $paid, $navStatusKey); ?>

    <!-- Navision-Übertragung: Overlay -->
    <div class="modal fade" id="navStatusModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header py-2">
                    <h5 class="modal-title" style="font-size:1rem;">
                        <i class="bi bi-arrow-left-right me-2"></i>Navision-Übertragung
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Schließen"></button>
                </div>
                <div class="modal-body">
                    <div class="small text-muted mb-2">Identifikation: <code id="nav-modal-idf">—</code></div>
                    <div id="nav-modal-status" class="mb-3"></div>
                    <div class="small fw-semibold text-muted text-uppercase mb-2" style="letter-spacing:.04em;">Verlauf</div>
                    <div id="nav-modal-history"></div>
                </div>
                <div class="modal-footer py-2">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Schließen</button>
                </div>
            </div>
        </div>
    </div>

    <script>
    (function () {
        var selectAll = document.getElementById('ord-select-all-head');
        var selectAllPage = document.getElementById('ord-select-all-page');
        var pushButton = document.getElementById('ord-push-selected');
        var selectedCount = document.getElementById('ord-selected-count');
        var progress = document.getElementById('ord-push-progress');
        var orderChecks = Array.from(document.querySelectorAll('.ord-select-order:not(:disabled)'));
        if (!pushButton || !selectAll || !selectAllPage) return;

        function updateSelection() {
            var checked = orderChecks.filter(function (checkbox) { return checkbox.checked; }).length;
            var allChecked = orderChecks.length > 0 && checked === orderChecks.length;
            [selectAll, selectAllPage].forEach(function (master) {
                master.checked = allChecked;
                master.indeterminate = checked > 0 && !allChecked;
            });
            selectedCount.textContent = String(checked);
            pushButton.disabled = checked === 0 || pushButton.dataset.running === '1';
        }

        [selectAll, selectAllPage].forEach(function (master) {
            master.addEventListener('change', function () {
                orderChecks.forEach(function (checkbox) { checkbox.checked = master.checked; });
                updateSelection();
            });
        });
        orderChecks.forEach(function (checkbox) {
            checkbox.addEventListener('change', updateSelection);
            checkbox.addEventListener('click', function (event) { event.stopPropagation(); });
        });

        pushButton.addEventListener('click', async function () {
            var selected = Array.from(new Set(orderChecks.filter(function (checkbox) {
                return checkbox.checked;
            }).map(function (checkbox) { return checkbox.value; }).filter(Boolean)));
            if (!selected.length) return;
            var warning = 'Force-Upload für ' + selected.length + ' markierte Bestellungen starten? Bereits erfolgreich übertragene Bestellungen werden erneut an Business Central gesendet.';
            if (!window.confirm(warning)) return;

            pushButton.dataset.running = '1';
            updateSelection();
            var successes = 0;
            var failures = 0;
            for (var i = 0; i < selected.length; i++) {
                progress.textContent = 'Übertrage ' + (i + 1) + '/' + selected.length + ': ' + selected[i];
                var body = new FormData();
                body.append('csrf_token', <?= json_encode($csrf) ?>);
                body.append('identifikation', selected[i]);
                try {
                    var response = await fetch('bestellungen.php?action=push_group', { method: 'POST', body: body });
                    var result = await response.json();
                    if (response.ok && result.ok) successes++;
                    else failures++;
                } catch (error) {
                    failures++;
                }
            }
            pushButton.dataset.running = '0';
            progress.textContent = 'Abgeschlossen: ' + successes + ' erfolgreich, ' + failures + ' mit Fehlern.';
            updateSelection();
            window.setTimeout(function () { window.location.reload(); }, 1200);
        });

        updateSelection();
    })();

    document.querySelectorAll('.ord-group-row').forEach(function(row) {
        var collapseEl = document.querySelector(row.dataset.bsTarget);
        if (!collapseEl) return;
        var chevron = row.querySelector('.ord-chevron');
        collapseEl.addEventListener('show.bs.collapse', function() {
            row.classList.add('table-active');
            if (chevron) chevron.style.transform = 'rotate(90deg)';
        });
        collapseEl.addEventListener('hide.bs.collapse', function() {
            row.classList.remove('table-active');
            if (chevron) chevron.style.transform = '';
        });
    });

    // ── Navision-Status: Klick → Übertragung + Verlauf im Overlay ──────────────
    (function () {
        var ORD_CSRF = <?= json_encode($csrf) ?>;
        var modalEl  = document.getElementById('navStatusModal');
        if (!modalEl) return;
        var idfBox   = document.getElementById('nav-modal-idf');
        var statBox  = document.getElementById('nav-modal-status');
        var histBox  = document.getElementById('nav-modal-history');

        function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');}

        function fmtDate(v){
            if(!v) return '—';
            var m = String(v).match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/);
            return m ? (m[3]+'.'+m[2]+'.'+m[1]+' '+m[4]+':'+m[5]) : esc(v);
        }

        function statusBadge(status){
            var s = String(status||'').toLowerCase().trim();
            if(!s) return '<span class="badge bg-secondary" style="font-size:.7rem;">—</span>';
            if(s.indexOf('item_id')!==-1) return '<span class="badge" style="font-size:.7rem;background:#fd7e14;color:#fff;" title="'+esc(status)+'"><i class="bi bi-box-seam me-1"></i>Artikel fehlt</span>';
            if(s.indexOf('error')===0||s==='failed'||s==='failure') return '<span class="badge bg-danger" style="font-size:.7rem;">'+esc(status)+'</span>';
            var cls='bg-secondary';
            if(['success','ok','transferred','done','sent'].indexOf(s)!==-1) cls='bg-success';
            else if(['queued','transmitting','retry'].indexOf(s)!==-1) cls='bg-info text-dark';
            else if(s==='pending') cls='bg-warning text-dark';
            return '<span class="badge '+cls+'" style="font-size:.7rem;">'+esc(status)+'</span>';
        }

        // Navision-Spalte: HTTP-Code (2xx grün / sonst rot), sonst Status-Text
        function navCell(http, status){
            if (http != null && http !== '') {
                var cls = (http>=200 && http<300) ? 'bg-success' : 'bg-danger';
                return '<span class="badge '+cls+'" style="font-size:.72rem;" title="'+esc(status)+'">'+http+'</span>';
            }
            return statusBadge(status||'');
        }

        function renderHistory(history){
            if(!history || !history.length) return '<p class="text-muted small mb-0">Keine Übertragungseinträge vorhanden.</p>';
            var h = '<div class="table-responsive"><table class="table table-sm mb-0" style="font-size:.8rem;">'
                  + '<thead><tr><th>ID</th><th>Order</th><th>Status</th><th>HTTP</th><th>Aktualisiert</th><th>Fehlermeldung</th></tr></thead><tbody>';
            history.forEach(function(r){
                var http = r.http_code ? '<span class="badge '+((r.http_code>=200&&r.http_code<300)?'bg-success':'bg-danger')+'" style="font-size:.68rem;">'+r.http_code+'</span>' : '—';
                h += '<tr><td class="text-muted">'+r.id+'</td><td class="text-muted">'+r.order_id+'</td>'
                   + '<td>'+statusBadge(r.status)+'</td><td>'+http+'</td>'
                   + '<td class="text-muted">'+fmtDate(r.updated_at)+'</td>'
                   + '<td>'+(r.error_message?'<span class="text-danger">'+esc(r.error_message)+'</span>':'—')+'</td></tr>';
            });
            return h + '</tbody></table></div>';
        }

        function deriveStatus(history){
            var sent=false, item=false, err=false;
            (history||[]).forEach(function(r){
                if(r.http_code && r.http_code>=200 && r.http_code<300) sent=true;
                var s=String(r.status||'').toLowerCase();
                if(s.indexOf('item_id')!==-1) item=true;
                else if(s.indexOf('error')===0) err=true;
            });
            return sent ? 'sent' : (item ? 'error item_id' : (err ? 'error' : 'pending'));
        }

        function loadHistory(idf){
            fetch('bestellungen.php?action=status_history&idf='+encodeURIComponent(idf)+'&_='+Date.now(), {cache:'no-store'})
                .then(function(r){return r.json();})
                .then(function(d){ histBox.innerHTML = renderHistory(d.history||[]); })
                .catch(function(){ histBox.innerHTML = '<p class="text-danger small mb-0">Verlauf konnte nicht geladen werden.</p>'; });
        }

        document.querySelectorAll('.ord-sync-btn').forEach(function(btn){
            btn.addEventListener('click', function(e){
                e.stopPropagation();
                var idf = btn.dataset.idf;
                var status = String(btn.dataset.status||'').toLowerCase();
                var row = btn.closest('tr');
                var badgeEl = row ? row.querySelector('.ord-nav-badge') : null;
                idfBox.textContent = idf;
                statBox.innerHTML = '';
                histBox.innerHTML = '<div class="text-muted small"><span class="spinner-border spinner-border-sm me-1"></span>Lade Verlauf…</div>';
                bootstrap.Modal.getOrCreateInstance(modalEl).show();

                // Force-Order-Push kann bereits erfolgreiche Orders erneut übertragen.
                if (status === 'sent') {
                    if (!confirm('Diese Bestellung wurde bereits erfolgreich übertragen. Soll sie mit Force erneut an Business Central gesendet werden?')) {
                        statBox.innerHTML = '<div class="alert alert-info py-2 mb-0"><i class="bi bi-info-circle me-2"></i>Erneute Übertragung abgebrochen.</div>';
                        loadHistory(idf);
                        return;
                    }
                }

                // Übertragung initiieren
                statBox.innerHTML = '<div class="alert alert-warning py-2 mb-0"><span class="spinner-border spinner-border-sm me-2"></span>Übertragung zu Navision läuft…</div>';
                var fd = new FormData();
                fd.append('csrf_token', ORD_CSRF);
                fd.append('identifikation', idf);
                fetch('bestellungen.php?action=push_group', {method:'POST', body:fd})
                    .then(function(r){return r.json();})
                    .then(function(d){
                        if (d.error) {
                            statBox.innerHTML = '<div class="alert alert-danger py-2 mb-0"><i class="bi bi-exclamation-triangle-fill me-2"></i>'+esc(d.error)+'</div>';
                        } else {
                            var sm = d.summary||{};
                            var cls = d.ok ? 'alert-success' : 'alert-danger';
                            var icon = d.ok ? 'bi-check-circle-fill' : 'bi-exclamation-triangle-fill';
                            var head = d.fatal ? 'Sync fehlgeschlagen' : (d.ok ? 'Übertragung abgeschlossen' : 'Übertragung mit Fehlern');
                            var outBlock = (!d.ok && d.output)
                                ? '<pre class="mt-2 mb-0 p-2 rounded" style="font-size:.7rem;background:#f5f5f5;max-height:160px;overflow:auto;white-space:pre-wrap;word-break:break-all;">'+esc(d.output)+'</pre>'
                                : '';
                            statBox.innerHTML = '<div class="alert '+cls+' py-2 mb-0"><i class="bi '+icon+' me-2"></i>'
                                + '<strong>'+head+'</strong>'
                                + '<span class="small ms-2">Gesendet '+(sm.sent||0)+' · Fehler '+(sm.error||0)+' · Sonstige '+(sm.other||0)+' (von '+(sm.total||0)+')</span>'
                                + outBlock + '</div>';
                            // Navision-Spalte aktualisieren: HTTP-Code des neuesten Eintrags
                            var latest = (d.history && d.history.length) ? d.history[0] : null;
                            var lh = latest ? latest.http_code : null;
                            btn.dataset.status = (lh != null && lh >= 200 && lh < 300) ? 'sent' : (latest ? latest.status : '');
                            if (badgeEl) badgeEl.innerHTML = navCell(lh, latest ? latest.status : '');
                        }
                        histBox.innerHTML = renderHistory(d.history || []);
                        if (!d.history) loadHistory(idf);
                    })
                    .catch(function(err){
                        statBox.innerHTML = '<div class="alert alert-danger py-2 mb-0"><i class="bi bi-exclamation-triangle-fill me-2"></i>'+esc(String(err))+'</div>';
                        loadHistory(idf);
                    });
            });
        });
    })();
    </script>
    <?php
    layoutEnd();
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
        <?php
        $latestStatus  = $statuses[0] ?? null;
        $alreadySent   = in_array(strtolower((string)($latestStatus['status'] ?? '')), ['success', 'ok', 'sent', 'transferred', 'done'], true);
        if ($latestStatus): ?>
        <?= ordStatusBadge($latestStatus['status']) ?>
        <?php if ($latestStatus['updated_at']): ?>
        <span class="text-muted small">zuletzt <?= date('d.m.Y H:i', strtotime($latestStatus['updated_at'])) ?></span>
        <?php endif; ?>
        <?php endif; ?>
        <?php if (!$alreadySent): ?>
        <button type="button" id="ord-push-btn" class="btn btn-sm btn-warning"
                data-id="<?= $id ?>" data-csrf="<?= e(csrfToken()) ?>">
            <i class="bi bi-send me-1"></i>Order Push
        </button>
        <?php endif; ?>
    </div>

    <!-- Push-Ergebnis -->
    <div id="ord-push-result" class="mb-3" style="display:none;"></div>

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

    <!-- Navision-Übertragungsstatus -->
    <div class="form-section mt-4">
        <h6><i class="bi bi-arrow-left-right me-2"></i>Navision-Übertragung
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
    layoutEnd(<<<'JS'
(function () {
    var btn = document.getElementById('ord-push-btn');
    if (!btn) return;
    var resultBox = document.getElementById('ord-push-result');

    btn.addEventListener('click', function () {
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Sende…';

        var fd = new FormData();
        fd.append('csrf_token', btn.dataset.csrf);
        fd.append('id',         btn.dataset.id);

        fetch('bestellungen.php?action=push', { method: 'POST', body: fd })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                var ok   = data.ok;
                var cls  = ok ? 'alert-success' : 'alert-danger';
                var icon = ok ? 'bi-check-circle-fill' : 'bi-exclamation-triangle-fill';
                var http = data.http ? ' · HTTP ' + data.http : '';
                var body = data.response
                    ? '<pre class="mt-2 mb-0 p-2 rounded" style="font-size:.72rem;background:#f5f5f5;max-height:180px;overflow:auto;white-space:pre-wrap;word-break:break-all;">' + escHtml(data.response) + '</pre>'
                    : '';
                var errLine = data.error
                    ? '<div class="mt-1 small text-danger">' + escHtml(data.error) + '</div>'
                    : '';
                resultBox.style.display = '';
                resultBox.innerHTML = '<div class="alert ' + cls + ' py-2 mb-0">'
                    + '<i class="bi ' + icon + ' me-2"></i>'
                    + '<strong>' + (ok ? 'Erfolgreich übertragen' : 'Übertragung fehlgeschlagen') + '</strong>'
                    + '<span class="text-muted small ms-2">' + http + '</span>'
                    + errLine + body + '</div>';

                if (ok) btn.remove(); // Status ist jetzt "success" → Button nicht mehr nötig
                else    { btn.disabled = false; btn.innerHTML = '<i class="bi bi-send me-1"></i>Erneut senden'; }
            })
            .catch(function (err) {
                resultBox.style.display = '';
                resultBox.innerHTML = '<div class="alert alert-danger py-2 mb-0"><i class="bi bi-exclamation-triangle-fill me-2"></i>' + escHtml(String(err)) + '</div>';
                btn.disabled = false;
                btn.innerHTML = '<i class="bi bi-send me-1"></i>Erneut senden';
            });
    });

    function escHtml(s) {
        return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }
})();
JS);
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
