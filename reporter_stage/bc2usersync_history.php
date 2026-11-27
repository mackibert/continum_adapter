<?php
declare(strict_types=1);

/**
 * BC2UserSync — persistente Lauf-Historie.
 *   bc2usersync_run  : ein Datensatz je Lauf (Modus, Auslöser, Zähler, Dauer)
 *   bc2usersync_item : ein Datensatz je verarbeitetem BC-Member und Lauf
 *                      (Aktion, geänderte Felder mit alt/neu, Fehler)
 * Schreibfehler der Historie dürfen die Migration nie abbrechen (alles try/catch).
 */

function b2uHistEnsureSchema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $db->exec("CREATE TABLE IF NOT EXISTS bc2usersync_run (
        id                INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        mode              VARCHAR(10)  NOT NULL,
        trigger_src       VARCHAR(10)  NOT NULL DEFAULT 'web',
        started_by        VARCHAR(64)  NULL,
        status            VARCHAR(12)  NOT NULL DEFAULT 'running',
        started_at        DATETIME     NOT NULL,
        finished_at       DATETIME     NULL,
        duration          INT          NOT NULL DEFAULT 0,
        total_bc          INT          NOT NULL DEFAULT 0,
        fetched           INT          NOT NULL DEFAULT 0,
        inserted          INT          NOT NULL DEFAULT 0,
        updated           INT          NOT NULL DEFAULT 0,
        unchanged         INT          NOT NULL DEFAULT 0,
        skipped_nonmember INT          NOT NULL DEFAULT 0,
        errors            INT          NOT NULL DEFAULT 0,
        pw_fixed          INT          NULL,
        report            VARCHAR(255) NULL,
        KEY idx_b2u_run_started (started_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS bc2usersync_item (
        id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        run_id       INT UNSIGNED    NOT NULL,
        item_key     VARCHAR(191)    NOT NULL,
        bc_no        VARCHAR(32)     NULL,
        email        VARCHAR(191)    NULL,
        uid          INT             NULL,
        action       VARCHAR(16)     NOT NULL,
        fields       VARCHAR(255)    NULL,
        changes_json TEXT            NULL,
        error        TEXT            NULL,
        created_at   DATETIME        NOT NULL,
        UNIQUE KEY uq_b2u_item_run_key (run_id, item_key),
        KEY idx_b2u_item_run_action (run_id, action),
        KEY idx_b2u_item_bcno (bc_no),
        KEY idx_b2u_item_email (email),
        KEY idx_b2u_item_uid (uid)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $done = true;
}

/** Legt einen neuen Lauf an und entfernt Läufe außerhalb der Aufbewahrungsfrist. Liefert die Run-ID oder null. */
function b2uHistStartRun(PDO $db, string $mode, string $trigger, int $totalBc, ?string $by): ?int
{
    try {
        b2uHistEnsureSchema($db);
        $st = $db->prepare("INSERT INTO bc2usersync_run (mode, trigger_src, started_by, status, started_at, total_bc)
                            VALUES (:m, :t, :b, 'running', NOW(), :tot)");
        $st->execute([':m' => $mode, ':t' => $trigger, ':b' => $by !== null ? mb_substr($by, 0, 64) : null, ':tot' => $totalBc]);
        $id = (int)$db->lastInsertId();
        b2uHistPurge($db);
        return $id > 0 ? $id : null;
    } catch (Throwable) {
        return null;
    }
}

function b2uHistPurge(PDO $db): void
{
    $days = (int)env('B2U_HISTORY_DAYS', '365');
    if ($days <= 0) return;
    try {
        $old = $db->prepare("SELECT id FROM bc2usersync_run WHERE started_at < (NOW() - INTERVAL :d DAY)");
        $old->bindValue(':d', $days, PDO::PARAM_INT);
        $old->execute();
        foreach ($old->fetchAll(PDO::FETCH_COLUMN) as $rid) {
            $db->prepare("DELETE FROM bc2usersync_item WHERE run_id = :r")->execute([':r' => (int)$rid]);
            $db->prepare("DELETE FROM bc2usersync_run WHERE id = :r")->execute([':r' => (int)$rid]);
        }
    } catch (Throwable) {}
}

/** Speichert die Datensätze einer Seite. INSERT IGNORE: bei Step-Wiederholung gewinnt der erste Eintrag. */
function b2uHistRecordPage(PDO $db, ?int $runId, array $details, array $errors): void
{
    if ($runId === null) return;
    $rows = [];
    foreach ($details as $d) {
        $rows[] = [
            'bc_no'   => $d['bc_no'] ?? null,
            'email'   => $d['email'] ?? null,
            'uid'     => isset($d['uid']) ? (int)$d['uid'] : null,
            'action'  => (string)($d['action'] ?? '?'),
            'fields'  => !empty($d['fields']) ? implode(',', $d['fields']) : (!empty($d['changes']) ? implode(',', array_keys($d['changes'])) : null),
            'changes' => !empty($d['changes']) ? json_encode($d['changes'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : null,
            'error'   => null,
        ];
    }
    foreach ($errors as $e) {
        $rows[] = [
            'bc_no' => $e['bc_no'] ?? null, 'email' => $e['email'] ?? null, 'uid' => null,
            'action' => 'error', 'fields' => null, 'changes' => null, 'error' => (string)($e['error'] ?? ''),
        ];
    }
    if (!$rows) return;

    try {
        foreach (array_chunk($rows, 250) as $chunk) {
            $ph = []; $params = [];
            foreach ($chunk as $i => $r) {
                $key = (string)($r['bc_no'] ?? '') !== '' ? 'no:' . $r['bc_no'] : 'mail:' . strtolower((string)($r['email'] ?? '?'));
                $ph[] = "(:run$i, :key$i, :no$i, :em$i, :uid$i, :act$i, :fl$i, :ch$i, :er$i, NOW())";
                $params += [
                    ":run$i" => $runId, ":key$i" => mb_substr($key, 0, 191),
                    ":no$i" => $r['bc_no'] !== null ? mb_substr((string)$r['bc_no'], 0, 32) : null,
                    ":em$i" => $r['email'] !== null ? mb_substr((string)$r['email'], 0, 191) : null,
                    ":uid$i" => $r['uid'], ":act$i" => mb_substr($r['action'], 0, 16),
                    ":fl$i" => $r['fields'] !== null ? mb_substr($r['fields'], 0, 255) : null,
                    ":ch$i" => $r['changes'], ":er$i" => $r['error'],
                ];
            }
            $db->prepare("INSERT IGNORE INTO bc2usersync_item
                (run_id, item_key, bc_no, email, uid, action, fields, changes_json, error, created_at)
                VALUES " . implode(',', $ph))->execute($params);
        }
    } catch (Throwable) {}
}

function b2uHistUpdateRun(PDO $db, ?int $runId, array $t, string $status = 'running'): void
{
    if ($runId === null) return;
    try {
        $db->prepare("UPDATE bc2usersync_run SET status = :s, duration = :d, fetched = :f, inserted = :i, updated = :u,
                        unchanged = :un, skipped_nonmember = :sk, errors = :e, pw_fixed = :pw, report = :rep,
                        finished_at = IF(:s2 = 'running', NULL, NOW())
                      WHERE id = :id")
            ->execute([
                ':s' => $status, ':s2' => $status, ':d' => (int)($t['duration'] ?? 0), ':f' => (int)($t['fetched'] ?? 0),
                ':i' => (int)($t['inserted'] ?? 0), ':u' => (int)($t['updated'] ?? 0), ':un' => (int)($t['unchanged'] ?? 0),
                ':sk' => (int)($t['skipped_nonmember'] ?? 0), ':e' => is_array($t['errors'] ?? null) ? count($t['errors']) : (int)($t['errors'] ?? 0),
                ':pw' => isset($t['pw_fixed']) ? (int)$t['pw_fixed'] : null, ':rep' => $t['report'] ?? null, ':id' => $runId,
            ]);
    } catch (Throwable) {}
}

// ── Abfragen für die UI ──────────────────────────────────────────────────────

function b2uHistRuns(PDO $db, int $limit = 30): array
{
    b2uHistEnsureSchema($db);
    $st = $db->prepare("SELECT * FROM bc2usersync_run ORDER BY id DESC LIMIT :l");
    $st->bindValue(':l', $limit, PDO::PARAM_INT);
    $st->execute();
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function b2uHistRun(PDO $db, int $runId): ?array
{
    b2uHistEnsureSchema($db);
    $st = $db->prepare("SELECT * FROM bc2usersync_run WHERE id = :id");
    $st->execute([':id' => $runId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Einträge eines Laufs, optional nach Aktion und Suchbegriff gefiltert. */
function b2uHistRunItems(PDO $db, int $runId, string $action, string $q, int $page, int $perPage = 100): array
{
    $where = 'run_id = :run';
    $p = [':run' => $runId];
    if ($action !== '') { $where .= ' AND action = :act'; $p[':act'] = $action; }
    if ($q !== '') { [$qw, $qp] = b2uHistSearchWhere($q); $where .= " AND ($qw)"; $p += $qp; }

    $c = $db->prepare("SELECT COUNT(*) FROM bc2usersync_item WHERE $where");
    $c->execute($p);
    $total = (int)$c->fetchColumn();

    $st = $db->prepare("SELECT * FROM bc2usersync_item WHERE $where ORDER BY id LIMIT :lim OFFSET :off");
    foreach ($p as $k => $v) $st->bindValue($k, $v);
    $st->bindValue(':lim', $perPage, PDO::PARAM_INT);
    $st->bindValue(':off', max(0, ($page - 1) * $perPage), PDO::PARAM_INT);
    $st->execute();
    return ['total' => $total, 'rows' => $st->fetchAll(PDO::FETCH_ASSOC)];
}

/** Suchbedingung: exakte Mitgliedsnummer/UID oder E-Mail (Präfix, indexfähig). */
function b2uHistSearchWhere(string $q): array
{
    $q = trim($q);
    $conds = ['bc_no = :q_no', 'email LIKE :q_mail'];
    $p = [':q_no' => $q, ':q_mail' => addcslashes($q, '%_\\') . '%'];
    if (ctype_digit($q)) { $conds[] = 'uid = :q_uid'; $p[':q_uid'] = (int)$q; }
    return [implode(' OR ', $conds), $p];
}

/** Treffer über alle Läufe (neueste zuerst). */
function b2uHistSearch(PDO $db, string $q, int $limit = 300): array
{
    b2uHistEnsureSchema($db);
    [$w, $p] = b2uHistSearchWhere($q);
    $st = $db->prepare("SELECT i.*, r.mode, r.trigger_src, r.started_at, r.status AS run_status
                        FROM bc2usersync_item i JOIN bc2usersync_run r ON r.id = i.run_id
                        WHERE $w ORDER BY i.run_id DESC, i.id LIMIT :lim");
    foreach ($p as $k => $v) $st->bindValue($k, $v);
    $st->bindValue(':lim', $limit, PDO::PARAM_INT);
    $st->execute();
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Gesamte Migrations-Historie eines Mitglieds (über BC-Nummer und/oder E-Mail). */
function b2uHistMember(PDO $db, string $bcNo, string $email): array
{
    b2uHistEnsureSchema($db);
    $conds = []; $p = [];
    if ($bcNo !== '')  { $conds[] = 'i.bc_no = :no'; $p[':no'] = $bcNo; }
    if ($email !== '') { $conds[] = 'i.email = :em'; $p[':em'] = $email; }
    if (!$conds) return [];
    $st = $db->prepare("SELECT i.*, r.mode, r.trigger_src, r.started_at, r.started_by, r.status AS run_status
                        FROM bc2usersync_item i JOIN bc2usersync_run r ON r.id = i.run_id
                        WHERE " . implode(' OR ', $conds) . " ORDER BY i.run_id DESC, i.id");
    $st->execute($p);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
