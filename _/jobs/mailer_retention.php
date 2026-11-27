<?php
declare(strict_types=1);

/**
 * mailer_retention.php — Rotation/Retention der `mailer`-Tabelle.
 *
 * Stufe A (Body-Verschlankung): Zeilen älter als BODY_DAYS werden VOLLSTÄNDIG
 *   (inkl. content) ins Archiv `mailer_archive` kopiert und anschließend in der
 *   Live-Tabelle auf content=NULL gesetzt. Metadaten bleiben live für Statistik/Feed.
 *
 * Stufe B (Löschung mit Archiv): Zeilen älter als DELETE_DAYS werden aus der
 *   Live-Tabelle gelöscht. Sie sind über Stufe A bereits vollständig im Archiv;
 *   ein Sicherheitsnetz archiviert etwaige Nachzügler vor dem Löschen.
 *
 * Das Archiv ist reine Kaltablage (nur PRIMARY + timestamp-Index), liegt also
 * NICHT im heißen Buffer-Pool-Pfad der Live-Tabelle.
 *
 * Aufruf:
 *   php mailer_retention.php [--dry-run] [--optimize]
 *                           [--body-days=90] [--delete-days=365] [--batch=2000]
 */

require_once '/data/app/vhosts/adapter/_/topics/env_loader.php';
$cfg = loadEnv('/data/app/vhosts/adapter/.env');

// ── Parameter (CLI überschreibt .env überschreibt Default) ─────────────────────
function argVal(array $argv, string $name, $default) {
    foreach ($argv as $a) {
        if (str_starts_with($a, "--$name=")) return substr($a, strlen("--$name=") + 0);
    }
    return $default;
}
$dry       = in_array('--dry-run', $argv, true);
$doOpt     = in_array('--optimize', $argv, true);
$BODY_DAYS   = (int) argVal($argv, 'body-days',   $cfg['MAILER_BODY_DAYS']   ?? 90);
$DELETE_DAYS = (int) argVal($argv, 'delete-days', $cfg['MAILER_DELETE_DAYS'] ?? 365);
$BATCH       = max(200, (int) argVal($argv, 'batch', 2000));

// ── Verbindung ─────────────────────────────────────────────────────────────────
mysqli_report(MYSQLI_REPORT_OFF);
$db = @mysqli_connect(
    (string) ($cfg['DB_ADAPTER_HOST'] ?? 'localhost'),
    (string) ($cfg['DB_ADAPTER_USER'] ?? ''),
    (string) ($cfg['DB_ADAPTER_PASS'] ?? ''),
    (string) ($cfg['DB_ADAPTER_NAME'] ?? '')
);
if (!$db) {
    fwrite(STDERR, '[mailer_retention] DB-Verbindung fehlgeschlagen: ' . mysqli_connect_error() . "\n");
    exit(1);
}
mysqli_set_charset($db, 'utf8mb4');

function q(mysqli $db, string $sql) {
    $r = mysqli_query($db, $sql);
    if ($r === false) {
        throw new RuntimeException('SQL-Fehler: ' . mysqli_error($db) . ' | ' . $sql);
    }
    return $r;
}
function scalar(mysqli $db, string $sql) {
    $r = q($db, $sql);
    $row = mysqli_fetch_row($r);
    return $row ? $row[0] : null;
}

$start = microtime(true);
echo '[' . date('Y-m-d H:i:s') . "] mailer_retention  BODY_DAYS=$BODY_DAYS  DELETE_DAYS=$DELETE_DAYS  BATCH=$BATCH  "
   . ($dry ? '(DRY-RUN)' : '(LIVE)') . "\n";

