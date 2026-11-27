<?php
require_once dirname(__DIR__, 2) . '/config/bootstrap.php';
/******************************************************
 * Dubletten-Bereinigung in Tabelle `user`
 *
 * Regeln:
 *  - Dubletten werden über `email` erkannt (COUNT(*) > 1).
 *  - Löschkandidaten sind nur Datensätze mit password = 'oxQWRtaW'.
 *  - Wenn alle Datensätze zu einer Email dieses Standard-Passwort haben,
 *    bleibt der neueste Datensatz (nach timestamp/uid) erhalten.
 *  - Jede Löschung muss explizit bestätigt werden (JS-confirm).
 *  - Vor der Löschung wird je Datensatz ein Eintrag in `user_history` geschrieben.
 ******************************************************/

// === Konfiguration ======================================================
$DB_HOST = 'localhost';
$DB_NAME = 'DHSADAPTER_TEST';
$DB_USER = dhsRequiredEnv('DHS_MIGRATED_NEWCRONBASE_NAV_SYNC_NEU_CLEANUP_USER_DUPLICATES_PHP_75AE707D_DB_USER_1');
$DB_PASS = dhsRequiredEnv('DHS_MIGRATED_NEWCRONBASE_NAV_SYNC_NEU_CLEANUP_USER_DUPLICATES_PHP_75AE707D_DB_PASS_1');
$DB_CHARSET = 'utf8mb4';

$TABLE_USER = 'user';
$TABLE_USER_HISTORY = 'user_history';

$STANDARD_PASSWORD = dhsRequiredEnv('DHS_MIGRATED_NEWCRONBASE_NAV_SYNC_NEU_CLEANUP_USER_DUPLICATES_PHP_75AE707D_STANDARD_PASSWORD_1');

// =======================================================================

$dsn = "mysql:host=$DB_HOST;dbname=$DB_NAME;charset=$DB_CHARSET";
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
];

try {
    $pdo = new PDO($dsn, $DB_USER, $DB_PASS, $options);
} catch (PDOException $e) {
    die("Datenbankverbindung fehlgeschlagen: " . htmlspecialchars($e->getMessage()));
}

/**
 * Ermittelt für eine gegebene E-Mail,
 * welche UIDs gemäß der Regeln gelöscht werden sollen.
 */
