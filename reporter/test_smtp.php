<?php
/**
 * Direkter SMTP-Test für DHS Admin-Backend
 *
 * Testet:
 *  1. SMTP-Verbindung (TCP + TLS-Handshake)
 *  2. Template-Rendering (Platzhalter-Ersetzung)
 *  3. Echten Mail-Versand via SmtpMailer
 *  4. SmtpMailer::sendNotification()
 *  5. Mailer-DB-Eintrag nach frb_no_user-Versand
 *
 * Verwendung:
 *   php test_smtp.php [--to empfaenger@example.com] [--skip-send] [--skip-db]
 *
 * Optionen:
 *   --to <addr>   Ziel-Adresse für Testmails (Standard: ADMIN_EMAIL aus .env)
 *   --skip-send   SMTP-Verbindung prüfen, aber keine Mail wirklich senden
 *   --skip-db     DB-Prüfung überspringen
 */

declare(strict_types=1);

// ── CLI-Argumente ─────────────────────────────────────────────────────────────

$opts      = getopt('', ['to:', 'skip-send', 'skip-db']);
$skipSend  = isset($opts['skip-send']);
$skipDb    = isset($opts['skip-db']);

// Zunächst .env laden, danach --to auflösen (damit ADMIN_EMAIL verfügbar ist)
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/mailer.php';

if (php_sapi_name() !== 'cli') {
    requireModule('mailer');
}

$testTo = $opts['to'] ?? env('ADMIN_EMAIL', 'schramm@objectix.de');

// ── Hilfsfunktionen ───────────────────────────────────────────────────────────

$passed = 0;
$failed = 0;

function ok(string $label): void {
    global $passed;
    $passed++;
    echo "\033[32m  ✓\033[0m  $label\n";
}

function fail(string $label, string $reason = ''): void {
    global $failed;
    $failed++;
    $msg = "\033[31m  ✗\033[0m  $label";
    if ($reason) $msg .= "\n       → $reason";
    echo "$msg\n";
}

function section(string $title): void {
    echo "\n\033[1;34m── $title\033[0m\n";
}

// ── TEST 1: .env vollständig ──────────────────────────────────────────────────

section('1  .env / Konfiguration');

$required = ['SMTP_HOST', 'SMTP_PORT', 'SMTP_USER', 'SMTP_PASS', 'SMTP_FROM', 'DB_HOST_ionos', 'DB_NAME_ionos'];
foreach ($required as $key) {
    $val = env($key, '');
    if ($val !== '') {
        ok("$key gesetzt");
    } else {
        fail("$key fehlt in .env");
    }
}

// ── TEST 2: Mail-Templates vorhanden ──────────────────────────────────────────

section('2  Mail-Templates');

$templates = [
    'spende'   => __DIR__ . '/mail_templates/spende.html',
    'mitglied' => __DIR__ . '/mail_templates/mitglied.html',
];

foreach ($templates as $name => $path) {
    if (!file_exists($path)) {
        fail("$name.html nicht gefunden", $path);
        continue;
    }
    ok("$name.html vorhanden");

    $content = file_get_contents($path);
    foreach (['{{LIEBER}}', '{{NACHNAME}}', '{{BETRAG}}'] as $ph) {
        if (str_contains($content, $ph)) {
            ok("  Platzhalter $ph in $name.html");
        } else {
            fail("  Platzhalter $ph fehlt in $name.html");
        }
    }
    if ($name === 'mitglied') {
        foreach (['{{MAIL}}', '{{PASSWORD}}'] as $ph) {
            if (str_contains($content, $ph)) {
                ok("  Platzhalter $ph in $name.html");
            } else {
                fail("  Platzhalter $ph fehlt in $name.html");
            }
        }
    }
}

// ── TEST 3: Platzhalter-Ersetzung ─────────────────────────────────────────────

section('3  Platzhalter-Ersetzung');

$spendeTpl = file_get_contents($templates['spende']);
$rendered  = str_replace(
    ['{{LIEBER}}',           '{{NACHNAME}}', '{{INTERVALL}}',  '{{BETRAG}}', '{{MAIL}}', '{{PASSWORD}}'],
    ['Sehr geehrter Herr',   'Mustermann',   'monatliche',     '25,00',      '',          ''],
    $spendeTpl
);

if (!str_contains($rendered, '{{LIEBER}}') && str_contains($rendered, 'Sehr geehrter Herr')) {
    ok('{{LIEBER}} korrekt ersetzt');
} else {
    fail('{{LIEBER}} nicht ersetzt');
}

