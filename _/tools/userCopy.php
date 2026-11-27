#!/usr/bin/env php
<?php
require_once dirname(__DIR__, 2) . '/config/bootstrap.php';
/**
 * copy_user.php
 *
 * Nutzt identische Schemas von `user1` (Quelle) und `user` (Ziel).
 * Standard: kopiert Datensatz mit id=13 und lässt die Ziel-ID neu vergeben (Auto-Increment).
 *
 * Aufrufbeispiele:
 *   php copy_user.php                      # id=13, ohne id übernehmen (neue ID)
 *   php copy_user.php 13                   # explizit id=13
 *   php copy_user.php 13 --keep-id         # id=13 beibehalten (Fehler, falls in Ziel vorhanden)
 */

$DB_HOST = '127.0.0.1';
$DB_NAME = 'DHSADAPTER_TEST';
$DB_USER = dhsRequiredEnv('DHS_MIGRATED_TOOLS_USERCOPY_PHP_0654368E_DB_USER_1');
$DB_PASS = dhsRequiredEnv('DHS_MIGRATED_TOOLS_USERCOPY_PHP_0654368E_DB_PASS_1');
$DB_CHARSET = 'utf8mb4';

$SOURCE_TABLE = 'user_last';
$TARGET_TABLE = 'user';

// ---- CLI-Parameter ----
$sourceId = isset($argv[1]) ? $argv[1] : 'Fletch'; //
$keepId   = in_array('--keep-id', $argv, true);

echo "⛏️  Kopiere Datensatz email={$sourceId} von `{$SOURCE_TABLE}` nach `{$TARGET_TABLE}`"
   . ($keepId ? " (mit gleicher id)\n" : " (mit neuer id)\n");

// ---- DB verbinden ----
$dsn = "mysql:host={$DB_HOST};dbname={$DB_NAME};charset={$DB_CHARSET}";
$options = [
  PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
  PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
  PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
  $pdo = new PDO($dsn, $DB_USER, $DB_PASS, $options);
} catch (Throwable $e) {
  fwrite(STDERR, "❌ DB-Verbindung fehlgeschlagen: " . $e->getMessage() . PHP_EOL);
  exit(1);
}

// ---- Hilfsfunktion: Spaltenliste dynamisch holen ----
function getColumns(PDO $pdo, string $table, bool $excludeAutoId): array {
  $stmt = $pdo->query("SHOW FULL COLUMNS FROM `{$table}`");
  $cols = [];
  while ($row = $stmt->fetch()) {
    $field = $row['Field'];
    $extra = strtolower($row['Extra'] ?? '');
    if ($excludeAutoId && ($extra === 'auto_increment' || $field === 'id')) {
      continue;
    }
    $cols[] = $field;
  }
  return $cols;
}

try {
  $pdo->beginTransaction();

  // Prüfen, ob Quelle existiert
  $checkSrc = $pdo->prepare("SELECT COUNT(*) FROM `{$SOURCE_TABLE}` WHERE `email` = :email");
  $checkSrc->execute([':email' => $sourceId]);
  if ($checkSrc->fetchColumn() == 0) {
    throw new RuntimeException("Quelle: Kein Datensatz mit email={$sourceId} in `{$SOURCE_TABLE}` gefunden.");
  }

  // Falls id beibehalten: check, ob Ziel schon existiert
  if ($keepId) {
    $checkTgt = $pdo->prepare("SELECT COUNT(*) FROM `{$TARGET_TABLE}` WHERE `email` = :email");
    $checkTgt->execute([':email' => $sourceId]);
    if ($checkTgt->fetchColumn() > 0) {
      throw new RuntimeException("Ziel: In `{$TARGET_TABLE}` existiert bereits email={$sourceId}. Abbruch (nutze ohne --keep-id oder lösche zuerst).");
    }
  }

  // Spaltenlisten bestimmen
  $columnsForInsert = getColumns($pdo, $TARGET_TABLE, $excludeAutoId = !$keepId);
  if (empty($columnsForInsert)) {
    throw new RuntimeException("Konnte keine Spalten für `{$TARGET_TABLE}` ermitteln.");
  }

  // Gleiche Spalten für SELECT aus der Quelle nehmen
  $columnList = '`' . implode('`,`', $columnsForInsert) . '`';

  // INSERT … SELECT …
  $sql = "INSERT INTO `{$TARGET_TABLE}` ({$columnList})
          SELECT {$columnList} FROM `{$SOURCE_TABLE}` WHERE `email` = :email";

  $ins = $pdo->prepare($sql);
  $ins->execute([':email' => $sourceId]);

  $affected = $ins->rowCount();
  if ($affected !== 1) {
    throw new RuntimeException("Erwartet 1 eingefügten Datensatz, erhalten: {$affected}.");
  }

  $newId = null;
  if (!$keepId) {
    $newId = $pdo->lastInsertId();
  }

  $pdo->commit();

  if ($keepId) {
    echo "✅ Kopiert: email={$sourceId} → email={$sourceId} (beibehalten)\n";
  } else {
    echo "✅ Kopiert: email={$sourceId} → neue id={$newId}\n";
  }

} catch (Throwable $e) {
  if ($pdo->inTransaction()) {
    $pdo->rollBack();
  }
  fwrite(STDERR, "❌ Fehler: " . $e->getMessage() . PHP_EOL);
  exit(1);
}
