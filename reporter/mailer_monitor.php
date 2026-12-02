<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/lib/mailer_delivery.php';
require_once __DIR__ . '/layout.php';
requireModule('mailer');

if (($_GET['action'] ?? '') === 'resend' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf()) {
        setFlash('danger', 'Ungueltiges CSRF-Token.');
        header('Location: mailer_monitor.php');
        exit;
    }

    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        setFlash('danger', 'Keine gueltige Mail-ID uebergeben.');
        header('Location: mailer_monitor.php');
        exit;
    }

    try {
        $res = mailerResendById(getDb(), $id, (string)($_SESSION['admin_user'] ?? 'admin'));
        if ($res['ok']) {
            setFlash('success', 'Mail wurde erneut an ' . $res['to'] . ' gesendet.');
        } else {
            setFlash('danger', 'Mail konnte nicht erneut gesendet werden: ' . ($res['error'] ?? 'Unbekannter Fehler'));
        }
    } catch (Throwable $e) {
        setFlash('danger', 'Erneuter Versand fehlgeschlagen: ' . $e->getMessage());
    }

    header('Location: mailer_monitor.php');
    exit;
}

// ── Hilfsfunktionen ───────────────────────────────────────────────────────────

function mailerCategory(string $subject): string {
    if (str_contains($subject, 'Spende'))           return 'spende';
    if (str_contains($subject, 'Mitgliedschaft'))   return 'mitglied';
    if (str_contains($subject, 'Admin-Backend'))    return 'admin';
    if (str_contains($subject, 'SMTP-Test'))        return 'test';
    return 'sonstige';
}

function mailerCategoryLabel(string $cat): string {
    return match($cat) {
        'spende'   => 'Spende',
        'mitglied' => 'Mitglied',
        'admin'    => 'Admin-Notif.',
        'test'     => 'Test',
        default    => 'Sonstige',
    };
}

function mailerCategoryBadge(string $subject): string {
    $cat = mailerCategory($subject);
    $label = mailerCategoryLabel($cat);
    $cls   = match($cat) {
        'spende'   => 'bg-success bg-opacity-10 text-success',
        'mitglied' => 'bg-primary bg-opacity-10 text-primary',
        'admin'    => 'bg-secondary bg-opacity-10 text-secondary',
        'test'     => 'bg-warning bg-opacity-10 text-warning',
        default    => 'bg-light text-muted',
    };
    return "<span class=\"badge $cls\" style=\"font-size:.72rem;\">$label</span>";
}

function mailerRelTime(string $ts): string {
    $diff = time() - strtotime($ts);
    if ($diff < 60)    return 'gerade eben';
    if ($diff < 3600)  return 'vor ' . floor($diff / 60) . ' Min.';
    if ($diff < 86400) return 'vor ' . floor($diff / 3600) . ' Std.';
    return date('d.m. H:i', strtotime($ts));
}

function maskEmail(string $email): string {
    $parts = explode('@', $email, 2);
    if (count($parts) !== 2) return $email;
    $local  = $parts[0];
    $domain = $parts[1];
    $len    = mb_strlen($local);
    if ($len <= 2) return $local . '@' . $domain;
    return mb_substr($local, 0, 2) . str_repeat('•', max(1, $len - 3)) . mb_substr($local, -1) . '@' . $domain;
}

/**
 * Extrahiert den effektiven SMTP-Code aus einem gespeicherten smtp_response.
 * Bei Fehlern hat der tatsächlich erhaltene Code ("erhalten: NNN") Vorrang.
 * Ausschließlich finale DATA-Antwort bzw. tatsächlichen Fehler auswerten.
 */
function smtpExtractCode(?string $resp): ?int {
    return mailerSmtpCode($resp);
}

function mailerMonitorRow(array $row): array {
    $row['smtp_code'] = mailerSmtpCode($row['smtp_response'] ?? null);
    $trace = mailerSmtpTrace($row['smtp_response'] ?? null);
    $row['smtp_status'] = 'accepted';
    foreach ($trace as $entry) {
        if ($entry['status'] !== 'accepted') {
            $row['smtp_status'] = $entry['status'];
            break;
        }
    }
    if (mailerIsServiceMail($row)) {
        $delivery = mailerDelivery(getDb(), $row);
        $row['delivery_status'] = $delivery['status'];
        $row['delivery_label'] = $delivery['label'];
    }
    return $row;
}

if (($_GET['action'] ?? '') === 'delivery_statuses') {
    session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $ids = $_GET['ids'] ?? '';
    if (!is_string($ids) || !preg_match('/^[1-9]\d{0,18}(?:,[1-9]\d{0,18}){0,19}$/D', $ids)) {
        http_response_code(400);
        echo '{"ok":false}';
        exit;
    }
    try {
        $db = getDb();
        $ids = explode(',', $ids);
        $stmt = $db->prepare('SELECT id, address, smtp_response FROM mailer WHERE id IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute($ids);
        $statuses = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!mailerIsServiceMail($row)) continue;
            $delivery = mailerDelivery($db, $row);
            $statuses[] = ['id' => (string)$row['id'], 'delivery_status' => $delivery['status'],
                'delivery_label' => $delivery['label']];
        }
        echo json_encode(['ok' => true, 'rows' => $statuses], JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (PDOException $error) {
        error_log('Mailer-Statusaktualisierung fehlgeschlagen: DB-Code=' . $error->getCode());
        http_response_code(503);
        echo '{"ok":false}';
    }
    exit;
}

function smtpStatusBadge(?string $resp): string {
    $code = smtpExtractCode($resp);
    if ($code === null) return '<span class="text-muted small">–</span>';
    [$cls, $title] = match(true) {
        $code >= 200 && $code < 300 => ['bg-success bg-opacity-10 text-success', 'Vom SMTP-Server angenommen; Zustellung unbekannt'],
        $code >= 400 && $code < 500 => ['bg-warning bg-opacity-10 text-warning', 'Temp. Fehler'],
        $code >= 500                => ['bg-danger  bg-opacity-10 text-danger',  'Fehler'],
        default                     => ['bg-secondary bg-opacity-10 text-secondary', ''],
    };
    return "<span class=\"badge {$cls}\" style=\"font-size:.72rem;\" title=\"{$title}\">{$code}</span>";
}

/**
 * Versendet eine gespeicherte Mail anhand ihrer ID erneut.
 * @return array{ok:bool,id:int,to?:string,error?:string}
 */
function mailerResendById(PDO $db, int $id, string $actor): array {
    if ($id <= 0) return ['ok' => false, 'id' => $id, 'error' => 'Ungültige ID'];
    $st = $db->prepare("SELECT id, address, subject, content FROM mailer WHERE id = :id LIMIT 1");
    $st->execute([':id' => $id]);
    $mail = $st->fetch(PDO::FETCH_ASSOC);
    if (!$mail) return ['ok' => false, 'id' => $id, 'error' => 'Mail nicht gefunden'];

    $to      = trim((string)($mail['address'] ?? ''));
    $subject = (string)($mail['subject'] ?? '');
    $content = (string)($mail['content'] ?? '');

    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'id' => $id, 'to' => $to, 'error' => 'Empfängeradresse ungültig'];
    }
    if ($subject === '' || $content === '') {
        return ['ok' => false, 'id' => $id, 'to' => $to, 'error' => 'Betreff oder Inhalt fehlt'];
    }

    $mailer = new SmtpMailer();
    $source = 'mailer_monitor/resend | ' . $actor . ' | origin:' . (int)$mail['id'];
    if ($mailer->sendAndLog($db, $to, $subject, $content, $source)) {
        return ['ok' => true, 'id' => $id, 'to' => $to];
    }
    $errs = $mailer->getErrors();
    return ['ok' => false, 'id' => $id, 'to' => $to,
            'error' => !empty($errs) ? implode('; ', $errs) : 'SMTP-Versand fehlgeschlagen'];
}

// ── AJAX: Sammel-Neuversand (mehrere Mails auf einmal) ────────────────────────