if (!str_contains($rendered, '{{NACHNAME}}') && str_contains($rendered, 'Mustermann')) {
    ok('{{NACHNAME}} korrekt ersetzt');
} else {
    fail('{{NACHNAME}} nicht ersetzt');
}

if (!str_contains($rendered, '{{BETRAG}}') && str_contains($rendered, '25,00')) {
    ok('{{BETRAG}} korrekt ersetzt');
} else {
    fail('{{BETRAG}} nicht ersetzt');
}

// ── TEST 4: SMTP-Verbindung (TCP + TLS) ───────────────────────────────────────

section('4  SMTP-Verbindung');

$smtpHost = env('SMTP_HOST', '');
$smtpPort = (int)env('SMTP_PORT', '587');
$smtpEnc  = strtolower(env('SMTP_SECURE', env('SMTP_ENCRYPTION', 'tls')));

$hostname = ($smtpEnc === 'ssl') ? 'ssl://' . $smtpHost : $smtpHost;

$socket = @fsockopen($hostname, $smtpPort, $errno, $errstr, 10);
if (!$socket) {
    fail("TCP-Verbindung zu $smtpHost:$smtpPort", "$errstr ($errno)");
} else {
    ok("TCP-Verbindung zu $smtpHost:$smtpPort");
    stream_set_timeout($socket, 10);

    $banner = fgets($socket, 512);
    if ($banner && str_starts_with($banner, '220')) {
        ok("SMTP-Banner empfangen: " . trim($banner));
    } else {
        fail("Kein gültiger SMTP-Banner", trim((string)$banner));
    }

    fwrite($socket, "EHLO test\r\n");
    $ehlo = '';
    while ($line = fgets($socket, 512)) {
        $ehlo .= $line;
        if (isset($line[3]) && $line[3] === ' ') break;
    }
    if (str_starts_with($ehlo, '250')) {
        ok("EHLO erfolgreich");
    } else {
        fail("EHLO fehlgeschlagen", trim($ehlo));
    }

    if ($smtpEnc === 'tls') {
        fwrite($socket, "STARTTLS\r\n");
        $tlsResp = fgets($socket, 512);
        if ($tlsResp && str_starts_with($tlsResp, '220')) {
            $tlsOk = stream_socket_enable_crypto($socket, true,
                STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
            if ($tlsOk) {
                ok("TLS-Handshake erfolgreich");
            } else {
                fail("TLS-Handshake fehlgeschlagen");
            }
        } else {
            fail("STARTTLS abgelehnt", trim((string)$tlsResp));
        }
    }

    fwrite($socket, "QUIT\r\n");
    fclose($socket);
}

// ── TEST 5: Mail tatsächlich versenden ────────────────────────────────────────

section('5  Mail-Versand (SmtpMailer)');

if ($skipSend) {
    echo "  \033[33m(übersprungen via --skip-send)\033[0m\n";
} else {
    $mailer = new SmtpMailer();

    // 5a: Einfache Text-Mail
    $simpleHtml = '<html><body><p>Test-Mail vom DHS Admin-Backend — ' . date('d.m.Y H:i:s') . '</p></body></html>';
    $result = $mailer->send($testTo, 'DHS Test: SMTP-Prüfung ' . date('H:i:s'), $simpleHtml);

    if ($result) {
        ok("Einfache Mail gesendet an $testTo");
    } else {
        $errs = implode('; ', $mailer->getErrors());
        fail("Einfache Mail fehlgeschlagen", $errs);
    }

    // 5b: Spenden-Template
    $spendeTpl    = file_get_contents($templates['spende']);
    $spendeBody   = str_replace(
        ['{{LIEBER}}',          '{{NACHNAME}}', '{{INTERVALL}}', '{{BETRAG}}', '{{MAIL}}', '{{PASSWORD}}'],
        ['Sehr geehrte/r',      'Testperson',   'monatliche',    '10,00',      '',          ''],
        $spendeTpl
    );
    $resultSpende = $mailer->send($testTo, 'DHS Test: Spenden-Template ' . date('H:i:s'), $spendeBody);
    if ($resultSpende) {
        ok("Spenden-Template gesendet an $testTo");
    } else {
        $errs = implode('; ', $mailer->getErrors());
        fail("Spenden-Template fehlgeschlagen", $errs);
    }

    // 5c: Mitglieds-Template
    $mitgliedTpl  = file_get_contents($templates['mitglied']);
    $mitgliedBody = str_replace(
        ['{{LIEBER}}',          '{{NACHNAME}}', '{{INTERVALL}}', '{{BETRAG}}', '{{MAIL}}',           '{{PASSWORD}}'],
        ['Sehr geehrter Herr',  'Mustermann',   'jährliche',     '60,00',      'test@herzstiftung.de', 'TestPass123'],
        $mitgliedTpl
    );
    $resultMitgl  = $mailer->send($testTo, 'DHS Test: Mitglieds-Template ' . date('H:i:s'), $mitgliedBody);
    if ($resultMitgl) {
        ok("Mitglieds-Template gesendet an $testTo");
    } else {
        $errs = implode('; ', $mailer->getErrors());
        fail("Mitglieds-Template fehlgeschlagen", $errs);
    }

    // 5d: sendNotification
    $resultNotif = $mailer->sendNotification('SMTP-Test', [
        'Zeitpunkt' => date('d.m.Y H:i:s'),
        'Ziel'      => $testTo,
        'Skript'    => basename(__FILE__),
    ], 'test_smtp.php');
    if ($resultNotif) {
        ok("sendNotification() gesendet an $testTo");
    } else {
        $errs = implode('; ', $mailer->getErrors());
        fail("sendNotification() fehlgeschlagen", $errs);
    }
}

// ── TEST 6: Mailer-Tabelle (DB-Eintrag nach Versand) ─────────────────────────

section('6  DB – Mailer-Tabelle');

if ($skipDb) {
    echo "  \033[33m(übersprungen via --skip-db)\033[0m\n";
} else {
    try {
        $origin = env('DB_ORIGIN', 'ionos');
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            env('DB_HOST_' . $origin, 'localhost'),
            env('DB_PORT_' . $origin, '3306'),
            env('DB_NAME_' . $origin)
        );
        $pdo = new PDO($dsn, env('DB_USER_' . $origin), env('DB_PASS_' . $origin), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        ok("DB-Verbindung ($origin: " . env('DB_NAME_' . $origin) . ")");

        // Prüfen ob Tabelle existiert
        $tables = $pdo->query("SHOW TABLES LIKE 'mailer'")->fetchAll();
        if (!empty($tables)) {
            ok("Tabelle 'mailer' vorhanden");
        } else {
            fail("Tabelle 'mailer' nicht gefunden");
        }

        // Letzten Eintrag prüfen (sollte der eben gesendete Test sein)
        if (!$skipSend) {
            $recent = $pdo->prepare(
                "SELECT id, address, subject, timestamp FROM mailer
                 WHERE address = :addr ORDER BY id DESC LIMIT 1"
            );
            $recent->execute([':addr' => $testTo]);
            $row = $recent->fetch(PDO::FETCH_ASSOC);

            // frb_no_user.php schreibt in die Mailer-Tabelle nach erfolgreichem Versand.
            // test_smtp.php sendet direkt via SmtpMailer — das schreibt NICHT in die DB.
            // Daher nur Struktur-Check, kein Inhalt-Check hier.
            if ($row) {
                ok("Mailer-Tabelle hat Einträge (letzter: ID {$row['id']}, {$row['address']})");
            } else {
                echo "  \033[33m  ⚠\033[0m  Keine Einträge für $testTo (frb_no_user.php schreibt nach HTTP-POST)\n";
            }
        }

        // Struktur prüfen
        $cols = $pdo->query("SHOW COLUMNS FROM mailer")->fetchAll(PDO::FETCH_COLUMN);
        $expectedCols = ['address', 'subject', 'content', 'checksum', 'timestamp'];
        foreach ($expectedCols as $col) {
            if (in_array($col, $cols)) {
                ok("Spalte 'mailer.$col' vorhanden");
            } else {
                fail("Spalte 'mailer.$col' fehlt");
            }
        }

    } catch (PDOException $e) {
        fail("DB-Verbindung", $e->getMessage());
    }
}

// ── ERGEBNIS ──────────────────────────────────────────────────────────────────

echo "\n" . str_repeat('─', 50) . "\n";
echo "Ergebnis: \033[32m$passed bestanden\033[0m";
if ($failed > 0) {
    echo "  \033[31m$failed fehlgeschlagen\033[0m";
}
echo "\n";
if ($failed > 0) {
    exit(1);
}