try {
    // ── 1) Archiv-Tabelle sicherstellen + verschlanken ────────────────────────
    if (!$dry) {
        q($db, 'CREATE TABLE IF NOT EXISTS mailer_archive LIKE mailer');
        $present = [];
        $r = q($db, 'SHOW INDEX FROM mailer_archive');
        while ($x = mysqli_fetch_assoc($r)) { $present[$x['Key_name']] = true; }
        // Archiv braucht nur PRIMARY (id) + einen timestamp-Index für Recherche.
        foreach (['idx_mailer_checksum', 'checksum', 'email', 'idx_mailer_address', 'statmailIndex'] as $dropIdx) {
            if (isset($present[$dropIdx])) {
                try { q($db, "ALTER TABLE mailer_archive DROP INDEX `$dropIdx`"); echo "  Archiv-Index entfernt: $dropIdx\n"; }
                catch (Throwable $e) { /* egal */ }
            }
        }
    }

    // ── 2) Umfang ermitteln ───────────────────────────────────────────────────
    $cntA = (int) scalar($db, "SELECT COUNT(*) FROM mailer WHERE `timestamp` < (NOW() - INTERVAL $BODY_DAYS DAY) AND content IS NOT NULL");
    $cntB = (int) scalar($db, "SELECT COUNT(*) FROM mailer WHERE `timestamp` < (NOW() - INTERVAL $DELETE_DAYS DAY)");
    echo "  Stufe A (Body archivieren + nullen, > $BODY_DAYS Tage): " . number_format($cntA, 0, ',', '.') . " Zeilen\n";
    echo "  Stufe B (löschen, im Archiv behalten, > $DELETE_DAYS Tage): " . number_format($cntB, 0, ',', '.') . " Zeilen\n";

    if ($dry) {
        echo "  DRY-RUN – keine Änderungen vorgenommen.\n";
        exit(0);
    }

    // ── 3) STUFE A: vollständig archivieren, dann content=NULL ─────────────────
    $archivedA = 0; $nulled = 0;
    while (true) {
        // erst die (noch vollen) Zeilen sichern …
        q($db, "INSERT IGNORE INTO mailer_archive
                SELECT * FROM mailer
                WHERE `timestamp` < (NOW() - INTERVAL $BODY_DAYS DAY) AND content IS NOT NULL
                ORDER BY id LIMIT $BATCH");
        $ins = mysqli_affected_rows($db);
        // … dann exakt dieselben in der Live-Tabelle nullen
        q($db, "UPDATE mailer SET content = NULL
                WHERE `timestamp` < (NOW() - INTERVAL $BODY_DAYS DAY) AND content IS NOT NULL
                ORDER BY id LIMIT $BATCH");
        $upd = mysqli_affected_rows($db);
        $archivedA += max(0, $ins);
        $nulled    += max(0, $upd);
        if ($upd > 0) {
            echo "  … Stufe A: +$ins archiviert, $upd genullt (kumuliert " . number_format($nulled, 0, ',', '.') . ")\n";
        }
        if ($upd <= 0) break;
        usleep(50000); // 50ms Pause – Last/Locks schonen
    }
    echo "  Stufe A fertig: $archivedA neu archiviert, $nulled Bodies genullt.\n";

    // ── 4) STUFE B: aus Live löschen (Archiv behält Vollzeile) ─────────────────
    $archivedB = 0; $deleted = 0;
    while (true) {
        // Sicherheitsnetz: alles Löschbare vorher archivieren (IGNORE behält Vollzeile aus Stufe A)
        q($db, "INSERT IGNORE INTO mailer_archive
                SELECT * FROM mailer
                WHERE `timestamp` < (NOW() - INTERVAL $DELETE_DAYS DAY)
                ORDER BY id LIMIT $BATCH");
        $ins = mysqli_affected_rows($db);
        q($db, "DELETE FROM mailer
                WHERE `timestamp` < (NOW() - INTERVAL $DELETE_DAYS DAY)
                ORDER BY id LIMIT $BATCH");
        $del = mysqli_affected_rows($db);
        $archivedB += max(0, $ins);
        $deleted   += max(0, $del);
        if ($del > 0) {
            echo "  … Stufe B: +$ins archiviert, $del gelöscht (kumuliert " . number_format($deleted, 0, ',', '.') . ")\n";
        }
        if ($del <= 0) break;
        usleep(50000);
    }
    echo "  Stufe B fertig: $archivedB Nachzügler archiviert, $deleted gelöscht.\n";

    // ── 5) Optional: Speicher zurückgewinnen ──────────────────────────────────
    if ($doOpt) {
        echo "  OPTIMIZE TABLE mailer … (rebuild, kann dauern)\n";
        q($db, 'OPTIMIZE TABLE mailer');
        echo "  OPTIMIZE abgeschlossen.\n";
    }

    // ── 6) Kennzahlen ──────────────────────────────────────────────────────────
    $liveRows = (int) scalar($db, 'SELECT COUNT(*) FROM mailer');
    $arcRows  = (int) scalar($db, 'SELECT COUNT(*) FROM mailer_archive');
    $liveMb   = scalar($db, "SELECT ROUND((data_length+index_length)/1048576) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='mailer'");
    $arcMb    = scalar($db, "SELECT ROUND((data_length+index_length)/1048576) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='mailer_archive'");
    echo '  Ergebnis: mailer=' . number_format($liveRows, 0, ',', '.') . " Zeilen (~{$liveMb} MB), "
       . 'mailer_archive=' . number_format($arcRows, 0, ',', '.') . " Zeilen (~{$arcMb} MB)\n";
    echo '  Laufzeit: ' . round(microtime(true) - $start, 1) . " s\n";
} catch (Throwable $e) {
    fwrite(STDERR, '[mailer_retention] FEHLER: ' . $e->getMessage() . "\n");
    exit(1);
}
