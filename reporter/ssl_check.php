<?php
/**
 * ssl_check.php — Gemeinsame SSL-Zertifikats-Prüflogik (render-frei)
 *
 * Enthält nur Konfiguration, Prüf-, Cache- und Bewertungsfunktionen.
 * Kein Auth-Guard, keine HTML-Ausgabe — damit sowohl die Web-Seite
 * ssl_monitor.php als auch CLI-Skripte (z.B. daily_status.php) dieselbe
 * Logik nutzen können.
 */

// ── Konfiguration: Liste der zu überwachenden Domains ─────────────────────────
const SSL_DOMAINS = [
    'beherzt-handeln.de','www.beherzt-handeln.de','herzstiftung.de','www.herzstiftung.de','webapp.herzstiftung.de','zugangslink.herzstiftung.de','zugangslink-neu.herzstiftung.de','pulse-day.com','www.pulse-day.com','expertenforum-kindersportkardiologie.de','www.expertenforum-kindersportkardiologie.de','emah-check.de','www.emah-check.de','dein-herzlotse.de','www.dein-herzlotse.de','kinderherzstiftung.de','www.kinderherzstiftung.de','app01-live','dshf.de','www.dshf.de','app01-live','frb.herzstiftung.de','herzstiftung.net','www.herzstiftung.net','beauftragte-herzstiftung.de','www.beauftragte-herzstiftung.de'
    // Weitere Domains hier ergänzen:
    // 'example.herzstiftung.de',
];

// Schwellenwerte in Tagen
const SSL_CRITICAL_DAYS = 14;
const SSL_WARNING_DAYS  = 30;

// Stufen für die täglichen Ablaufwarnungen per E-Mail (Tage Restlaufzeit)
const SSL_ALERT_NOTICE_DAYS = 30;   // < 30 Tage  → Stufe 1 (einmalige Info)
const SSL_ALERT_WARN_DAYS   = 10;   // < 10 Tage  → Stufe 2 (einmalige Warnung)
const SSL_ALERT_CRIT_DAYS   = 1;    // < 1 Tag    → Stufe 3 (täglich, dringend)

// Cache-Datei
define('SSL_CACHE_FILE', __DIR__ . '/data/ssl_cache.json');
define('SSL_CACHE_TTL',  3600); // 1 Stunde

// Persistenz für Hinweise, Warnmail-Status und -Konfiguration
define('SSL_NOTES_FILE',        __DIR__ . '/data/ssl_notes.json');
define('SSL_ALERT_STATE_FILE',  __DIR__ . '/data/ssl_alert_state.json');
define('SSL_ALERT_CONFIG_FILE', __DIR__ . '/data/ssl_alert_config.json');
const SSL_ALERT_DEFAULT_TO = 'schramm@objectix.de';

// ── Hilfsfunktionen ────────────────────────────────────────────────────────────

/**
 * Prüft das SSL-Zertifikat einer einzelnen Domain.
 *
 * Erster Versuch mit strikter Verifikation. Schlägt diese fehl (z.B. abgelaufenes
 * oder nicht vertrauenswürdiges Zertifikat), wird ein zweiter Versuch OHNE
 * Verifikation gemacht, um die Zertifikatsdaten trotzdem auszulesen. Dadurch kann
 * ein abgelaufenes Zertifikat sauber als "Abgelaufen" (inkl. Datum/Aussteller)
 * dargestellt werden statt als nichtssagender Verbindungsfehler.
 *
 * Mögliche Zusatzfelder im Ergebnis:
 *   error        — Verbindungs-/Verifizierungsfehler, der die Bewertung dominiert (sonst null)
 *   verify_error — konkrete TLS-Fehlermeldung, auch wenn das Cert trotzdem gelesen wurde
 */