if (($_GET['action'] ?? '') === 'resend_bulk' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    if (!verifyCsrf()) { echo json_encode(['ok' => false, 'error' => 'Ungültiges CSRF-Token.']); exit; }

    $raw = (string)($_POST['ids'] ?? '');
    $ids = array_values(array_unique(array_filter(
        array_map('intval', explode(',', $raw)),
        static fn($v) => $v > 0
    )));
    $ids = array_slice($ids, 0, 50); // Sicherheits-/Timeout-Grenze
    if (!$ids) { echo json_encode(['ok' => false, 'error' => 'Keine gültigen IDs übergeben.']); exit; }

    @set_time_limit(300);
    $actor   = (string)($_SESSION['admin_user'] ?? 'admin');
    $results = [];
    $sent    = 0;
    $failed  = 0;
    try {
        $db = getDb();
        foreach ($ids as $id) {
            $r = mailerResendById($db, (int)$id, $actor);
            $results[] = $r;
            $r['ok'] ? $sent++ : $failed++;
        }
        echo json_encode(['ok' => true, 'sent' => $sent, 'failed' => $failed, 'results' => $results]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage(), 'results' => $results,
                          'sent' => $sent, 'failed' => $failed]);
    }
    exit;
}

// ── AJAX: Live-Feed (neue Einträge seit letzter ID) ───────────────────────────