function getDuplicateDecisionForEmail(PDO $pdo, string $email, string $tableUser, string $standardPassword): array
{
    $stmt = $pdo->prepare("
        SELECT *
        FROM {$tableUser}
        WHERE email = :email
        ORDER BY timestamp DESC, uid DESC
    ");
    $stmt->execute([':email' => $email]);
    $rows = $stmt->fetchAll();

    $stdPwRows = [];
    $nonStdPwRows = [];

    foreach ($rows as $row) {
        if ((string)$row['password'] === $standardPassword) {
            $stdPwRows[] = $row;
        } else {
            $nonStdPwRows[] = $row;
        }
    }

    $deleteRows = [];
    $keepRows   = [];

    if (count($rows) <= 1) {
        $keepRows = $rows;
    } else {
        if (count($stdPwRows) === 0) {
            // Keine Standard-Passwörter -> nichts löschen
            $keepRows = $rows;
        } elseif (count($nonStdPwRows) > 0) {
            // Gemischte Gruppe:
            //  - Standard-PW: löschen
            //  - andere: behalten
            $deleteRows = $stdPwRows;
            $keepRows   = $nonStdPwRows;
        } else {
            // ALLE haben Standard-Passwort:
            //  -> neuesten Datensatz behalten, Rest löschen
            $keepRows[] = $rows[0]; // dank ORDER BY timestamp DESC, uid DESC
            for ($i = 1; $i < count($rows); $i++) {
                $deleteRows[] = $rows[$i];
            }
        }
    }

    return [
        'email'       => $email,
        'rows'        => $rows,
        'delete_rows' => $deleteRows,
        'keep_rows'   => $keepRows,
    ];
}

/**
 * Findet alle E-Mails mit Dubletten (COUNT(*) > 1)
 */
function findDuplicateEmails(PDO $pdo, string $tableUser): array
{
    $sql = "
        SELECT email, COUNT(*) AS cnt
        FROM {$tableUser}
        WHERE email IS NOT NULL AND email <> ''
        GROUP BY email
        HAVING COUNT(*) > 1
        ORDER BY email
    ";
    $stmt = $pdo->query($sql);
    return $stmt->fetchAll();
}

// === Routing-Logik ======================================================

$action = $_GET['action'] ?? 'overview';

// -----------------------------------------------------------------------
// AJAX: alle Löschkandidaten für eine Email auf einmal löschen
// POST: action=bulk_delete, email=...
// -----------------------------------------------------------------------
if ($action === 'bulk_delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');

    $email = $_POST['email'] ?? '';
    $email = trim($email);

    if ($email === '') {
        echo json_encode([
            'status'  => 'error',
            'message' => 'Keine E-Mail angegeben.',
        ]);
        exit;
    }

    try {
        $decision = getDuplicateDecisionForEmail($pdo, $email, $TABLE_USER, $STANDARD_PASSWORD);
        $deleteRows = $decision['delete_rows'];

        if (empty($deleteRows)) {
            echo json_encode([
                'status'  => 'nothing_to_delete',
                'message' => 'Für diese E-Mail gibt es aktuell keine Löschkandidaten.',
                'email'   => $email,
            ]);
            exit;
        }

        $deletedUids = [];
        $keptUids    = [];

        foreach ($decision['keep_rows'] as $kr) {
            $keptUids[] = (int)$kr['uid'];
        }

        $pdo->beginTransaction();

        foreach ($deleteRows as $row) {
            $uid = (int)$row['uid'];
            $deletedUids[] = $uid;

            // 1) Eintrag in user_history
            // >>> HIER user_history-Spalten an Deine Struktur anpassen! <<<
            $detailsJson = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $sqlHistory = "
                INSERT INTO {$TABLE_USER_HISTORY} (email, action, activity, timestamp)
                VALUES (:email, :action, :details, NOW())
            ";
            $stmtHist = $pdo->prepare($sqlHistory);
            $stmtHist->execute([
                ':email' => $email,
                ':action'   => 'delete_duplicate_bulk',
                ':details'  => $detailsJson,
            ]);

            // 2) Löschen aus user
            $stmtDel = $pdo->prepare("DELETE FROM {$TABLE_USER} WHERE uid = :uid");
            $stmtDel->execute([':uid' => $uid]);
        }

        $pdo->commit();

        echo json_encode([
            'status'       => 'ok',
            'email'        => $email,
            'deleted_uids' => $deletedUids,
            'kept_uids'    => $keptUids,
            'message'      => 'Löschung erfolgreich durchgeführt.',
        ]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        echo json_encode([
            'status'  => 'error',
            'message' => 'Fehler: ' . $e->getMessage(),
        ]);
    }
    exit;
}

// -----------------------------------------------------------------------
// HTML: Übersicht aller Dubletten & Löschkandidaten
// -----------------------------------------------------------------------
if ($action === 'overview') {
    $duplicateEmails = findDuplicateEmails($pdo, $TABLE_USER);

    ?>
<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <title>Dubletten-Bereinigung</title>
    <style>
        body { font-family: sans-serif; font-size: 14px; }
        table { border-collapse: collapse; width: 100%; margin-bottom: 20px; }
        th, td { border: 1px solid #ccc; padding: 4px 6px; vertical-align: top; }
        th { background: #eee; }
        .danger { color: #c00; }
        .ok { color: #090; }
        .small { font-size: 12px; color: #555; }
        button.bulk-delete {
            padding: 3px 8px;
            font-size: 12px;
            cursor: pointer;
        }
        .deleted-row { background: #f9f9f9; }
    </style>
</head>
<body>
<h1>Dubletten-Bereinigung in <code><?php echo htmlspecialchars($TABLE_USER); ?></code></h1>

<p>
    Regel: Es werden nur Datensätze mit Standard-Passwort
    <code><?php echo htmlspecialchars($STANDARD_PASSWORD); ?></code> gelöscht.<br>
    Falls alle Datensätze einer E-Mail dieses Passwort haben, bleibt der neueste Datensatz erhalten.
</p>

<?php if (empty($duplicateEmails)): ?>
    <p><strong>Keine Dubletten gefunden.</strong></p>
<?php else: ?>

<table id="duplicates-table">
    <thead>
    <tr>
        <th>E-Mail</th>
        <th>Gesamtanzahl</th>
        <th class="danger">Löschkandidaten (UIDs)</th>
        <th>Behalten (UIDs)</th>
        <th>Aktion</th>
    </tr>
    </thead>
    <tbody>
    <?php foreach ($duplicateEmails as $dup):
        $email = $dup['email'];
        $cnt   = (int)$dup['cnt'];

        $decision   = getDuplicateDecisionForEmail($pdo, $email, $TABLE_USER, $STANDARD_PASSWORD);
        $deleteRows = $decision['delete_rows'];
        $keepRows   = $decision['keep_rows'];

        $deleteInfoLines = [];
        $deleteSummary   = []; // für JS-Dialog
        foreach ($deleteRows as $row) {
            $uid = (int)$row['uid'];
            $pw  = (string)($row['password'] ?? '');
            $ts  = (string)($row['timestamp'] ?? '');
            $deleteInfoLines[] = "UID {$uid} (pw={$pw}, ts={$ts})";
            $deleteSummary[] = [
                'uid'       => $uid,
                'password'  => $pw,
                'timestamp' => $ts,
            ];
        }

        $keepInfoLines = [];
        foreach ($keepRows as $row) {
            $uid = (int)$row['uid'];
            $pw  = (string)($row['password'] ?? '');
            $ts  = (string)($row['timestamp'] ?? '');
            $keepInfoLines[] = "UID {$uid} (pw={$pw}, ts={$ts})";
        }

        $deleteSummaryJson = htmlspecialchars(json_encode($deleteSummary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        ?>
        <tr data-email="<?php echo htmlspecialchars($email, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
            <td><?php echo htmlspecialchars($email); ?></td>
            <td style="text-align:right;"><?php echo $cnt; ?></td>
            <td class="danger delete-cell">
                <?php
                if (!empty($deleteInfoLines)) {
                    echo implode('<br>', array_map('htmlspecialchars', $deleteInfoLines));
                } else {
                    echo '<span class="ok">–</span>';
                }
                ?>
            </td>
            <td class="keep-cell">
                <?php
                if (!empty($keepInfoLines)) {
                    echo implode('<br>', array_map('htmlspecialchars', $keepInfoLines));
                } else {
                    echo '–';
                }
                ?>
            </td>
            <td>
                <?php if (!empty($deleteRows)): ?>
                    <button
                        type="button"
                        class="bulk-delete"
                        data-email="<?php echo htmlspecialchars($email, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>"
                        data-delete-summary="<?php echo $deleteSummaryJson; ?>"
                    >
                        Alle Löschkandidaten löschen
                    </button>
                    <div class="small status-msg"></div>
                <?php else: ?>
                    <span class="ok small">Nichts zu löschen</span>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>

<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const buttons = document.querySelectorAll('button.bulk-delete');

    buttons.forEach(function (btn) {
        btn.addEventListener('click', function () {
            const email = btn.dataset.email;
            const row   = btn.closest('tr');
            const statusMsg = row.querySelector('.status-msg');

            let summary = [];
            try {
                summary = JSON.parse(btn.dataset.deleteSummary || '[]');
            } catch (e) {
                alert('Fehler beim Parsen der Löschkandidaten.');
                return;
            }

            if (!summary.length) {
                alert('Es gibt keine Löschkandidaten für diese E-Mail.');
                return;
            }

            // Bestätigungstext bauen
            let msg = 'Folgende Datensätze (UIDs) werden gelöscht für E-Mail: ' + email + '\\n\\n';
            summary.forEach(function (item) {
                msg += 'UID ' + item.uid + ' (pw=' + item.password + ', ts=' + item.timestamp + ')\\n';
            });
            msg += '\\nMöchten Sie diese Löschung jetzt durchführen?';

            if (!confirm(msg)) {
                return;
            }

            // AJAX-Request (fetch)
            statusMsg.textContent = 'Lösche...';
            fetch('?action=bulk_delete', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
                },
                body: 'email=' + encodeURIComponent(email)
            })
            .then(function (response) {
                return response.json();
            })
            .then(function (data) {
                if (data.status === 'ok') {
                    const deleted = data.deleted_uids || [];
                    statusMsg.textContent = 'Gelöscht: UIDs ' + deleted.join(', ');
                    statusMsg.classList.remove('danger');
                    statusMsg.classList.add('ok');

                    // Tabelle visuell aktualisieren:
                    const deleteCell = row.querySelector('.delete-cell');
                    if (deleteCell) {
                        deleteCell.innerHTML = '<span class="ok">Alle Löschkandidaten gelöscht (' +
                            deleted.join(', ') + ')</span>';
                    }

                    row.classList.add('deleted-row');
                    // Button deaktivieren
                    btn.disabled = true;
                } else if (data.status === 'nothing_to_delete') {
                    statusMsg.textContent = data.message || 'Keine Löschkandidaten mehr.';
                    statusMsg.classList.add('ok');
                    btn.disabled = true;
                } else {
                    statusMsg.textContent = data.message || 'Unbekannter Fehler.';
                    statusMsg.classList.add('danger');
                }
            })
            .catch(function (err) {
                console.error(err);
                statusMsg.textContent = 'Fehler beim Löschen.';
                statusMsg.classList.add('danger');
            });
        });
    });
});
</script>

</body>
</html>
<?php
    exit;
}

die("Unbekannte Aktion.");
