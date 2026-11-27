<?php
/**
 * Synchronisiert alle Einträge der Tabelle "mailer" von ionos -> continum.
 *
 * Strategie:
 *   - Es wird NICHT die ionos-`id` übertragen, da `id` AUTO_INCREMENT/PK ist.
 *     Continum vergibt eigene IDs.
 *   - Duplikate werden über die UNIQUE-Spalte `checksum` erkannt:
 *     INSERT IGNORE überspringt Datensätze, die schon existieren.
 *   - Verarbeitung in Chunks, damit auch große Tabellen mit longtext-Feldern
 *     speicherschonend übertragen werden.
 *   - PDO mit Prepared Statements (kein SQL-Injection-Risiko, schnell).
 *
 * Aufruf:
 *   php sync_mailer.php
 *
 * Optional per ENV oder direkt unten konfigurieren:
 *   IONOS_HOST, IONOS_DB, IONOS_USER, IONOS_PASS
 *   CONT_HOST,  CONT_DB,  CONT_USER,  CONT_PAS
 
 DB_HOST_continum_stage=app01-live
 DB_PORT_continum_stage=3306
 DB_NAME_continum_stage=DHSADAPTER_STAGE
 DB_USER_continum_stage=DHSADAPTER_STAGE_dbu_2
 DB_PASS_continum_stage=Chah8Fei:nooKah%

 # ------------------------------------------------------------
 # DB: ionos — DHSADAPTER_TEST / adapter.herzstiftung.de
 # ------------------------------------------------------------
 DB_HOST_ionos=adapter.herzstiftung.de
 DB_PORT_ionos=3306
 DB_NAME_ionos=DHSADAPTER_TEST
 DB_USER_ionos=admin
 DB_PASS_ionos=1303mack
 
 
 */

declare(strict_types=1);

// -------------------- Konfiguration --------------------
$config = [
    'ionos' => [
        'host' => getenv('IONOS_HOST') ?: 'adapter.herzstiftung.de',
        'db'   => getenv('IONOS_DB')   ?: 'DHSADAPTER_TEST',
        'user' => getenv('IONOS_USER') ?: 'admin',
        'pass' => getenv('IONOS_PASS') ?: '1303mack',
        'port' => 3306,
    ],
    'continum' => [
        'host' => getenv('CONT_HOST') ?: 'app01-live',
        'db'   => getenv('CONT_DB')   ?: 'DHSADAPTER_STAGE',
        'user' => getenv('CONT_USER') ?: 'DHSADAPTER_STAGE_dbu_2',
        'pass' => getenv('CONT_PASS') ?: 'Chah8Fei:nooKah%',
        'port' => 3306,
    ],
];

// Wie viele Zeilen pro Transaktion in das Ziel schreiben.
// Bei großen content-Feldern (longtext) lieber kleiner.
const CHUNK_SIZE = 200;

// Wenn true, wird vor Schreibvorgängen nichts geschrieben (Trockenlauf).
const DRY_RUN = false;

// -------------------- Helfer --------------------
function connect(array $cfg): PDO
{
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        $cfg['host'], $cfg['port'], $cfg['db']
    );
    return new PDO($dsn, $cfg['user'], $cfg['pass'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        // Für unbuffered queries auf der Quelle, damit longtext nicht alles
        // gleichzeitig im RAM landet:
        PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false,
    ]);
}

function logLine(string $msg): void
{
    fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL);
}

// -------------------- Hauptablauf --------------------
try {
    logLine('Verbinde zu ionos …');
    $src = connect($config['ionos']);

    logLine('Verbinde zu continum …');
    // Das Ziel braucht buffered queries (Default), damit man parallel schreiben
    // kann, während der Source-Cursor offen ist.
    $dstCfg = $config['continum'];
    $dst = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $dstCfg['host'], $dstCfg['port'], $dstCfg['db']),
        $dstCfg['user'], $dstCfg['pass'],
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );

    // Anzahl der Quell-Zeilen für Fortschrittsanzeige.
    $total = (int) $src->query('SELECT COUNT(*) FROM mailer')->fetchColumn();
    logLine("Quelle enthält $total Zeilen.");

    // Quelle: streamen, sortiert nach id für deterministische Reihenfolge.
    $select = $src->prepare(
        'SELECT timestamp, smtp_response, address, subject, content, checksum
         FROM mailer
         ORDER BY id ASC'
    );
    $select->execute();

    // Ziel: INSERT IGNORE wegen UNIQUE(checksum).
    $insertSql = 'INSERT IGNORE INTO mailer
                  (timestamp, smtp_response, address, subject, content, checksum)
                  VALUES (?, ?, ?, ?, ?, ?)';
    $insert = $dst->prepare($insertSql);

    $read = 0;
    $written = 0;
    $skipped = 0;
    $batch = 0;

    if (!DRY_RUN) {
        $dst->beginTransaction();
    }

    while ($row = $select->fetch()) {
        $read++;

        if (!DRY_RUN) {
            $insert->execute([
                $row['timestamp'],
                $row['smtp_response'],
                $row['address'],
                $row['subject'],
                $row['content'],
                $row['checksum'],
            ]);
            // rowCount() liefert 1 bei Insert, 0 wenn IGNORE wegen Duplikat.
            if ($insert->rowCount() === 1) {
                $written++;
            } else {
                $skipped++;
            }
        }

        $batch++;

        // Chunk abschließen
        if ($batch >= CHUNK_SIZE) {
            if (!DRY_RUN) {
                $dst->commit();
                $dst->beginTransaction();
            }
            $batch = 0;
            logLine(sprintf(
                'Fortschritt: %d / %d gelesen | %d geschrieben | %d übersprungen',
                $read, $total, $written, $skipped
            ));
        }
    }

    if (!DRY_RUN && $dst->inTransaction()) {
        $dst->commit();
    }

    logLine('Fertig.');
    logLine(sprintf(
        'Gelesen: %d | Geschrieben: %d | Übersprungen (Duplikate): %d',
        $read, $written, $skipped
    ));

} catch (Throwable $e) {
    if (isset($dst) && $dst instanceof PDO && $dst->inTransaction()) {
        $dst->rollBack();
    }
    fwrite(STDERR, 'FEHLER: ' . $e->getMessage() . PHP_EOL);
    fwrite(STDERR, $e->getTraceAsString() . PHP_EOL);
    exit(1);
}