if (($_GET['action'] ?? '') === 'feed') {
    header('Content-Type: application/json');

    // ── Server-seitige Suche nach SMTP-Code (paginiert) ──────────────────────
    // Sucht die nächsten passenden Treffer ab dem Cursor (before_id) abwärts.
    // Der grobe LIKE-Vorfilter ist eine Obermenge; smtpExtractCode() prüft exakt.
    $smtpCode = preg_replace('/\D/', '', (string)($_GET['smtp_code'] ?? ''));
    if ($smtpCode !== '') {
        try {
            $db        = getDb();
            $cursor    = (int)($_GET['before_id'] ?? 0);   // 0 = ab neuestem
            $want      = min(50, max(1, (int)($_GET['limit'] ?? 20)));
            $needle    = '%' . $smtpCode . '%';
            $matched   = [];
            $scanned   = 0;
            $exhausted = false;
            $SCAN_CAP  = 5000;   // max. gescannte Zeilen pro Request
            $BATCH     = 300;

            while (count($matched) < $want && $scanned < $SCAN_CAP) {
                if ($cursor > 0) {
                    $stmt = $db->prepare(
                        "SELECT id, timestamp, address, subject, smtp_response
                         FROM mailer WHERE smtp_response LIKE :needle AND id < :cur
                         ORDER BY id DESC LIMIT :lim"
                    );
                    $stmt->bindValue(':cur', $cursor, PDO::PARAM_INT);
                } else {
                    $stmt = $db->prepare(
                        "SELECT id, timestamp, address, subject, smtp_response
                         FROM mailer WHERE smtp_response LIKE :needle
                         ORDER BY id DESC LIMIT :lim"
                    );
                }
                $stmt->bindValue(':needle', $needle);
                $stmt->bindValue(':lim', $BATCH, PDO::PARAM_INT);
                $stmt->execute();
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                if (!$rows) { $exhausted = true; break; }

                foreach ($rows as $r) {
                    $scanned++;
                    $cursor = (int)$r['id'];
                    $ec = smtpExtractCode($r['smtp_response'] ?? null);
                    if ($ec !== null && str_starts_with((string)$ec, $smtpCode)) {
                        $r['subject'] = fixMojibake($r['subject'] ?? '');
                        foreach ($r as $k => $v) {
                            if ($v !== null && !mb_check_encoding($v, 'UTF-8')) {
                                $r[$k] = mb_convert_encoding($v, 'UTF-8', 'UTF-8');
                            }
                        }
                        $matched[] = mailerMonitorRow($r);
                        if (count($matched) >= $want) break;
                    }
                }
                // Genug Treffer → Schleife beenden, Cursor bleibt gültig (NICHT exhausted).
                if (count($matched) >= $want) break;
                // Ganze (kurze) Charge geprüft, ohne want zu erreichen → keine weiteren Zeilen.
                if (count($rows) < $BATCH) { $exhausted = true; break; }
            }

            echo json_encode([
                'ok'             => true,
                'rows'           => $matched,
                'next_before_id' => $exhausted ? 0 : $cursor,
                'exhausted'      => $exhausted,
            ]);
        } catch (PDOException $e) {
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    $sinceId  = (int)($_GET['since_id'] ?? 0);
    $beforeId = (int)($_GET['before_id'] ?? 0);
    $limit    = min(100, max(1, (int)($_GET['limit'] ?? 20)));
    try {
        $db = getDb();

        if ($beforeId > 0) {
            $stmt = $db->prepare(
                "SELECT id, timestamp, address, subject, smtp_response
                 FROM mailer WHERE id < :before
                 ORDER BY timestamp DESC, id DESC LIMIT :lim"
            );
            $stmt->bindValue(':before', $beforeId, PDO::PARAM_INT);
            $stmt->bindValue(':lim',    $limit + 1, PDO::PARAM_INT);
        } else {
            $stmt = $db->prepare(
                "SELECT id, timestamp, address, subject, smtp_response
                 FROM mailer WHERE id > :since
                 ORDER BY timestamp DESC, id DESC LIMIT :lim"
            );
            $stmt->bindValue(':since', $sinceId, PDO::PARAM_INT);
            $stmt->bindValue(':lim',   $limit, PDO::PARAM_INT);
        }

        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $hasMore = false;
        if ($beforeId > 0 && count($rows) > $limit) {
            $hasMore = true;
            $rows = array_slice($rows, 0, $limit);
        }

        $maxId = $sinceId;
        $minId = 0;
        foreach ($rows as &$r) {
            $maxId        = max($maxId, (int)$r['id']);
            $minId        = $minId ? min($minId, (int)$r['id']) : (int)$r['id'];
            $r['subject'] = fixMojibake($r['subject'] ?? '');
            $r = mailerMonitorRow($r);
        }
        unset($r);
        echo json_encode([
            'ok' => true,
            'rows' => $rows,
            'max_id' => $maxId,
            'min_id' => $minId,
            'has_more' => $hasMore,
        ]);
    } catch (PDOException $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// ── Mail-Content ggf. von URL nachladen ───────────────────────────────────────
/**
 * Manche mailer.content-Felder enthalten statt HTML nur eine URL, die auf die
 * eigentliche Mail zeigt. In dem Fall wird der Inhalt SERVERSEITIG geladen
 * (Server-zu-Server → kein CORS) und zurückgegeben.
 *
 * Gibt null zurück, wenn der Content KEINE einzelne URL ist (dann normal anzeigen).
 * Sonst ['url'=>…, 'html'=>…, 'error'=>?string].
 *
 * SSRF-Schutz: es wird ausschließlich die EIGENE Domain (gleicher Host oder gleiche
 * registrierbare Domain, z. B. *.herzstiftung.de) geladen.
 */
function mailerMaybeLoadFromUrl(string $content): ?array
{
    $url = mailerNormalizeCorrespondenceUrl(trim($content));
    // Nur wenn der gesamte Content eine einzelne URL ist (eine Zeile, kein HTML-Tag).
    if ($url === '' || preg_match('/\s/u', $url) || strpos($url, '<') !== false) { return null; }
    if (!preg_match('#^https?://#i', $url)) { return null; }
    $parts = parse_url($url);
    if ($parts === false || empty($parts['host'])) { return null; }

    $fallback = function (string $msg) use ($url): string {
        return '<!doctype html><meta charset="utf-8"><div style="font-family:sans-serif;padding:2rem;color:#666;">'
             . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8')
             . '<br><a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener">'
             . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '</a></div>';
    };

    // Registrierbare Domain (letzte zwei Labels) bestimmen und abgleichen.
    $reg = function (string $h): string {
        $p = explode('.', strtolower($h));
        return count($p) >= 2 ? implode('.', array_slice($p, -2)) : strtolower($h);
    };
    $selfHost = preg_replace('/:\d+$/', '', strtolower((string)($_SERVER['HTTP_HOST'] ?? '')));
    $tgtHost  = strtolower($parts['host']);
    $sameDomain = $selfHost !== '' && (
        $tgtHost === $selfHost
        || $tgtHost === $reg($selfHost)
        || str_ends_with($tgtHost, '.' . $reg($selfHost))
    );
    if (!$sameDomain) {
        return ['url' => $url, 'html' => $fallback('Externe URL — aus Sicherheitsgründen nicht automatisch geladen:'), 'error' => 'external_host'];
    }

    $ctx = stream_context_create([
        'http' => ['method' => 'GET', 'timeout' => 8, 'follow_location' => 1, 'max_redirects' => 3,
                   'ignore_errors' => true, 'header' => "Accept: text/html,*/*\r\nUser-Agent: DHS-Admin-Backend MailPreview\r\n"],
        'ssl'  => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $html = @file_get_contents($url, false, $ctx);
    $status = null;
    foreach ((array)($http_response_header ?? []) as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $mm)) { $status = (int)$mm[1]; }
    }
    if ($html === false || ($status !== null && $status >= 400)) {
        return ['url' => $url, 'html' => $fallback('Inhalt der URL konnte nicht geladen werden (' . ($status ?: 'Verbindungsfehler') . '):'), 'error' => 'fetch_failed'];
    }
    if (strlen($html) > 2000000) { $html = substr($html, 0, 2000000); }

    // <base href> injizieren, damit relative Bilder/Links/CSS gegen die Quell-URL auflösen
    // (das iframe nutzt srcdoc ohne eigene Basis-URL).
    $base = '<base href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">';
    if (preg_match('/<head\b[^>]*>/i', $html)) {
        $html = preg_replace('/(<head\b[^>]*>)/i', '$1' . $base, $html, 1);
    } else {
        $html = $base . $html;
    }
    return ['url' => $url, 'html' => $html, 'error' => null];
}

if (($_GET['action'] ?? '') === 'trace_download') {
    $id = (int)($_GET['id'] ?? 0);
    $stmt = getDb()->prepare('SELECT id, timestamp, address, subject, smtp_response FROM mailer WHERE id = ?');
    $stmt->execute([$id]);
    $mail = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$mail) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Mail nicht gefunden.';
        exit;
    }
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="mail-trace-' . $id . '.txt"');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo mailerTraceReport($mail, mailerDelivery(getDb(), $mail));
    exit;
}

// ── AJAX: Mail-Vorschau ───────────────────────────────────────────────────────

if (($_GET['action'] ?? '') === 'preview') {
    header('Content-Type: application/json');
    $id = (int)($_GET['id'] ?? 0);
    if (!$id) { echo json_encode(['ok' => false]); exit; }
    try {
        $stmt = getDb()->prepare(
            "SELECT id, timestamp, address, subject, content, smtp_response FROM mailer WHERE id = :id LIMIT 1"
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $row['smtp_trace'] = mailerSmtpTrace($row['smtp_response'] ?? null);
            $row['delivery'] = mailerDelivery(getDb(), $row);
            $row['subject'] = fixMojibake($row['subject'] ?? '');
            $rawContent = (string)($row['content'] ?? '');
            // Falls der Content nur eine URL auf die eigentliche Mail ist: serverseitig laden.
            $loaded = mailerMaybeLoadFromUrl($rawContent);
            if ($loaded !== null) {
                $row['content']         = $loaded['html'];
                $row['content_from_url'] = true;
                $row['content_url']      = $loaded['url'];
                $row['content_error']    = $loaded['error'];
            } else {
                $row['content']          = fixMojibake($rawContent);
                $row['content_from_url'] = false;
            }
        }
        echo json_encode(['ok' => (bool)$row, 'mail' => $row ?: null]);
    } catch (PDOException $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// ── Seiten-Daten laden ────────────────────────────────────────────────────────

$db      = getDb();
$dbError = null;

$kpi       = ['today' => 0, 'week' => 0, 'month' => 0, 'total' => 0];
$catBreak  = [];
$feed      = [];
$maxId     = 0;
$lastTs    = null;

try {
    // KPIs
    $row = $db->query("
        SELECT
          SUM(DATE(timestamp) = CURDATE())                        AS today,
          SUM(timestamp >= DATE_SUB(NOW(), INTERVAL 7  DAY))     AS week,
          SUM(timestamp >= DATE_SUB(NOW(), INTERVAL 30 DAY))     AS month,
          COUNT(*)                                                AS total
        FROM mailer
    ")->fetch(PDO::FETCH_ASSOC);
    $kpi = [
        'today' => (int)($row['today'] ?? 0),
        'week'  => (int)($row['week']  ?? 0),
        'month' => (int)($row['month'] ?? 0),
        'total' => (int)($row['total'] ?? 0),
    ];

    // Kategorie-Aufschlüsselung (letzte 30 Tage)
    $cats = $db->query("
        SELECT subject, COUNT(*) AS cnt
        FROM mailer
        WHERE timestamp >= DATE_SUB(NOW(), INTERVAL 30 DAY)
        GROUP BY subject
        ORDER BY cnt DESC
    ")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($cats as $c) {
        $cat = mailerCategory($c['subject']);
        $catBreak[$cat] = ($catBreak[$cat] ?? 0) + (int)$c['cnt'];
    }
    arsort($catBreak);

    // Letztes Timestamp
    $lastTs = $db->query("SELECT MAX(timestamp) FROM mailer")->fetchColumn() ?: null;

    // Initialer Feed (letzte 60 Einträge)
    $feedStmt = $db->query(
        "SELECT id, timestamp, address, subject, smtp_response FROM mailer ORDER BY timestamp DESC, id DESC LIMIT 60"
    );
    $feed  = $feedStmt->fetchAll(PDO::FETCH_ASSOC);
    // Sanitize für json_encode (smtp_response kann binary/non-UTF8 enthalten)
    // fixMojibake korrigiert doppelt kodierte Umlaute aus alten Adapter-Einträgen
    foreach ($feed as &$row) {
        $row['subject'] = fixMojibake($row['subject'] ?? '');
        foreach ($row as $k => $v) {
            if ($v !== null && !mb_check_encoding($v, 'UTF-8')) {
                $row[$k] = mb_convert_encoding($v, 'UTF-8', 'UTF-8');
            }
        }
        $row = mailerMonitorRow($row);
    }
    unset($row);
    $maxId = !empty($feed) ? max(array_column($feed, 'id')) : 0;

} catch (PDOException $e) {
    $dbError = $e->getMessage();
}

// ── Tages-Verlauf (letzte 14 Tage, für Sparkline) ────────────────────────────
$dailyTrend = [];
try {
    $trend = $db->query("
        SELECT DATE(timestamp) AS day, COUNT(*) AS cnt
        FROM mailer
        WHERE timestamp >= DATE_SUB(NOW(), INTERVAL 14 DAY)
        GROUP BY DATE(timestamp)
        ORDER BY day ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($trend as $t) {
        $dailyTrend[$t['day']] = (int)$t['cnt'];
    }
} catch (PDOException $e) {}

// Sparkline-Daten: 14 Tage lückenlos
$sparkData = [];
for ($i = 13; $i >= 0; $i--) {
    $day          = date('Y-m-d', strtotime("-$i days"));
    $sparkData[]  = $dailyTrend[$day] ?? 0;
}

$csrf = csrfToken();

// ── View ──────────────────────────────────────────────────────────────────────

layoutStart('Mailer', 'mailer_monitor', 'mitglieder');
?>

<!-- ── Header-Zeile ──────────────────────────────────────────────────────────── -->
<div class="d-flex justify-content-between align-items-center mb-3">
    <h5 class="mb-0 fw-bold">
        <i class="bi bi-envelope-fill me-2 text-primary"></i>Mailer — Live-Monitor
        <span id="live-dot" class="ms-2" title="Live-Polling aktiv"
              style="display:inline-block;width:8px;height:8px;border-radius:50%;
                     background:#22c55e;vertical-align:middle;
                     animation:pulse 1.4s ease-in-out infinite;"></span>
    </h5>
    <div class="d-flex align-items-center gap-2">
        <span class="text-muted small" id="poll-status">
            <i class="bi bi-arrow-repeat me-1"></i>Pollt alle 5s
        </span>
        <button class="btn btn-outline-secondary btn-sm py-0" onclick="location.reload()">
            <i class="bi bi-arrow-clockwise"></i>
        </button>
    </div>
</div>

<style>
@keyframes pulse {
    0%,100% { opacity:1; transform:scale(1); }
    50%      { opacity:.4; transform:scale(1.5); }
}
@keyframes slide-in {
    from { opacity:0; background:#e0f2fe; }
    to   { opacity:1; background:transparent; }
}
.mail-row-new { animation: slide-in .8s ease-out forwards; }
</style>

<?php if ($dbError): ?>
<div class="alert alert-danger"><i class="bi bi-exclamation-triangle me-2"></i><?= e($dbError) ?></div>
<?php else: ?>

<!-- ── KPI-Tiles ─────────────────────────────────────────────────────────────── -->
<div class="row g-3 mb-4">

    <div class="col-6 col-md-3">
        <div class="card text-center h-100">
            <div class="card-body py-3">
                <div class="fs-2 fw-bold text-primary" id="kpi-today"><?= $kpi['today'] ?></div>
                <div class="text-muted small mt-1">
                    <i class="bi bi-calendar-day me-1"></i>Heute
                </div>
                <?php
                // Sparkline letzte 5 Tage als Mini-Balken
                $last5 = array_slice($sparkData, -5);
                $max5  = max(1, max($last5));
                echo '<div class="d-flex align-items-end justify-content-center gap-1 mt-2" style="height:20px;">';
                foreach ($last5 as $i => $v) {
                    $h = max(2, (int)round(($v / $max5) * 18));
                    $op = 0.3 + ($i / 5) * 0.7;
                    echo "<div style=\"width:8px;height:{$h}px;background:rgba(37,99,235,{$op});border-radius:2px;\" title=\"$v Mails\"></div>";
                }
                echo '</div>';
                ?>
            </div>
        </div>
    </div>

    <div class="col-6 col-md-3">
        <div class="card text-center h-100">
            <div class="card-body py-3">
                <div class="fs-2 fw-bold text-info"><?= number_format($kpi['week'], 0, ',', '.') ?></div>
                <div class="text-muted small mt-1">
                    <i class="bi bi-calendar-week me-1"></i>7 Tage
                </div>
                <div class="text-muted" style="font-size:11px;margin-top:4px;">
                    Ø <?= $kpi['week'] > 0 ? number_format($kpi['week'] / 7, 1, ',', '.') : '0' ?>/Tag
                </div>
            </div>
        </div>
    </div>

    <div class="col-6 col-md-3">
        <div class="card text-center h-100">
            <div class="card-body py-3">
                <div class="fs-2 fw-bold text-success"><?= number_format($kpi['month'], 0, ',', '.') ?></div>
                <div class="text-muted small mt-1">
                    <i class="bi bi-calendar-month me-1"></i>30 Tage
                </div>
                <div class="text-muted" style="font-size:11px;margin-top:4px;">
                    Ø <?= $kpi['month'] > 0 ? number_format($kpi['month'] / 30, 1, ',', '.') : '0' ?>/Tag
                </div>
            </div>
        </div>
    </div>

    <div class="col-6 col-md-3">
        <div class="card text-center h-100">
            <div class="card-body py-3">
                <div class="fs-2 fw-bold text-secondary"><?= number_format($kpi['total'], 0, ',', '.') ?></div>
                <div class="text-muted small mt-1">
                    <i class="bi bi-envelope-fill me-1"></i>Gesamt
                </div>
                <?php if ($lastTs): ?>
                <div class="text-muted" style="font-size:11px;margin-top:4px;">
                    Letzte: <?= mailerRelTime($lastTs) ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- ── Hauptbereich ───────────────────────────────────────────────────────────── -->
<div class="row g-4">

<!-- ── Kategorie-Breakdown ───────────────────────────────────────────────────── -->
<div class="col-lg-4">
    <div class="card h-100">
        <div class="card-header py-2">
            <span class="fw-semibold small">
                <i class="bi bi-pie-chart me-1"></i>Kategorien — 30 Tage
            </span>
        </div>
        <?php
        $catTotal30 = array_sum($catBreak);
        $catColors  = [
            'spende'   => ['bg' => '#22c55e', 'cls' => 'text-success',   'icon' => 'bi-heart-fill'],
            'mitglied' => ['bg' => '#3b82f6', 'cls' => 'text-primary',   'icon' => 'bi-patch-check-fill'],
            'admin'    => ['bg' => '#6b7280', 'cls' => 'text-secondary', 'icon' => 'bi-bell-fill'],
            'test'     => ['bg' => '#f59e0b', 'cls' => 'text-warning',   'icon' => 'bi-wrench-adjustable'],
            'sonstige' => ['bg' => '#e5e7eb', 'cls' => 'text-muted',     'icon' => 'bi-three-dots'],
        ];
        ?>
        <div class="card-body p-0">
            <?php if (empty($catBreak)): ?>
            <div class="p-3 text-muted small">Noch keine Daten.</div>
            <?php else: ?>

            <!-- Balken-Visualisierung -->
            <div class="px-3 pt-3 pb-2">
                <div class="d-flex w-100 rounded overflow-hidden" style="height:10px;">
                <?php foreach ($catBreak as $cat => $cnt):
                    $pct = $catTotal30 > 0 ? round($cnt / $catTotal30 * 100) : 0;
                    $col = $catColors[$cat] ?? $catColors['sonstige'];
                ?>
                    <div style="width:<?= $pct ?>%;background:<?= $col['bg'] ?>;"
                         title="<?= mailerCategoryLabel($cat) ?>: <?= $cnt ?>"></div>
                <?php endforeach; ?>
                </div>
            </div>

            <table class="table table-sm table-hover mb-0" style="font-size:13px;">
                <tbody>
                <?php foreach ($catBreak as $cat => $cnt):
                    $col = $catColors[$cat] ?? $catColors['sonstige'];
                    $pct = $catTotal30 > 0 ? round($cnt / $catTotal30 * 100) : 0;
                ?>
                <tr>
                    <td class="ps-3" style="width:26px;">
                        <i class="bi <?= $col['icon'] ?> <?= $col['cls'] ?>" style="font-size:.85rem;"></i>
                    </td>
                    <td><?= mailerCategoryLabel($cat) ?></td>
                    <td class="text-end fw-semibold"><?= number_format($cnt, 0, ',', '.') ?></td>
                    <td class="text-end pe-3 text-muted" style="width:44px;"><?= $pct ?>%</td>
                </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot class="table-light">
                    <tr>
                        <td colspan="2" class="ps-3 fw-semibold small">Gesamt</td>
                        <td class="text-end fw-bold"><?= number_format($catTotal30, 0, ',', '.') ?></td>
                        <td class="pe-3 text-end text-muted small">100%</td>
                    </tr>
                </tfoot>
            </table>

            <?php endif; ?>
        </div>

        <!-- Tages-Verlauf (14-Tage-Sparkline) -->
        <div class="card-footer py-2 px-3">
            <div class="text-muted small mb-1">Verlauf (14 Tage)</div>
            <div class="d-flex align-items-end gap-1" style="height:32px;">
            <?php
            $sparkMax = max(1, max($sparkData));
            foreach ($sparkData as $i => $v):
                $h   = max(2, (int)round(($v / $sparkMax) * 30));
                $age = 13 - $i;
                $op  = 0.25 + ($i / 13) * 0.75;
                $lbl = date('d.m.', strtotime("-{$age} days")) . ": $v";
            ?>
            <div style="flex:1;height:<?= $h ?>px;background:rgba(37,99,235,<?= $op ?>);
                        border-radius:2px 2px 0 0;" title="<?= $lbl ?>"></div>
            <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>

<!-- ── Live-Feed ─────────────────────────────────────────────────────────────── -->
<div class="col-lg-8">
    <div class="card">
        <div class="card-header py-2 d-flex justify-content-between align-items-center">
            <span class="fw-semibold small">
                <i class="bi bi-rss me-1"></i>Live-Feed
            </span>
            <div class="d-flex align-items-center gap-2">
                <!-- Filter: SMTP-Code -->
                <div class="input-group input-group-sm" style="width:120px;">
                    <span class="input-group-text py-0 px-2" style="font-size:11px;">SMTP</span>
                    <input id="smtp-filter" type="text" inputmode="numeric" maxlength="3"
                           class="form-control py-0" style="font-size:12px;"
                           placeholder="Code…"
                           title="Nach SMTP-Code suchen – z. B. 550 (exakt) oder 5 für alle 5xx. Lädt Treffer aus der gesamten Historie nach."
                           oninput="onSmtpInput()">
                    <button type="button" class="btn btn-outline-secondary py-0 px-1" style="font-size:11px;"
                            title="SMTP-Suche zurücksetzen"
                            onclick="document.getElementById('smtp-filter').value='';onSmtpInput();">
                        <i class="bi bi-x"></i>
                    </button>
                </div>
                <!-- Filter: Kategorie -->
                <select id="cat-filter" class="form-select form-select-sm py-0"
                        style="width:auto;font-size:12px;" onchange="applyFilter()">
                    <option value="">Alle Kategorien</option>
                    <option value="spende">Spende</option>
                    <option value="mitglied">Mitglied</option>
                    <option value="admin">Admin-Notif.</option>
                    <option value="test">Test</option>
                    <option value="sonstige">Sonstige</option>
                </select>
                <span id="feed-count" class="badge bg-secondary" style="font-size:11px;">
                    <?= count($feed) ?>
                </span>
            </div>
        </div>

        <!-- Sammel-Aktionsleiste (nur sichtbar bei Auswahl) -->
        <div id="bulk-bar" class="d-flex align-items-center gap-2 flex-wrap px-3 py-2 border-bottom bg-light d-none">
            <span class="small"><strong id="bulk-count">0</strong>&nbsp;ausgewählt</span>
            <button id="bulk-resend-btn" class="btn btn-sm btn-primary py-0" onclick="bulkResend()" disabled>
                <i class="bi bi-send-check me-1"></i>Ausgewählte erneut senden
            </button>
            <button class="btn btn-sm btn-outline-secondary py-0" onclick="clearSelection()">Auswahl aufheben</button>
            <span id="bulk-status" class="small ms-1"></span>
        </div>

        <table class="table table-sm table-hover mb-0" style="font-size:12px;">
            <thead class="table-light">
                <tr>
                    <th style="width:34px;" class="text-center">
                        <input type="checkbox" class="form-check-input" id="check-all"
                               title="Sichtbare auswählen" onclick="toggleSelectAll(this.checked)">
                    </th>
                    <th style="width:110px;">Zeit</th>
                    <th style="width:80px;">Typ</th>
                    <th>Empfänger</th>
                    <th>Betreff</th>
                    <th>Versandstatus</th>
                    <th style="width:36px;"></th>
                </tr>
            </thead>
            <tbody id="feed-body"></tbody>
        </table>

        <div class="card-footer py-2 px-3 d-flex justify-content-between align-items-center"
             style="font-size:11px;">
            <div class="d-flex align-items-center gap-2">
                <span id="live-controls" class="d-flex align-items-center gap-1">
                    <button class="btn btn-outline-secondary btn-sm py-0 px-2" id="btn-feed-newer"
                            style="font-size:11px;" onclick="feedNav(-1)" disabled>
                        <i class="bi bi-chevron-up"></i> Neuer
                    </button>
                    <span id="feed-page-info" class="text-muted px-1">–</span>
                    <button class="btn btn-outline-secondary btn-sm py-0 px-2" id="btn-feed-older"
                            style="font-size:11px;" onclick="feedNav(1)" disabled>
                        Älter <i class="bi bi-chevron-down"></i>
                    </button>
                </span>
                <span id="search-controls" class="d-none align-items-center gap-1">
                    <button class="btn btn-outline-primary btn-sm py-0 px-2" id="btn-search-more"
                            style="font-size:11px;" onclick="loadSearch(true)">
                        <i class="bi bi-arrow-down-circle"></i> Weitere 20 laden
                    </button>
                    <span id="search-info" class="text-muted px-1"></span>
                </span>
            </div>
            <span class="text-muted" id="last-poll">Gestartet <?= date('H:i:s') ?></span>
            <span id="new-count" class="badge bg-primary" style="display:none;"></span>
        </div>
    </div>
</div>

</div><!-- /row -->

<!-- ── Mail-Vorschau Modal ────────────────────────────────────────────────────── -->
<div class="modal fade" id="mailModal" tabindex="-1">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header py-2">
                <div>
                    <div class="fw-semibold" id="modal-subject" style="font-size:.95rem;"></div>
                    <div class="text-muted small">
                        <span id="modal-address"></span>
                        &bull;
                        <span id="modal-timestamp"></span>
                        <span id="modal-source" style="display:none;"></span>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="px-3 pt-2 pb-1 border-bottom bg-light">
                <form method="POST" action="mailer_monitor.php?action=resend" class="d-flex align-items-center gap-2" onsubmit="return confirm('Diese Mail erneut versenden? Bei bereits erfolgter oder unklarer SMTP-Annahme kann eine doppelte Mail entstehen. Zuerst Nachverfolgung prüfen.');">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="id" id="resend-mail-id" value="">
                    <button type="submit" class="btn btn-sm btn-primary" id="btn-resend-mail" disabled>
                        <i class="bi bi-send-check me-1"></i>Erneut senden
                    </button>
                    <a class="btn btn-sm btn-outline-secondary d-none" id="btn-mail-trace">Nachverfolgung exportieren</a>
                    <span class="text-muted small">Versendet den aktuell angezeigten Mail-Inhalt erneut an denselben Empfaenger.</span>
                </form>
            </div>
            <div class="modal-body p-0 d-flex flex-column" style="height:70vh;">
                <div style="flex:1;position:relative;overflow:hidden;">
                    <div id="modal-loading"
                         style="position:absolute;inset:0;display:flex;align-items:center;
                                justify-content:center;background:#fff;z-index:2;">
                        <span class="spinner-border spinner-border-sm me-2 text-muted"></span>
                        <span class="text-muted">Lade Inhalt…</span>
                    </div>
                    <iframe id="mail-iframe"
                            sandbox="allow-same-origin"
                            style="width:100%;height:100%;border:none;"
                            srcdoc=""></iframe>
                </div>
                <div id="smtp-detail-bar" style="display:none;flex:0 0 auto;
                     border-top:1px solid #e5e7eb;background:#f8f9fa;padding:.55rem .75rem;max-height:40vh;overflow:auto;">
                    <div id="smtp-detail-inner" style="font-size:12px;"></div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php endif; ?>

<script>
// ── Feed-State ────────────────────────────────────────────────────────────────
const FEED_PAGE  = 20;
let feedEntries  = <?= json_encode(array_values($feed), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?: '[]' ?>;
let feedPage     = 0;
let maxId        = feedEntries.length ? Math.max(...feedEntries.map(f => +f.id)) : 0;
let hasMoreOlder = feedEntries.length >= 60;
let newSinceLoad = 0;
let pollTimer;

// ── Auswahl (Checkboxen) + Suche ──────────────────────────────────────────────
const CSRF_TOKEN    = <?= json_encode($csrf) ?>;
let selectedIds     = new Set();   // ausgewählte Mail-IDs (persistiert über Seiten/Modi)
let searchMode      = false;
let searchCode      = '';
let searchEntries   = [];
let searchCursor    = 0;           // next_before_id für „Weitere laden"
let searchExhausted = false;
let searchLoading   = false;
let smtpDebounce;

// ── Kategorie-Label + Badge (JS-Spiegel der PHP-Funktionen) ──────────────────
function catOf(subject) {
    const s = subject ?? '';
    if (s.includes('Spende'))          return 'spende';
    if (s.includes('Mitgliedschaft'))  return 'mitglied';
    if (s.includes('Admin-Backend'))   return 'admin';
    if (s.includes('SMTP-Test'))       return 'test';
    return 'sonstige';
}
function catLabel(cat) {
    return {spende:'Spende', mitglied:'Mitglied', admin:'Admin-Notif.', test:'Test'}[cat] ?? 'Sonstige';
}
function catBadge(subject) {
    const cat = catOf(subject);
    const cls = {
        spende:   'bg-success bg-opacity-10 text-success',
        mitglied: 'bg-primary bg-opacity-10 text-primary',
        admin:    'bg-secondary bg-opacity-10 text-secondary',
        test:     'bg-warning bg-opacity-10 text-warning',
    }[cat] ?? 'bg-light text-muted';
    return `<span class="badge ${cls}" style="font-size:.72rem;">${catLabel(cat)}</span>`;
}
function maskEmail(email) {
    if (!email) return '–';
    const [local, domain] = email.split('@');
    if (!domain) return email;
    if (local.length <= 2) return email;
    return local.slice(0,2) + '•'.repeat(Math.max(1, local.length-3)) + local.slice(-1) + '@' + domain;
}
function relTime(ts) {
    const diff = (Date.now() - new Date(ts).getTime()) / 1000;
    if (diff < 60)    return 'gerade eben';
    if (diff < 3600)  return `vor ${Math.floor(diff/60)} Min.`;
    if (diff < 86400) return `vor ${Math.floor(diff/3600)} Std.`;
    const d = new Date(ts);
    return d.toLocaleString('de-DE', {day:'2-digit',month:'2-digit',hour:'2-digit',minute:'2-digit'});
}

// ── Feed-Rendering ────────────────────────────────────────────────────────────
function buildFeedRow(m) {
    const checked = selectedIds.has(String(m.id)) ? 'checked' : '';
    return `<td class="text-center"><input type="checkbox" class="form-check-input feed-check" data-id="${+m.id}" ${checked}
                onclick="event.stopPropagation(); toggleSelect(${+m.id}, this.checked)"></td>
            <td class="text-muted text-nowrap" title="${e(m.timestamp)}">${relTime(m.timestamp)}</td>
            <td>${catBadge(m.subject)}</td>
            <td class="text-truncate" style="max-width:180px;" title="${e(m.address)}">${maskEmail(m.address)}</td>
            <td class="text-truncate" style="max-width:260px;" title="${e(m.subject)}">${e(m.subject)}</td>
            <td class="delivery-status">${deliveryBadge(m)}</td>
            <td><button class="btn btn-outline-secondary btn-sm py-0 px-1" style="font-size:11px;"
                        title="Mail-Inhalt anzeigen" onclick="showPreview(${+m.id})">
                    <i class="bi bi-eye"></i></button></td>`;
}

function renderFeedPage(page) {
    feedPage       = page;
    const filter   = document.getElementById('cat-filter').value;
    const body     = document.getElementById('feed-body');
    const start    = page * FEED_PAGE;
    const slice    = feedEntries.slice(start, start + FEED_PAGE);
    const total    = feedEntries.length;

    body.innerHTML = '';
    if (slice.length === 0) {
        body.innerHTML = `<tr><td colspan="7" class="text-center text-muted py-4">
            <i class="bi bi-inbox me-2"></i>Noch keine Mails vorhanden.</td></tr>`;
    } else {
        slice.forEach(m => {
            const cat = catOf(m.subject);
            const tr  = document.createElement('tr');
            tr.dataset.id      = m.id;
            tr.dataset.cat     = cat;
            tr.dataset.smtp    = m.smtp_code ?? '';
            tr.dataset.address = m.address;
            tr.dataset.subject = m.subject;
            if (filter && cat !== filter) tr.style.display = 'none';
            tr.innerHTML = buildFeedRow(m);
            body.appendChild(tr);
        });
    }

    const from = total ? start + 1 : 0;
    const to   = Math.min(start + FEED_PAGE, total);
    document.getElementById('feed-page-info').textContent = total ? `${from}–${to} / ${total}` : '–';
    document.getElementById('btn-feed-newer').disabled = page === 0;
    document.getElementById('btn-feed-older').disabled = (to >= total && !hasMoreOlder);
    applyFilter();
}

async function loadOlderFeed(limit = 60) {
    if (!feedEntries.length || !hasMoreOlder) return false;

    const oldestId = Math.min(...feedEntries.map(f => +f.id));
    const btnOlder = document.getElementById('btn-feed-older');
    const oldHtml  = btnOlder ? btnOlder.innerHTML : '';
    if (btnOlder) {
        btnOlder.disabled = true;
        btnOlder.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';
    }

    try {
        const res = await fetch(`mailer_monitor.php?action=feed&before_id=${oldestId}&limit=${limit}`);
        const data = await res.json();
        if (!data?.ok) return false;

        const existingIds = new Set(feedEntries.map(f => String(f.id)));
        const older = (data.rows || []).filter(r => !existingIds.has(String(r.id)));
        if (older.length) {
            feedEntries = [...feedEntries, ...older];
        }

        hasMoreOlder = !!data.has_more;
        return older.length > 0;
    } catch (err) {
        return false;
    } finally {
        if (btnOlder) {
            btnOlder.innerHTML = oldHtml;
        }
    }
}

async function feedNav(dir) {
    const next = feedPage + dir;
    if (next < 0) return;

    if (next * FEED_PAGE >= feedEntries.length) {
        const loaded = await loadOlderFeed();
        if (!loaded && next * FEED_PAGE >= feedEntries.length) {
            renderFeedPage(feedPage);
            return;
        }
    }

    renderFeedPage(next);
}

// ── Aktiver Filter ────────────────────────────────────────────────────────────
function applyFilter() {
    const filter = document.getElementById('cat-filter').value;
    const codeIn = (document.getElementById('smtp-filter')?.value || '').replace(/\D/g, '');
    const rows   = document.querySelectorAll('#feed-body tr[data-cat]');
    let visible  = 0;
    rows.forEach(r => {
        const catOk  = !filter || r.dataset.cat === filter;
        const code   = r.dataset.smtp || '';
        // Präfix-Match: "550" → exakt, "5" → alle 5xx. Zeilen ohne Code werden bei aktivem Filter ausgeblendet.
        const codeOk = !codeIn || (code !== '' && code.startsWith(codeIn));
        const show   = catOk && codeOk;
        r.style.display = show ? '' : 'none';
        if (show) visible++;
    });
    document.getElementById('feed-count').textContent = visible;
}

// ── Polling ───────────────────────────────────────────────────────────────────
async function poll() {
    const dot = document.getElementById('live-dot');
    try {
        const res  = await fetch(`mailer_monitor.php?action=feed&since_id=${maxId}&limit=20`);
        const data = await res.json();
        if (!data.ok) return;

        if (data.rows.length > 0) {
            // Neueste zuerst, dann vor bestehende feedEntries stellen
            const sorted = [...data.rows].sort((a, b) => +b.id - +a.id);
            feedEntries  = [...sorted, ...feedEntries];
            maxId        = data.max_id;
            newSinceLoad += data.rows.length;

            // KPI today hochzählen
            const kpiEl = document.getElementById('kpi-today');
            if (kpiEl) kpiEl.textContent = +kpiEl.textContent + data.rows.length;

            // Im Such-Modus die angezeigte Trefferliste nicht überschreiben.
            if (searchMode) {
                // nichts rendern – neue Mails erscheinen nach erneuter Suche
            } else if (feedPage === 0) {
                // Benutzer sieht erste Seite → sofort aktualisieren
                renderFeedPage(0);
            } else {
                // Benutzer blättert → nur Zähler + Button aktualisieren
                const total = feedEntries.length;
                const start = feedPage * FEED_PAGE;
                document.getElementById('feed-page-info').textContent =
                    `${start + 1}–${Math.min(start + FEED_PAGE, total)} / ${total}`;
                document.getElementById('btn-feed-newer').disabled = false;
            }

            const nb = document.getElementById('new-count');
            nb.textContent   = `+${newSinceLoad} neu`;
            nb.style.display = '';

            dot.style.background = '#22c55e';
        }

        document.getElementById('last-poll').textContent =
            'Letzter Poll: ' + new Date().toLocaleTimeString('de-DE');

    } catch (err) {
        dot.style.background = '#ef4444';
        document.getElementById('poll-status').innerHTML =
            '<i class="bi bi-exclamation-triangle me-1 text-danger"></i>Poll-Fehler';
    }
}

function e(str) {
    return String(str ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}

function smtpBadge(code, status) {
    if (!code) return status === 'failed'
        ? '<span class="badge bg-danger" title="Kein SMTP-Annahmenachweis">Fehler</span>'
        : '<span class="badge bg-secondary" title="Annahme unbekannt; vor Neuversand prüfen">?</span>';
    const [cls, title] = code >= 500 ? ['bg-danger bg-opacity-10 text-danger', 'Fehler']
                       : code >= 400 ? ['bg-warning bg-opacity-10 text-warning', 'Temp. Fehler']
                       : code >= 200 ? ['bg-success bg-opacity-10 text-success', 'Vom SMTP-Server angenommen; Zustellung unbekannt']
                       :               ['bg-secondary bg-opacity-10 text-secondary', ''];
    return `<span class="badge ${cls}" style="font-size:.72rem;" title="${title}">${code}</span>`;
}

async function refreshDeliveryStatuses() {
    if (document.hidden) return;
    const entries = searchMode ? searchEntries : feedEntries;
    const visible = new Set([...document.querySelectorAll('#feed-body tr[data-id]')]
        .filter(row => row.style.display !== 'none').map(row => row.dataset.id));
    const candidates = entries.filter(row => row.delivery_status && visible.has(String(row.id))).slice(0, 20);
    if (!candidates.length) return;
    try {
        const ids = candidates.map(row => row.id).join(',');
        const response = await fetch(`mailer_monitor.php?action=delivery_statuses&ids=${encodeURIComponent(ids)}`);
        if (!response.ok || response.redirected) throw new Error('Versandstatus nicht verfügbar');
        const data = await response.json();
        for (const patch of data.rows) {
            for (const entry of [...feedEntries, ...searchEntries]) {
                if (String(entry.id) === patch.id) {
                    entry.delivery_status = patch.delivery_status;
                    entry.delivery_label = patch.delivery_label;
                }
            }
            const cell = document.querySelector(`#feed-body tr[data-id="${patch.id}"] .delivery-status`);
            if (cell) cell.innerHTML = deliveryBadge(patch);
        }
    } catch (error) {
        console.warn('Versandstatus konnte nicht aktualisiert werden.', error);
    }
}
setInterval(refreshDeliveryStatuses, 30000);

function deliveryBadge(mail) {
    if (!mail.delivery_label) return smtpBadge(mail.smtp_code, mail.smtp_status);
    const color = ({ bounced: 'danger', failed: 'danger', deferred: 'warning',
        delivered: 'success', relayed: 'primary', queued: 'info', accepted: 'secondary' })[mail.delivery_status] || 'secondary';
    return `<span class="badge text-bg-${color} text-wrap">${e(mail.delivery_label)}</span>`;
}

function renderSmtpDetail(trace, delivery) {
    const bar   = document.getElementById('smtp-detail-bar');
    const inner = document.getElementById('smtp-detail-inner');
    if (!trace?.length) { bar.style.display = 'none'; return; }

    const row = (lbl, val) =>
        `<div class="d-flex gap-2 align-items-baseline">
           <span class="text-muted" style="min-width:110px;font-size:11px;flex-shrink:0;">${lbl}</span>
           <span class="font-monospace" style="font-size:11.5px;word-break:break-all;">${val}</span>
         </div>`;

    let html = '';
    if (delivery) {
        html += `<div class="mb-3"><strong>Versandverlauf: ${e(delivery.label)}</strong><ol class="small mb-1">`;
        for (const event of delivery.events) {
            const date = event.at ? new Date(event.at).toLocaleString('de-DE') : 'Zeit unbekannt';
            html += `<li>${e(date)} · ${e(event.label)}${event.code ? ` (${e(event.code)})` : ''}</li>`;
        }
        html += `</ol><div class="small text-muted">${e(delivery.coverage)}</div></div>`;
    }
    html += '<div class="alert alert-info py-2 small">SMTP-Annahme und Weitergabe bestätigen nicht den Eingang im Zielpostfach. '
        + 'Lesen, Spam oder Quarantäne sind nicht sichtbar. Das DSN-Postfach wird hier nicht automatisch abgerufen.</div>';
    trace.forEach((r, i) => {
        const color = r.status === 'accepted' ? 'success' : r.status === 'failed' ? 'danger' : 'warning';
        if (i > 0) html += '<hr class="my-2">';
        html += `<strong class="text-${color}">${e(r.label)}</strong>`;
        if (r.code) html += ` <span class="badge bg-${color}">${e(r.code)}</span>`;
        html += '<div class="d-flex flex-column gap-1 mt-1">';
        const labels = {
            recipient: 'Empfänger', started_at: 'Versuch gestartet', server: 'SMTP-Server',
            envelope_from: 'Envelope / DSN-Ziel', message_id: 'Message-ID',
            attempt_id: 'Versuch / ENVID', accepted_at: 'SMTP-Annahme', acceptance_response: 'Serverantwort',
            queue_id: 'Queue-ID', server_message_id: 'Server-Message-ID', dsn: 'DSN-Anforderung',
            warning: 'Warnung', error: 'Fehler'
        };
        Object.entries(labels).forEach(([key, label]) => { if (r[key]) html += row(label, e(r[key])); });
        html += '<details><summary>SMTP-Rohdialog</summary><pre class="small text-wrap">' + e(r.raw) + '</pre></details></div>';
    });

    inner.innerHTML   = html;
    bar.style.display = '';
}

// ── Auswahl / Checkboxen ──────────────────────────────────────────────────────
function toggleSelect(id, checked) {
    if (checked) selectedIds.add(String(id)); else selectedIds.delete(String(id));
    updateBulkBar();
    syncCheckAll();
}
function toggleSelectAll(checked) {
    document.querySelectorAll('#feed-body tr[data-id]').forEach(tr => {
        if (tr.style.display === 'none') return;          // nur sichtbare Zeilen
        const box = tr.querySelector('.feed-check');
        if (box) box.checked = checked;
        if (checked) selectedIds.add(String(tr.dataset.id));
        else         selectedIds.delete(String(tr.dataset.id));
    });
    updateBulkBar();
}
function clearSelection() {
    selectedIds.clear();
    document.querySelectorAll('#feed-body .feed-check').forEach(b => b.checked = false);
    const ca = document.getElementById('check-all');
    if (ca) { ca.checked = false; ca.indeterminate = false; }
    document.getElementById('bulk-status').innerHTML = '';
    updateBulkBar();
}
function syncCheckAll() {
    const boxes = [...document.querySelectorAll('#feed-body .feed-check')];
    const ca = document.getElementById('check-all');
    if (!ca) return;
    const anyChecked = boxes.some(b => b.checked);
    const allChecked = boxes.length > 0 && boxes.every(b => b.checked);
    ca.checked = allChecked;
    ca.indeterminate = anyChecked && !allChecked;
}
function updateBulkBar() {
    const cnt = selectedIds.size;
    document.getElementById('bulk-count').textContent = cnt;
    document.getElementById('bulk-bar').classList.toggle('d-none', cnt === 0);
    document.getElementById('bulk-resend-btn').disabled = cnt === 0;
}

// ── Sammel-Neuversand ─────────────────────────────────────────────────────────
async function bulkResend() {
    const ids = [...selectedIds];
    if (!ids.length) return;
    if (!confirm(`${ids.length} ausgewählte Mail(s) erneut versenden? Bei erfolgter oder unklarer SMTP-Annahme drohen doppelte Mails. Zuerst Nachverfolgung prüfen.`)) return;

    const btn     = document.getElementById('bulk-resend-btn');
    const status  = document.getElementById('bulk-status');
    const oldHtml = btn.innerHTML;
    btn.disabled  = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Sende…';
    status.innerHTML = '';

    try {
        const fd = new FormData();
        fd.append('csrf_token', CSRF_TOKEN);
        fd.append('ids', ids.join(','));
        const res  = await fetch('mailer_monitor.php?action=resend_bulk', { method: 'POST', body: fd });
        const data = await res.json();
        if (!data.ok) {
            status.innerHTML = `<span class="text-danger">Fehler: ${e(data.error || 'unbekannt')}</span>`;
            return;
        }
        // Erfolgreiche aus Auswahl entfernen, fehlgeschlagene markiert lassen
        const failed = [];
        (data.results || []).forEach(r => {
            if (r.ok) {
                selectedIds.delete(String(r.id));
                const box = document.querySelector(`#feed-body .feed-check[data-id="${r.id}"]`);
                if (box) box.checked = false;
            } else {
                failed.push(r);
            }
        });
        let msg = `<span class="text-success"><i class="bi bi-check-circle me-1"></i>${data.sent} gesendet</span>`;
        if (data.failed) {
            msg += ` · <span class="text-danger">${data.failed} fehlgeschlagen</span>`;
            msg += `<div class="small text-danger mt-1">`
                 + failed.map(f => `#${f.id} ${e(f.to || '')}: ${e(f.error || '')}`).join('<br>')
                 + `</div>`;
        }
        status.innerHTML = msg;
        updateBulkBar();
        syncCheckAll();
    } catch (err) {
        status.innerHTML = `<span class="text-danger">Netzwerkfehler: ${e(err.message)}</span>`;
    } finally {
        btn.innerHTML = oldHtml;
        btn.disabled  = selectedIds.size === 0;
    }
}

// ── SMTP-Code-Suche (server-seitig, paginiert) ────────────────────────────────
function onSmtpInput() {
    clearTimeout(smtpDebounce);
    smtpDebounce = setTimeout(() => {
        const code = (document.getElementById('smtp-filter').value || '').replace(/\D/g, '');
        if (code === searchCode && (code === '' || searchMode)) return;
        searchCode = code;
        if (code === '') exitSearch(); else startSearch();
    }, 350);
}
function setSearchControls(active) {
    document.getElementById('live-controls').classList.toggle('d-none', active);
    const sc = document.getElementById('search-controls');
    sc.classList.toggle('d-none', !active);
    sc.classList.toggle('d-flex', active);
}
async function startSearch() {
    searchMode      = true;
    searchEntries   = [];
    searchCursor    = 0;
    searchExhausted = false;
    setSearchControls(true);
    document.getElementById('feed-body').innerHTML =
        `<tr><td colspan="7" class="text-center text-muted py-4">
            <span class="spinner-border spinner-border-sm me-2"></span>Suche SMTP-Code „${e(searchCode)}"…</td></tr>`;
    await loadSearch(false);
}
async function loadSearch(more) {
    if (searchLoading) return;
    if (more && searchExhausted) return;
    searchLoading = true;
    const moreBtn = document.getElementById('btn-search-more');
    if (moreBtn && more) { moreBtn.disabled = true; moreBtn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>'; }
    try {
        const url  = `mailer_monitor.php?action=feed&smtp_code=${encodeURIComponent(searchCode)}&before_id=${searchCursor}&limit=20`;
        const res  = await fetch(url);
        const data = await res.json();
        if (!data.ok) {
            document.getElementById('feed-body').innerHTML =
                `<tr><td colspan="7" class="text-center text-danger py-4">Fehler: ${e(data.error || '')}</td></tr>`;
            return;
        }
        const seen = new Set(searchEntries.map(x => String(x.id)));
        (data.rows || []).forEach(r => { if (!seen.has(String(r.id))) searchEntries.push(r); });
        searchCursor    = data.next_before_id || 0;
        searchExhausted = !!data.exhausted || searchCursor === 0;
        renderSearch();
    } catch (err) {
        document.getElementById('feed-body').innerHTML =
            `<tr><td colspan="7" class="text-center text-danger py-4">Netzwerkfehler: ${e(err.message)}</td></tr>`;
    } finally {
        searchLoading = false;
        if (moreBtn) { moreBtn.innerHTML = '<i class="bi bi-arrow-down-circle"></i> Weitere 20 laden'; moreBtn.disabled = searchExhausted; }
    }
}
function renderSearch() {
    const body = document.getElementById('feed-body');
    body.innerHTML = '';
    if (!searchEntries.length) {
        body.innerHTML = `<tr><td colspan="7" class="text-center text-muted py-4">
            <i class="bi bi-search me-2"></i>Keine Mails mit SMTP-Code „${e(searchCode)}" gefunden.</td></tr>`;
    } else {
        searchEntries.forEach(m => {
            const cat = catOf(m.subject);
            const tr  = document.createElement('tr');
            tr.dataset.id      = m.id;
            tr.dataset.cat     = cat;
            tr.dataset.smtp    = m.smtp_code ?? '';
            tr.dataset.address = m.address;
            tr.dataset.subject = m.subject;
            tr.innerHTML = buildFeedRow(m);
            body.appendChild(tr);
        });
    }
    document.getElementById('search-info').textContent =
        `${searchEntries.length} Treffer${searchExhausted ? '' : ' (weitere möglich)'}`;
    const mb = document.getElementById('btn-search-more');
    if (mb) mb.disabled = searchExhausted || searchLoading;
    applyFilter();     // Kategorie-Filter zusätzlich anwenden
    syncCheckAll();
}
function exitSearch() {
    searchMode      = false;
    searchEntries   = [];
    searchExhausted = false;
    setSearchControls(false);
    renderFeedPage(0);
}

// Initiales Rendering + Polling starten
try { renderFeedPage(0); } catch(err) {
    document.getElementById('feed-body').innerHTML =
        `<tr><td colspan="7" class="text-center text-danger py-4"><i class="bi bi-exclamation-triangle me-2"></i>Fehler beim Laden: ${err.message}</td></tr>`;
}
pollTimer = setInterval(poll, 5000);

// Beim Seitenverlassen stoppen
document.addEventListener('visibilitychange', () => {
    if (document.hidden) {
        clearInterval(pollTimer);
        document.getElementById('live-dot').style.animation = 'none';
        document.getElementById('live-dot').style.background = '#9ca3af';
    } else {
        document.getElementById('live-dot').style.animation = 'pulse 1.4s ease-in-out infinite';
        document.getElementById('live-dot').style.background = '#22c55e';
        pollTimer = setInterval(poll, 5000);
    }
});

// ── Mail-Vorschau ─────────────────────────────────────────────────────────────
let _previewToken = 0;

function showPreview(id) {
    const token   = ++_previewToken;           // jeder Aufruf bekommt ein eigenes Token
    const modal   = bootstrap.Modal.getOrCreateInstance(document.getElementById('mailModal'));
    const iframe  = document.getElementById('mail-iframe');
    const loading = document.getElementById('modal-loading');

    // Overlay einblenden, alten onload-Handler sicher entfernen
    iframe.onload         = null;
    iframe.srcdoc         = '';
    loading.style.display = 'flex';
    loading.innerHTML     = '<span class="spinner-border spinner-border-sm me-2 text-muted"></span><span class="text-muted">Lade Inhalt…</span>';
    document.getElementById('smtp-detail-bar').style.display = 'none';
    document.getElementById('modal-subject').textContent   = '…';
    document.getElementById('modal-address').textContent   = '…';
    document.getElementById('modal-timestamp').textContent = '…';
    const srcEl = document.getElementById('modal-source');
    srcEl.style.display = 'none';
    srcEl.innerHTML     = '';
    document.getElementById('resend-mail-id').value = '';
    document.getElementById('btn-resend-mail').disabled = true;
    document.getElementById('btn-mail-trace').classList.add('d-none');
    modal.show();

    fetch(`mailer_monitor.php?action=preview&id=${id}`)
        .then(r => r.json())
        .then(data => {
            if (token !== _previewToken) return;   // veralteter Request
            if (!data.ok || !data.mail) {
                loading.innerHTML = '<i class="bi bi-exclamation-triangle me-2 text-danger"></i>Inhalt nicht gefunden.';
                return;
            }
            const m = data.mail;
            document.getElementById('modal-subject').textContent   = m.subject;
            document.getElementById('modal-address').textContent   = m.address;
            document.getElementById('modal-timestamp').textContent = m.timestamp;
            document.getElementById('resend-mail-id').value        = String(m.id || id);
            document.getElementById('btn-resend-mail').disabled    = false;

            // Hinweis, wenn der Inhalt von einer URL nachgeladen wurde
            if (m.content_from_url && m.content_url) {
                const sep = '<i class="bi bi-link-45deg"></i> ';
                const lnk = '<a href="' + m.content_url.replace(/"/g, '&quot;') + '" target="_blank" rel="noopener">Quelle</a>';
                srcEl.innerHTML = '&bull; ' + sep + (m.content_error
                    ? '<span class="text-danger">URL nicht ladbar</span> ' + lnk
                    : 'von URL geladen ' + lnk);
                srcEl.style.display = '';
            }

            renderSmtpDetail(m.smtp_trace, m.delivery);
            const traceLink = document.getElementById('btn-mail-trace');
            traceLink.href = `mailer_monitor.php?action=trace_download&id=${Number(m.id)}`;
            traceLink.classList.remove('d-none');

            // Overlay erst ausblenden wenn iframe den Inhalt vollständig gerendert hat
            iframe.onload = () => {
                if (token !== _previewToken) return;
                loading.style.display = 'none';
                iframe.onload         = null;
            };
            iframe.srcdoc = m.content || '<p style="font-family:sans-serif;padding:2rem;color:#888;">Kein HTML-Inhalt.</p>';
        })
        .catch(() => {
            if (token !== _previewToken) return;
            loading.innerHTML = '<i class="bi bi-exclamation-triangle me-2 text-danger"></i>Ladefehler.';
        });
}

// ── Relative Zeiten alle 60s aktualisieren ────────────────────────────────────
setInterval(() => {
    document.querySelectorAll('#feed-body td[title]').forEach(td => {
        const ts = td.getAttribute('title');
        if (ts && ts.match(/^\d{4}-/)) td.textContent = relTime(ts);
    });
}, 60000);
</script>

<?php layoutEnd(); ?>