function checkSslCert(string $host, int $port = 443, int $timeout = 10): array {
    // 1) Strikte Prüfung
    $strict = sslConnectAndParse($host, $port, $timeout, true);
    if (empty($strict['error'])) {
        return $strict;
    }

    // 2) Verifikation fehlgeschlagen → Cert ohne Verifikation auslesen (nur Diagnose)
    $verifyError = (string)$strict['error'];
    $insecure    = sslConnectAndParse($host, $port, $timeout, false);

    if (empty($insecure['error']) && isset($insecure['days_left'])) {
        $insecure['verify_error'] = $verifyError;
        if ((int)$insecure['days_left'] > 0) {
            // Nicht abgelaufen, aber Verifikation scheiterte (nicht vertrauenswürdig,
            // Namens-Mismatch, …) → weiterhin als Fehler kennzeichnen, Cert-Daten aber zeigen.
            $insecure['error'] = $verifyError;
        } else {
            // Abgelaufen → über days_left als "Abgelaufen" kategorisieren, Detail bleibt im Button.
            $insecure['error'] = null;
        }
        return $insecure;
    }

    // 3) Auch ohne Verifikation kein Cert/keine Verbindung → echter Verbindungsfehler.
    return $strict;
}

/**
 * Stellt eine TLS-Verbindung her und parst das Zertifikat.
 * $verify steuert, ob Peer-/Namensverifikation aktiv ist.
 */
function sslConnectAndParse(string $host, int $port, int $timeout, bool $verify): array {
    $ctx = stream_context_create([
        'ssl' => [
            'capture_peer_cert' => true,
            'verify_peer'       => $verify,
            'verify_peer_name'  => $verify,
            'SNI_enabled'       => true,
            'peer_name'         => $host,
        ]
    ]);

    // Letzten PHP-Fehler leeren, damit error_get_last() nur diesen Verbindungsversuch betrifft.
    error_clear_last();

    $socket = @stream_socket_client(
        "ssl://{$host}:{$port}",
        $errno,
        $errstr,
        $timeout,
        STREAM_CLIENT_CONNECT,
        $ctx
    );

    if ($socket === false) {
        // Bei TLS-Fehlern (z.B. "certificate verify failed", Namens-Mismatch) steckt
        // die konkrete OpenSSL-Meldung in der unterdrückten PHP-Warnung, nicht in $errstr.
        $detail = trim((string)$errstr);
        $last   = error_get_last();
        if ($last && !empty($last['message'])) {
            $msg = preg_replace('/^stream_socket_client\(\):\s*/', '', (string)$last['message']);
            $msg = trim((string)$msg);
            if ($msg !== '') {
                // OpenSSL-Detail bevorzugen, $errstr als Ergänzung anhängen, falls zusätzlich vorhanden.
                $detail = ($detail !== '' && stripos($msg, $detail) === false) ? $msg . ' — ' . $detail : $msg;
            }
        }
        if ($detail === '') {
            $detail = "Verbindung fehlgeschlagen (errno {$errno})";
        }
        return [
            'host'       => $host,
            'port'       => $port,
            'error'      => $detail,
            'checked_at' => time(),
        ];
    }

    $params = stream_context_get_params($socket);
    fclose($socket);

    $certResource = $params['options']['ssl']['peer_certificate'] ?? null;
    if ($certResource === null) {
        return [
            'host'       => $host,
            'port'       => $port,
            'error'      => 'Kein Zertifikat empfangen',
            'checked_at' => time(),
        ];
    }

    $info = openssl_x509_parse($certResource);

    $validTo   = (int)($info['validTo_time_t']   ?? 0);
    $validFrom = (int)($info['validFrom_time_t']  ?? 0);
    $now       = time();
    $daysLeft  = (int)(($validTo - $now) / 86400);

    // SANs aufbereiten (komma-separiert → Array)
    $sanRaw  = $info['extensions']['subjectAltName'] ?? '';
    $sanList = [];
    foreach (explode(',', $sanRaw) as $entry) {
        $entry = trim($entry);
        if (str_starts_with($entry, 'DNS:')) {
            $sanList[] = substr($entry, 4);
        }
    }

    return [
        'host'       => $host,
        'port'       => $port,
        'subject_cn' => $info['subject']['CN'] ?? $host,
        'issuer_o'   => $info['issuer']['O']  ?? ($info['issuer']['CN'] ?? '?'),
        'issuer_cn'  => $info['issuer']['CN'] ?? '?',
        'valid_from' => date('d.m.Y', $validFrom),
        'valid_to'   => date('d.m.Y', $validTo),
        'days_left'  => $daysLeft,
        'san'        => $sanList,
        'serial'     => $info['serialNumberHex'] ?? '',
        'error'      => null,
        'checked_at' => $now,
    ];
}

