<?php
declare(strict_types=1);

ini_set('display_errors', '1');
error_reporting(E_ALL);

include '/home/adapter/_/helper/connect.php'; // erwartet $dbAdapter (mysqli)
require '/home/adapter/_/ssl/Parsedown.php';

date_default_timezone_set('Europe/Berlin');

// UTF-8 überall
ini_set('default_charset', 'UTF-8');
mb_internal_encoding('UTF-8');
mb_http_output('UTF-8');

if (PHP_SAPI !== 'cli') {
  header('Content-Type: text/html; charset=UTF-8'); // nur bei Web-Ausgabe
}

// ===================== Konfiguration =====================
//if (isset($_GET['client']) && $_GET['client'] != 'dhs') {
    $urls = [
        "https://herzstiftung.de",
        "https://www.herzstiftung.de",
        "https://beauftragte-herzstiftung.de",
        "https://www.beauftragte-herzstiftung.de",
        "https://adapter.herzstiftung.de",
        "https://adapter-neu.herzstiftung.de",
        "https://zugangslink.herzstiftung.de",
        "https://zugangslink-neu.herzstiftung.de",
        "https://herzstiftung.net",
        "https://www.herzstiftung.net",
        "https://frb.herzstiftung.de",
        "https://dshf.de",
        "https://www.dshf.de",
        "https://pulse-day.com",
        "https://www.pulse-day.com",
        "https://beherzt-handeln.de",
        "https://www.beherzt-handeln.de",
        "https://expertenforum-kindersportkardiologie.de",
        "https://www.expertenforum-kindersportkardiologie.de",
        "https://emah-check.de",
        "https://www.emah-check.de",
        "https://dein-herzlotse.de",
        "https://www.dein-herzlotse.de",
        "https://kinderherzstiftung.de",
        "https://www.kinderherzstiftung.de",
    ];
    /*
} else {
    $urls = [
        "https://eichhorn-training.de",
        "https://www.eichhorn-training.de",
        "https://objectix.de",
        "https://www.objectix.de",
        
        // "https://status.herzstiftung.de",
    ];
}
*/

$kis_certs = ['www.beherzt-handeln.de','www.expertenforum-kindersportkardiologie.de'];
$oss_certs = ['www.beherzt-handeln.de','www.expertenforum-kindersportkardiologie.de'];
$continum_certs = ['www.beherzt-handeln.de','www.expertenforum-kindersportkardiologie.de'];
$goldland_certs = ['www..de'];



$thresholdDays = 30; // ab wie vielen Tagen vor Ablauf "Erneuerung vorbereiten"
$maxRedirects  = 5;
$userAgent     = 'SSL-Healthcheck/1.1';
$mdPath        = "../logs/certs.md"; // Markdown-Report
$txtPath       = "../logs/certs.txt"; // optionaler Plaintext (falls benötigt)

