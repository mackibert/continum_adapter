<?php
/**
 * uid_autofill.php — Gemeinsame UID-Vergabe-/Dubletten-Logik.
 *
 * Sorgt dafür, dass jeder user-Datensatz eine EINDEUTIGE uid hat:
 *   - Dubletten (mehrere Zeilen mit derselben uid): eine Zeile behält die uid,
 *     alle weiteren erhalten eine neue, freie uid.
 *   - Fehlende uid (0 / NULL): erhalten ebenfalls eine neue, freie uid.
 *
 * Vergabe-Strategie für jede neue uid:
 *   1. zuerst die kleinste LÜCKE im vergebenen uid-Bereich [MIN..MAX],
 *   2. sonst MAX(uid)+1.
 *
 * WICHTIG — warum zeilenweise mit LIMIT 1:
 *   Die `id`-Spalte der user-Tabelle ist NICHT eindeutig (mehrere Datensätze
 *   können id=0 oder dieselbe id haben; vgl. index.php, das uid=0 ebenfalls per
 *   "WHERE uid=0 AND id=:id LIMIT 1" behandelt und sogar id per uid umschreibt).
 *   Stabil identifizierbar ist nur die uid selbst. Deshalb wird jede betroffene
 *   Zeile EINZELN über ihre Alt-Bedingung + LIMIT 1 abgetragen — so erhält jede
 *   physische Zeile garantiert genau eine eigene neue uid. Es wird ausschließlich
 *   die Spalte `uid` geändert, sonst nichts.
 *
 *   Voraussetzung: MySQL/MariaDB (UPDATE ... LIMIT 1).
 *
 * Genutzt von:
 *   - monitor.php        (regelmäßige Auto-Kontrolle im Cron ?action=check + Kachel)
 *   - uid_resequence.php (manuelle Bereinigung)
 *
 * Reine Logik-Datei: kein Output, keine Session, keine Auth.
 */

if (!function_exists('uidGapAllocator')) {

/**
 * Liefert einen Allocator-Closure. Jeder Aufruf gibt die nächste freie UID zurück
 * (kleinste Lücke zuerst, danach MAX+1). Bereits vergebene Werte werden intern
 * reserviert, sodass aufeinanderfolgende Aufrufe NIE kollidieren.
 *
 * @return callable():int
 */
function uidGapAllocator(PDO $db): callable
{
    $used = array_flip(array_map('intval',
        $db->query("SELECT uid FROM user WHERE uid IS NOT NULL AND uid > 0")
           ->fetchAll(PDO::FETCH_COLUMN)));
    // Lücken zählen erst ab der kleinsten vergebenen UID — Werte darunter sind keine
    // „Lücke in der Vergabe", sondern schlicht nie genutzter niedriger Bereich.
    $cursor = max(1, (int)$db->query("SELECT COALESCE(MIN(uid),1) FROM user WHERE uid > 0")->fetchColumn());

    return function () use (&$used, &$cursor): int {
        while (isset($used[$cursor])) { $cursor++; }
        $used[$cursor] = true;
        return $cursor++;
    };
}

/**
 * Ermittelt Dubletten + fehlende UIDs und plant je eine neue, eindeutige UID.
 * Mit $execute=true werden die Änderungen zeilenweise (LIMIT 1) in einer
 * Transaktion geschrieben — ausschließlich Spalte `uid`.
 *
 * @return array{
 *   dup_groups:int,                 // Anzahl uid-Werte, die mehrfach vorkommen
 *   dup_rows:int,                   // Zeilen, die wegen Dublette neu vergeben werden
 *   missing:int,                    // Zeilen mit uid = 0 / NULL
 *   reassigned:int,                 // Gesamtzahl neu vergebener UIDs (= count(ops))
 *   ops:array<int,array{type:string,old:?int,new:int}>, // Plan (old uid → new uid)
 *   executed:bool,
 *   error:?string
 * }
 */
function uidDedupeAndFill(PDO $db, bool $execute = false): array
{
    // Dubletten: uid > 0, die mehr als einmal vorkommt. Pro Gruppe (count-1) Zeilen neu.
    $dupGroups = $db->query(
        "SELECT uid, COUNT(*) AS c FROM user
          WHERE uid IS NOT NULL AND uid > 0
          GROUP BY uid HAVING c > 1
          ORDER BY uid ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    $missing = (int)$db->query("SELECT COUNT(*) FROM user WHERE uid IS NULL OR uid = 0")->fetchColumn();

    $alloc = uidGapAllocator($db);
    $ops   = [];
    $dupRows = 0;
    foreach ($dupGroups as $g) {
        $extra = (int)$g['c'] - 1;          // eine Zeile behält die uid
        $dupRows += $extra;
        for ($i = 0; $i < $extra; $i++) {
            $ops[] = ['type' => 'duplicate', 'old' => (int)$g['uid'], 'new' => $alloc()];
        }
    }
    for ($i = 0; $i < $missing; $i++) {
        $ops[] = ['type' => 'missing', 'old' => null, 'new' => $alloc()];
    }

    $out = [
        'dup_groups' => count($dupGroups),
        'dup_rows'   => $dupRows,
        'missing'    => $missing,
        'reassigned' => count($ops),
        'ops'        => $ops,
        'executed'   => false,
        'error'      => null,
    ];

    if (!$execute || !$ops) { return $out; }

    try {
        $db->beginTransaction();
        // Je eine physische Zeile abtragen. LIMIT 1 ist zwingend, weil weder id noch
        // die alte uid (bei Dubletten) eine einzelne Zeile eindeutig adressieren.
        $stmtDup  = $db->prepare("UPDATE user SET uid = :new WHERE uid = :old LIMIT 1");
        $stmtMiss = $db->prepare("UPDATE user SET uid = :new WHERE (uid IS NULL OR uid = 0) LIMIT 1");
        foreach ($ops as $op) {
            if ($op['type'] === 'duplicate') {
                $stmtDup->execute([':new' => $op['new'], ':old' => $op['old']]);
            } else {
                $stmtMiss->execute([':new' => $op['new']]);
            }
        }
        $db->commit();
        $out['executed'] = true;
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        $out['error'] = $e->getMessage();
    }
    return $out;
}

} // function_exists guard