/**
 * Prüft alle konfigurierten Domains und gibt das gesamte Ergebnis-Array zurück.
 */
function checkAllCerts(): array {
    $results = [];
    foreach (SSL_DOMAINS as $domain) {
        $results[$domain] = checkSslCert($domain);
    }
    return $results;
}

/**
 * Lädt gecachte Ergebnisse aus data/ssl_cache.json.
 * Gibt null zurück, wenn kein oder abgelaufener Cache vorliegt.
 */
function loadSslCache(): ?array {
    if (!file_exists(SSL_CACHE_FILE)) return null;
    $raw = file_get_contents(SSL_CACHE_FILE);
    if ($raw === false) return null;
    $data = json_decode($raw, true);
    if (!is_array($data) || empty($data['ts']) || empty($data['results'])) return null;
    if ((time() - (int)$data['ts']) > SSL_CACHE_TTL) return null;
    return $data;
}

/**
 * Speichert Prüfergebnisse in data/ssl_cache.json.
 */
function saveSslCache(array $results): void {
    $dir = dirname(SSL_CACHE_FILE);
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
    file_put_contents(
        SSL_CACHE_FILE,
        json_encode(['ts' => time(), 'results' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
    );
}

/**
 * Gibt Badge-Klasse (Bootstrap) und Labeltext basierend auf dem Ergebnis zurück.
 */
function sslStatusBadge(array $r): array {
    if (!empty($r['error'])) {
        return ['danger', 'Fehler', 'bi-x-circle-fill'];
    }
    $d = $r['days_left'];
    if ($d <= 0) {
        return ['danger', 'Abgelaufen', 'bi-x-circle-fill'];
    }
    if ($d <= SSL_CRITICAL_DAYS) {
        return ['danger', "Kritisch ({$d} Tage)", 'bi-exclamation-octagon-fill'];
    }
    if ($d <= SSL_WARNING_DAYS) {
        return ['warning', "Warnung ({$d} Tage)", 'bi-exclamation-triangle-fill'];
    }
    return ['success', "OK ({$d} Tage)", 'bi-check-circle-fill'];
}

/**
 * Gibt Gesamtstatus für die Seite zurück (schlechtester Einzelstatus).
 */
function overallStatus(array $results): string {
    $hasWarning = false;
    foreach ($results as $r) {
        if (!empty($r['error']) || ($r['days_left'] ?? 999) <= 0 || ($r['days_left'] ?? 999) <= SSL_CRITICAL_DAYS) {
            return 'danger';
        }
        if (($r['days_left'] ?? 999) <= SSL_WARNING_DAYS) {
            $hasWarning = true;
        }
    }
    return $hasWarning ? 'warning' : 'success';
}

/**
 * Verdichtet die Roh-Ergebnisse zu Zählern + Listen für Reports.
 * Liefert: counts (ok/warning/critical/error), overall, problems (auffällige Domains).
 */
function sslSummary(array $results): array {
    $counts   = ['ok' => 0, 'warning' => 0, 'critical' => 0, 'error' => 0];
    $problems = [];
    foreach ($results as $host => $r) {
        if (!empty($r['error'])) {
            $counts['error']++;
            $problems[] = ['host' => $host, 'kind' => 'error', 'days' => null, 'note' => (string)$r['error']];
            continue;
        }
        $d = (int)($r['days_left'] ?? 0);
        if ($d <= 0 || $d <= SSL_CRITICAL_DAYS) {
            $counts['critical']++;
            $problems[] = ['host' => $host, 'kind' => 'critical', 'days' => $d, 'note' => ($r['valid_to'] ?? '')];
        } elseif ($d <= SSL_WARNING_DAYS) {
            $counts['warning']++;
            $problems[] = ['host' => $host, 'kind' => 'warning', 'days' => $d, 'note' => ($r['valid_to'] ?? '')];
        } else {
            $counts['ok']++;
        }
    }
    return [
        'counts'   => $counts,
        'overall'  => overallStatus($results),
        'problems' => $problems,
        'total'    => count($results),
    ];
}

// ── Verlängerungshinweise (pro Domain) ────────────────────────────────────────

/** Schreibt ein Array als JSON in eine data/-Datei (legt das Verzeichnis an). */
function sslWriteJson(string $file, array $data): bool {
    $dir = dirname($file);
    if (!is_dir($dir)) { @mkdir($dir, 0750, true); }
    return (bool)@file_put_contents(
        $file,
        json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        LOCK_EX
    );
}

/** Liest ein JSON-Array aus einer data/-Datei (oder [] wenn nicht vorhanden). */
function sslReadJson(string $file): array {
    if (!is_readable($file)) return [];
    $j = json_decode((string)@file_get_contents($file), true);
    return is_array($j) ? $j : [];
}

/** Verlängerungshinweise: [ domain => Hinweistext ]. */
function sslLoadNotes(): array {
    return sslReadJson(SSL_NOTES_FILE);
}

/** Speichert die Verlängerungshinweise (leere Hinweise werden verworfen). */
function sslSaveNotes(array $notes): bool {
    $clean = [];
    foreach ($notes as $host => $text) {
        $text = trim((string)$text);
        if ($text !== '') $clean[(string)$host] = $text;
    }
    return sslWriteJson(SSL_NOTES_FILE, $clean);
}

/** Hinweistext für eine Domain (oder ''). */
function sslNoteFor(array $notes, string $host): string {
    return trim((string)($notes[$host] ?? ''));
}

// ── Warnmail-Konfiguration (Empfänger + Cron-Token) ───────────────────────────

/** Einfache E-Mail-Listen-Zerlegung (Komma/Semikolon/Whitespace), gültige Adressen. */
function sslParseEmailList(string $raw): array {
    $parts = preg_split('/[\s,;]+/', trim($raw)) ?: [];
    $out = [];
    foreach ($parts as $p) {
        $p = trim($p);
        if ($p !== '' && filter_var($p, FILTER_VALIDATE_EMAIL)) $out[$p] = $p;
    }
    return array_values($out);
}

/** Konfiguration laden; erzeugt bei Bedarf einmalig ein Cron-Token. */
function sslAlertConfig(): array {
    $cfg = array_merge(['recipients' => '', 'token' => ''], sslReadJson(SSL_ALERT_CONFIG_FILE));
    if (trim((string)$cfg['token']) === '') {
        $cfg['token'] = bin2hex(random_bytes(16));
        sslWriteJson(SSL_ALERT_CONFIG_FILE, $cfg);
    }
    return $cfg;
}

function sslSaveAlertConfig(array $cfg): bool {
    return sslWriteJson(SSL_ALERT_CONFIG_FILE, $cfg);
}

/** Empfängerliste der Warnmails (Fallback: Default-Adresse). */
function sslRecipients(): array {
    $raw = trim((string)sslAlertConfig()['recipients']);
    if ($raw === '') $raw = SSL_ALERT_DEFAULT_TO;
    return sslParseEmailList($raw);
}

// ── Warnmail-Status (Dedup pro Domain) ────────────────────────────────────────

function sslLoadAlertState(): array { return sslReadJson(SSL_ALERT_STATE_FILE); }
function sslSaveAlertState(array $state): bool { return sslWriteJson(SSL_ALERT_STATE_FILE, $state); }

/**
 * Stufe einer Restlaufzeit: 0 = unkritisch, 1 = <30 Tage, 2 = <10 Tage, 3 = <1 Tag
 * (inkl. bereits abgelaufen, da days_left dann ≤ 0).
 */
function sslAlertTier(int $daysLeft): int {
    if ($daysLeft < SSL_ALERT_CRIT_DAYS)   return 3;
    if ($daysLeft < SSL_ALERT_WARN_DAYS)   return 2;
    if ($daysLeft < SSL_ALERT_NOTICE_DAYS) return 1;
    return 0;
}

/** Klartext-Label einer Stufe. */
function sslTierLabel(int $tier): string {
    return match ($tier) {
        3 => 'Läuft ab (dringend)',
        2 => 'Ablauf steht unmittelbar bevor',
        1 => 'Läuft in Kürze ab',
        default => 'OK',
    };
}

/**
 * Wertet die Ergebnisse gegen den gespeicherten Status aus und ermittelt, welche
 * Domains heute eine Mail auslösen:
 *   - Stufe 1/2: nur beim erstmaligen Erreichen einer (höheren) Stufe
 *   - Stufe 3:   jeden Tag (einmal pro Tag)
 *   - Stufe 0:   Zustand zurücksetzen (z.B. nach Erneuerung)
 * Zertifikate ohne lesbares Ablaufdatum (Fehler) lösen hier keinen Ablauf-Alarm aus.
 *
 * @return array{send: array<string,array{tier:int,r:array}>, state: array}
 */
function sslEvaluateAlerts(array $results, array $state, string $today): array {
    $send     = [];
    $newState = $state;
    foreach ($results as $host => $r) {
        if (!empty($r['error']) || !array_key_exists('days_left', $r) || $r['days_left'] === null) {
            continue;
        }
        $tier     = sslAlertTier((int)$r['days_left']);
        $prevTier = (int)($state[$host]['tier'] ?? 0);
        $prevSent = (string)($state[$host]['sent'] ?? '');

        if ($tier === 0) {
            unset($newState[$host]);   // wieder unkritisch → Verlauf zurücksetzen
            continue;
        }

        $shouldSend = $tier === 3 ? ($prevSent !== $today) : ($tier > $prevTier);
        if ($shouldSend) {
            $send[$host] = ['tier' => $tier, 'r' => $r];
            $newState[$host] = ['tier' => max($prevTier, $tier), 'sent' => $today];
        } else {
            $newState[$host] = ['tier' => max($prevTier, $tier), 'sent' => $prevSent];
        }
    }
    return ['send' => $send, 'state' => $newState];
}

/** Alle aktuell in einer Warnstufe befindlichen Domains (für Vorschau/Test, ohne Dedup). */
function sslAllInRange(array $results): array {
    $out = [];
    foreach ($results as $host => $r) {
        if (!empty($r['error']) || !array_key_exists('days_left', $r) || $r['days_left'] === null) continue;
        $tier = sslAlertTier((int)$r['days_left']);
        if ($tier > 0) $out[$host] = ['tier' => $tier, 'r' => $r];
    }
    return $out;
}

// ── Warnmail rendern + versenden ──────────────────────────────────────────────

/**
 * Baut Betreff + HTML-Body der Warnmail aus den auszuliefernden Domains.
 * @return array{subject:string, html:string}
 */
function sslRenderAlertEmail(array $send, array $notes): array {
    // Nach Dringlichkeit sortieren: höchste Stufe zuerst, dann wenigste Tage
    uasort($send, static function ($a, $b) {
        return ($b['tier'] <=> $a['tier']) ?: ((int)$a['r']['days_left'] <=> (int)$b['r']['days_left']);
    });
    $maxTier = 0;
    foreach ($send as $s) $maxTier = max($maxTier, $s['tier']);

    $subject = match ($maxTier) {
        3 => '🔴 SSL-Zertifikat läuft ab — sofort handeln',
        2 => '🟠 SSL-Zertifikat: Ablauf steht unmittelbar bevor',
        default => '🟡 SSL-Zertifikat läuft in Kürze ab',
    };

    $tierColor = [1 => '#fd7e14', 2 => '#dc3545', 3 => '#b02a37'];

    $rows = '';
    foreach ($send as $host => $s) {
        $r     = $s['r'];
        $tier  = $s['tier'];
        $days  = (int)$r['days_left'];
        $left  = $days > 0 ? ($days . ' Tag(e)') : 'ABGELAUFEN';
        $color = $tierColor[$tier] ?? '#dc3545';
        $note  = sslNoteFor($notes, $host);
        $noteHtml = $note !== ''
            ? '<div style="margin-top:6px;padding:8px 10px;background:#eef2ff;border-left:3px solid #4f46e5;border-radius:4px;font-size:13px;color:#1e293b;"><strong>Verlängerung:</strong><br>' . nl2br(htmlspecialchars($note, ENT_QUOTES, 'UTF-8')) . '</div>'
            : '<div style="margin-top:6px;font-size:12px;color:#94a3b8;">— kein Verlängerungshinweis hinterlegt —</div>';

        $rows .= '<tr>'
            . '<td style="padding:10px 12px;border-bottom:1px solid #e5e7eb;">'
            .   '<strong style="font-size:15px;color:#0f172a;">' . htmlspecialchars($host, ENT_QUOTES, 'UTF-8') . '</strong>'
            .   $noteHtml
            . '</td>'
            . '<td style="padding:10px 12px;border-bottom:1px solid #e5e7eb;white-space:nowrap;color:' . $color . ';font-weight:bold;">' . $left . '</td>'
            . '<td style="padding:10px 12px;border-bottom:1px solid #e5e7eb;white-space:nowrap;color:#334155;">' . htmlspecialchars((string)($r['valid_to'] ?? '—'), ENT_QUOTES, 'UTF-8') . '</td>'
            . '</tr>';
    }

    $banner = $maxTier === 3
        ? '<div style="background:#b02a37;color:#fff;padding:14px 18px;border-radius:8px;font-size:16px;font-weight:bold;margin-bottom:18px;">⚠ ACHTUNG: Mindestens ein Zertifikat läuft innerhalb von 24 Stunden ab oder ist bereits abgelaufen — bitte sofort handeln!</div>'
        : ($maxTier === 2
            ? '<div style="background:#fff3cd;color:#664d03;padding:12px 16px;border-radius:8px;border:1px solid #ffda6a;margin-bottom:18px;">Der Ablauf eines oder mehrerer Zertifikate steht unmittelbar bevor.</div>'
            : '<div style="background:#fff3cd;color:#664d03;padding:12px 16px;border-radius:8px;border:1px solid #ffe69c;margin-bottom:18px;">Ein oder mehrere Zertifikate laufen in weniger als 30 Tagen ab.</div>');

    $html = '<div style="font-family:Arial,Helvetica,sans-serif;max-width:680px;margin:0 auto;color:#0f172a;">'
        . '<h2 style="color:#C8001A;margin:0 0 6px;">SSL-Zertifikate — Ablaufwarnung</h2>'
        . '<div style="font-size:12px;color:#64748b;margin-bottom:16px;">Stand: ' . date('d.m.Y H:i') . ' Uhr</div>'
        . $banner
        . '<table style="border-collapse:collapse;width:100%;font-size:14px;">'
        . '<thead><tr style="background:#f1f5f9;">'
        .   '<th style="text-align:left;padding:8px 12px;border-bottom:2px solid #e5e7eb;">Domain / Verlängerung</th>'
        .   '<th style="text-align:left;padding:8px 12px;border-bottom:2px solid #e5e7eb;">Restlaufzeit</th>'
        .   '<th style="text-align:left;padding:8px 12px;border-bottom:2px solid #e5e7eb;">Läuft ab am</th>'
        . '</tr></thead><tbody>' . $rows . '</tbody></table>'
        . '<div style="margin-top:18px;font-size:12px;color:#94a3b8;">Automatische Meldung des SSL-Monitors. '
        . 'Stufen: &lt;30 Tage (einmalig), &lt;10 Tage (einmalig), &lt;1 Tag (täglich).</div>'
        . '</div>';

    return ['subject' => $subject, 'html' => $html];
}

/**
 * Führt die Warnmail-Logik aus.
 *   $execute = true  → versendet fällige Mails und schreibt den Status fort (Cron).
 *   $execute = false → nur Vorschau (kein Versand, kein Statusschreiben).
 *
 * @return array Zusammenfassung (für Logging / UI).
 */
function sslRunAlerts(bool $execute): array {
    require_once __DIR__ . '/mailer.php';

    $cache = loadSslCache();
    if ($cache === null) {
        $results = checkAllCerts();
        saveSslCache($results);
    } else {
        $results = is_array($cache['results']) ? $cache['results'] : [];
    }

    $today = date('Y-m-d');
    $state = sslLoadAlertState();
    $notes = sslLoadNotes();
    $eval  = sslEvaluateAlerts($results, $state, $today);
    $send  = $eval['send'];

    $summary = [
        'date'       => $today,
        'count'      => count($send),
        'hosts'      => array_keys($send),
        'executed'   => $execute,
        'sent'       => false,
        'recipients' => [],
        'failed'     => [],
    ];

    if (!empty($send)) {
        $mail = sslRenderAlertEmail($send, $notes);
        $summary['subject'] = $mail['subject'];
        if ($execute) {
            $recips = sslRecipients();
            $mailer = new SmtpMailer();
            $failed = $mailer->sendToMany($recips, $mail['subject'], $mail['html']);
            $summary['recipients'] = $recips;
            $summary['failed']     = $failed;
            $summary['sent']       = count($failed) < count($recips);
        }
    }

    if ($execute) {
        sslSaveAlertState($eval['state']);   // auch Resets persistieren
    }
    return $summary;
}

/**
 * Test-/Vorschauversand: schickt eine Mail mit ALLEN aktuell in einer Warnstufe
 * befindlichen Zertifikaten an $to (ohne Dedup, ohne Statusänderung).
 * @return array{ok:bool, count:int, to:array, error?:string}
 */
function sslSendAlertTest(string $to): array {
    require_once __DIR__ . '/mailer.php';

    $recips = sslParseEmailList($to);
    if (empty($recips)) $recips = sslRecipients();

    $cache   = loadSslCache();
    $results = ($cache !== null && is_array($cache['results'])) ? $cache['results'] : checkAllCerts();
    $send    = sslAllInRange($results);
    $notes   = sslLoadNotes();

    if (empty($send)) {
        return ['ok' => false, 'count' => 0, 'to' => $recips, 'error' => 'Aktuell ist kein Zertifikat in einer Warnstufe (<30 Tage).'];
    }
    $mail   = sslRenderAlertEmail($send, $notes);
    $mailer = new SmtpMailer();
    $failed = $mailer->sendToMany($recips, '[TEST] ' . $mail['subject'], $mail['html']);
    return ['ok' => count($failed) < count($recips), 'count' => count($send), 'to' => $recips, 'failed' => $failed];
}

/**
 * Baut Betreff + HTML einer reinen Übersichtsmail über ALLE Domains mit ihren
 * Ablaufdaten (sortiert nach Restlaufzeit, kürzeste zuerst; Fehler ans Ende).
 * @return array{subject:string, html:string}
 */
function sslRenderDomainListEmail(array $results, array $notes = [], int $limit = 0): array {
    uasort($results, static function ($a, $b) {
        $da = !empty($a['error']) || !isset($a['days_left']) ? PHP_INT_MAX : (int)$a['days_left'];
        $db = !empty($b['error']) || !isset($b['days_left']) ? PHP_INT_MAX : (int)$b['days_left'];
        return $da <=> $db;
    });

    // Optional auf die N als nächstes ablaufenden Zertifikate begrenzen
    // (Fehler ohne Ablaufdatum fallen durch die Sortierung ans Ende und damit raus).
    if ($limit > 0) {
        $results = array_slice($results, 0, $limit, true);
    }
    $shown = count($results);

    $rows = '';
    foreach ($results as $host => $r) {
        $hostHtml = '<strong style="color:#0f172a;">' . htmlspecialchars((string)$host, ENT_QUOTES, 'UTF-8') . '</strong>';
        if (!empty($r['error'])) {
            $rows .= '<tr>'
                . '<td style="padding:8px 12px;border-bottom:1px solid #e5e7eb;">' . $hostHtml . '</td>'
                . '<td style="padding:8px 12px;border-bottom:1px solid #e5e7eb;color:#64748b;">—</td>'
                . '<td style="padding:8px 12px;border-bottom:1px solid #e5e7eb;color:#dc3545;">Fehler: ' . htmlspecialchars((string)$r['error'], ENT_QUOTES, 'UTF-8') . '</td>'
                . '</tr>';
            continue;
        }
        $days  = (int)($r['days_left'] ?? 0);
        $tier  = sslAlertTier($days);
        $color = $days <= 0 ? '#b02a37' : ($tier >= 2 ? '#dc3545' : ($tier === 1 ? '#fd7e14' : '#198754'));
        $left  = $days > 0 ? ($days . ' Tage') : 'ABGELAUFEN';
        $rows .= '<tr>'
            . '<td style="padding:8px 12px;border-bottom:1px solid #e5e7eb;">' . $hostHtml . '</td>'
            . '<td style="padding:8px 12px;border-bottom:1px solid #e5e7eb;white-space:nowrap;color:#334155;">' . htmlspecialchars((string)($r['valid_to'] ?? '—'), ENT_QUOTES, 'UTF-8') . '</td>'
            . '<td style="padding:8px 12px;border-bottom:1px solid #e5e7eb;white-space:nowrap;color:' . $color . ';font-weight:bold;">' . $left . '</td>'
            . '</tr>';
    }

    $heading = $limit > 0 ? 'SSL-Zertifikate — nächste Abläufe' : 'SSL-Zertifikate — Übersicht';
    $html = '<div style="font-family:Arial,Helvetica,sans-serif;max-width:680px;margin:0 auto;color:#0f172a;">'
        . '<h2 style="color:#C8001A;margin:0 0 6px;">' . $heading . '</h2>'
        . '<div style="font-size:12px;color:#64748b;margin-bottom:16px;">Stand: ' . date('d.m.Y H:i') . ' Uhr &bull; ' . $shown . ' Domain(s)</div>'
        . '<table style="border-collapse:collapse;width:100%;font-size:14px;">'
        . '<thead><tr style="background:#f1f5f9;">'
        .   '<th style="text-align:left;padding:8px 12px;border-bottom:2px solid #e5e7eb;">Domain</th>'
        .   '<th style="text-align:left;padding:8px 12px;border-bottom:2px solid #e5e7eb;">Läuft ab am</th>'
        .   '<th style="text-align:left;padding:8px 12px;border-bottom:2px solid #e5e7eb;">Restlaufzeit</th>'
        . '</tr></thead><tbody>' . $rows . '</tbody></table>'
        . '<div style="margin-top:18px;font-size:12px;color:#94a3b8;">Automatische Übersicht des SSL-Monitors.</div>'
        . '</div>';

    $subject = $limit > 0
        ? 'SSL-Zertifikate — nächste ' . $shown . ' Abläufe'
        : 'SSL-Zertifikate — Übersicht (' . $shown . ' Domains)';
    return ['subject' => $subject, 'html' => $html];
}

/**
 * Versendet die komplette Domain-Übersicht (alle Domains + Ablaufdaten) an $to.
 * Reiner Info-/Testversand, ohne Statusänderung.
 * @return array{ok:bool, count:int, to:array, failed?:array}
 */
function sslSendDomainList(string $to): array {
    require_once __DIR__ . '/mailer.php';

    $recips = sslParseEmailList($to);
    if (empty($recips)) $recips = sslRecipients();

    $cache   = loadSslCache();
    $results = ($cache !== null && is_array($cache['results'])) ? $cache['results'] : checkAllCerts();
    foreach (SSL_DOMAINS as $d) {
        if (!isset($results[$d]) || !is_array($results[$d])) {
            $results[$d] = ['host' => $d, 'error' => 'Kein Prüfergebnis vorhanden'];
        }
    }

    // Nur die drei als nächstes ablaufenden Domains ausgeben
    $mail   = sslRenderDomainListEmail($results, sslLoadNotes(), 3);
    $mailer = new SmtpMailer();
    $failed = $mailer->sendToMany($recips, $mail['subject'], $mail['html']);
    return ['ok' => count($failed) < count($recips), 'count' => min(3, count($results)), 'to' => $recips, 'failed' => $failed];
}