// ===================== Hilfsfunktionen =====================
function mdEscape(string $s): string {
    // einfache Escapes für Tabellenzellen
    return str_replace(['|'], ['\|'], $s);
}
function getCn(?string $dn): string {
    if (!$dn) return '';
    if (preg_match('/CN=([^,]+)/', $dn, $m)) return $m[1];
    return $dn;
}
function fmtStatus(int $daysLeft, int $thresholdDays): string {
    if ($daysLeft < 0) return "❌ Abgelaufen";
    if ($daysLeft <= $thresholdDays) return "⚠️ Erneuerung vorbereiten";
    return "✅ OK";
}
// Einfache HTML-Konvertierung (für DB-Log). Für „schönes“ HTML idealerweise CommonMark nutzen.
function markdownToBasicHtml(string $md): string {
    // HTML-Sonderzeichen escapen
    $html = htmlspecialchars($md, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    // Überschriften
    $html = preg_replace('/^### (.*)$/m', '<h3>$1</h3>', $html);
    $html = preg_replace('/^## (.*)$/m', '<h2>$1</h2>', $html);
    $html = preg_replace('/^# (.*)$/m', '<h1>$1</h1>', $html);

    // Fett **text**
    $html = preg_replace('/\*\*(.*?)\*\*/', '<strong>$1</strong>', $html);
    // Kursiv *text*
    $html = preg_replace('/(?<!\*)\*(?!\*)(.*?)\*(?<!\*)/', '<em>$1</em>', $html);
    // Listen
    $html = preg_replace('/^- (.*)$/m', '<li>$1</li>', $html);
    $html = preg_replace('/(<li>.*<\/li>)/s', '<ul>$1</ul>', $html, 1);
    // Codeblöcke ```
    $html = preg_replace('/```(.*?)```/s', '<pre><code>$1</code></pre>', $html);
    // Tabellen (einfach)
    $html = preg_replace('/\|([^|]+)\|/m', '<span class="table-cell">$1</span>', $html);
    // Zeilenumbrüche
    $html = nl2br($html);

    return $html;

}

// ===================== Prüfung =====================
$results = []; // pro Domain strukturierte Daten
$nowUtc  = new DateTime('now', new DateTimeZone('UTC'));
$generatedLocal = (new DateTime('now'))->format('Y-m-d H:i:s T');

foreach ($urls as $url) {
    $ch = curl_init($url);
    $options = [
        CURLOPT_VERBOSE        => false,
        CURLOPT_CERTINFO       => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => true,
        CURLOPT_NOBODY         => true,      // nur HEAD
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_FOLLOWLOCATION => true,      // dem finalen Zert folgen
        CURLOPT_MAXREDIRS      => $maxRedirects,
        CURLOPT_USERAGENT      => $userAgent,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_SSL_VERIFYPEER => true,
    ];
    curl_setopt_array($ch, $options);

    curl_exec($ch);
    $errNo   = curl_errno($ch);
    $errMsg  = curl_error($ch);
    $info    = curl_getinfo($ch);
    curl_close($ch);

    $row = [
        'input_url'   => $url,
        'final_url'   => $info['url'] ?? $url,
        'ok'          => $errNo === 0,
        'error'       => $errNo ? ("CURL ERROR $errNo: $errMsg") : '',
        'subject'     => '',
        'issuer'      => '',
        'subject_cn'  => '',
        'issuer_cn'   => '',
        'expire_raw'  => '',
        'expire_utc'  => '',
        'expire_local'=> '',
        'days_left'   => null,
        'status'      => '',
        'details'     => [],
    ];

    if ($errNo === 0) {
        $certinfo = $info['certinfo'] ?? null;
        if (is_array($certinfo) && count($certinfo) > 0) {
            $serverCert = $certinfo[0];
            foreach ($serverCert as $k => $v) {
                $row['details'][] = $k . ': ' . $v;
            }
            $row['subject']    = $serverCert['Subject'] ?? '';
            $row['issuer']     = $serverCert['Issuer'] ?? '';
            $row['subject_cn'] = getCn($row['subject']);
            $row['issuer_cn']  = getCn($row['issuer']);

            $row['expire_raw'] = $serverCert['Expire date'] ?? '';
            if ($row['expire_raw']) {
                try {
                    $expireUtc = new DateTime($row['expire_raw'], new DateTimeZone('UTC'));
                    $row['expire_utc']   = $expireUtc->format('Y-m-d H:i:s') . ' UTC';
                    $expireLocal = clone $expireUtc;
                    $expireLocal->setTimezone(new DateTimeZone(date_default_timezone_get()));
                    $row['expire_local'] = $expireLocal->format('Y-m-d H:i:s T');
                    $interval = $nowUtc->diff($expireUtc);
                    $row['days_left'] = (int)$interval->format('%r%a');
                } catch (Exception $e) {
                    $row['error'] = 'Ungültiges Datumsformat: ' . $row['expire_raw'];
                }
            } else {
                $row['error'] = 'Keine Ablauf-Information (Expire date) verfügbar.';
            }
        } else {
            $row['error'] = 'Keine Zertifikatsinformationen verfügbar.';
        }
    }

    if ($row['days_left'] !== null) {
        $row['status'] = fmtStatus($row['days_left'], $thresholdDays);
    } else {
        $row['status'] = $row['ok'] ? '⚠️ Unklar' : '❌ Fehler';
    }

    $results[] = $row;
}

// Sortierung: bald ablaufend zuerst, dann Fehler
usort($results, function($a, $b) {
    $da = $a['days_left']; $db = $b['days_left'];
    if ($da === null && $db === null) return strcmp($a['input_url'], $b['input_url']);
    if ($da === null) return 1;
    if ($db === null) return -1;
    return $da <=> $db;
});

// ===================== Markdown-Report bauen =====================
$md  = "# SSL-Zertifikatsreport\n\n";
$md .= "_Generiert am {$generatedLocal}_\n\n";
$md .= "### Übersicht\n\n";
$md .= "| Domain | Läuft ab (UTC) | Resttage | Status | Subject CN | Issuer |\n";
$md .= "|---|---:|---:|---|---|---|\n";

$icon = "✅";
$color = "green";

foreach ($results as $r) {
    $domain    = mdEscape(parse_url($r['input_url'], PHP_URL_HOST) ?: $r['input_url']);
    $expires   = $r['expire_utc'] ?: '—';
    $daysLeft  = ($r['days_left'] !== null) ? (string)$r['days_left'] : '—';
    $status    = $r['status'];
    if ($daysLeft<7) {
        $icon = "❌";
        $color = "red";
    } elseif ($daysLeft<21) {
        $icon = "⚠️";
        $color = "orange";
    }
    $subjectCN = mdEscape($r['subject_cn'] ?: '—');
    $issuerCN  = mdEscape($r['issuer_cn'] ?: '—');
    $md .= "| {$domain} | {$expires} | {$daysLeft} | {$status} | {$subjectCN} | {$issuerCN} |\n";
}

$md .= "\n";
$md .= "### Details\n\n";

foreach ($results as $r) {
    $domainTitle = parse_url($r['input_url'], PHP_URL_HOST) ?: $r['input_url'];
    $md .= "#### " . mdEscape($domainTitle) . "\n\n";
    $md .= "- **Prüf-URL:** " . mdEscape($r['input_url']) . "\n";
    if ($r['final_url'] && $r['final_url'] !== $r['input_url']) {
        $md .= "- **Finale URL (nach Redirects):** " . mdEscape($r['final_url']) . "\n";
    }
    $md .= "- **Status:** {$r['status']}\n";
    if ($r['expire_local']) {
        $md .= "- **Ablauf (lokal):** {$r['expire_local']}\n";
    }
    if ($r['expire_utc']) {
        $md .= "- **Ablauf (UTC):** {$r['expire_utc']}\n";
    }
    if ($r['days_left'] !== null) {
        $md .= "- **Resttage:** {$r['days_left']}\n";
    }
    if ($r['subject']) {
        $md .= "- **Subject:** " . mdEscape($r['subject']) . "\n";
    }
    if ($r['issuer']) {
        $md .= "- **Issuer:** " . mdEscape($r['issuer']) . "\n";
    }
    if (!empty($r['error'])) {
        $md .= "- **Hinweis/Fehler:** " . mdEscape($r['error']) . "\n";
    }
    if (!empty($r['details'])) {
        $md .= "\n<details><summary>Rohinformationen (cURL certinfo)</summary>\n\n";
        foreach ($r['details'] as $line) {
            $md .= "- " . mdEscape($line) . "\n";
        }
        $md .= "\n</details>\n";
    }
    $md .= "\n";
}

$md .= "\n---\n";
$md .= "_Generated by /home/adapter/crons/check_ssl.php_\n";

// Optional zusätzlich als .txt (z. B. Legacy-Weiterverwendung)
$txt = strip_tags(preg_replace('/<[^>]*>/', '', $md));
$txt = preg_replace('/[\x00-\x1F\x7F]/', '', $txt);

// ===================== Dateien schreiben =====================
file_put_contents($mdPath, $md);
file_put_contents($txtPath, $txt);

$parsedown = new Parsedown();
$html = $parsedown->text($md);
$wrapped = "<!doctype html><meta charset=\"UTF-8\">\n" . $html . "\n<pre>Report generated on {$generatedLocal}". $md . "</pre>";
file_put_contents('/home/adapter/crons/certs.html', $wrapped);

// Sende den Report per E-Mail an schramm«at«objectix.de
$to      = 'schramm@objectix.de';
$subject = $icon . ' SSL-Zertifikatsreport';
$subjectEnc = mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n"); // oder: '=?UTF-8?B?' . base64_encode($subject) . '?='

// Headers sauber mit CRLF trennen
$headers  = "From: Markus Schramm <schramm@objectix.de>\r\n";
$headers .= "MIME-Version: 1.0\r\n";
$headers .= "Content-Type: text/html; charset=UTF-8\r\n";

// HTML-Body als Base64 (robust gegen Gateways)
$body = rtrim(chunk_split(base64_encode($wrapped)));

// Optional: Envelope-From setzen (bessere Zustellung)
$additional_params = "-fschramm@objectix.de";

// Senden (falls deine Funktion ein Wrapper um mail() ist, analog verwenden)
mail3To($to, $subjectEnc, $wrapped, $headers, $additional_params);
//mailTo($to, $subject, $wrapped, $headers);

// ===================== DB-Logging (Markdown in HTML wandeln) =====================

$stmt = $dbAdapter->prepare("INSERT INTO logbook (job, message, full, color) VALUES (?, ?, ?, ?)");
if ($stmt) {
    $job = 'SSL';
    $msg = $icon . ' Zertifikatscheck';
    $stmt->bind_param('ssss', $job, $msg, $md, $color);
    $stmt->execute();
    $stmt->close();
} else {
    $safe = mysqli_real_escape_string($dbAdapter, $md);
    $sql  = "INSERT INTO logbook (job, message, full) VALUES ('SSL', $icon . ' Zertifikatscheck (Markdown)','{$safe}', 'blue')";
    mysqli_query($dbAdapter, $sql);
}

echo "Report erstellt: {$mdPath}\n";

