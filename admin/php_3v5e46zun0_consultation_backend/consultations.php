<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';

$stmt = db()->query("
    SELECT
        c.id,
        c.userid,
        c.created_at,
        u.email AS user_email,
        u.firstname AS user_firstname,
        u.lastname AS user_lastname
    FROM consultation c
    LEFT JOIN `user` u
        ON u.id = c.userid
    ORDER BY c.created_at DESC, c.id DESC
    LIMIT 100
");

$rows = $stmt->fetchAll();
?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<title>Consultations</title>
<style>
body { font-family: system-ui; margin: 24px; }
table { width: 100%; border-collapse: collapse; }
th, td { padding: 10px; border-bottom: 1px solid #ddd; vertical-align: top; }
a.btn { padding: 6px 10px; border: 1px solid #aaa; border-radius: 6px; text-decoration: none; }
.muted { color: #777; font-size: 0.9em; }
</style>
</head>
<body>

<h1>Sprechstundenanfragen</h1>

<table>
<thead>
<tr>
    <th>ID</th>
    <th>User</th>
    <th>E-Mail</th>
    <th>Timestamp</th>
    <th>Aktion</th>
</tr>
</thead>
<tbody>
<?php foreach ($rows as $r): ?>
<tr>
    <td><?= (int)$r['id'] ?></td>

    <td>
        <?= htmlspecialchars((string)$r['userid']) ?>
        <?php
            $name = trim((string)($r['user_firstname'] ?? '') . ' ' . (string)($r['user_lastname'] ?? ''));
            if ($name !== '') {
                echo '<div class="muted">' . htmlspecialchars($name) . '</div>';
            } else {
                echo '<div class="muted">—</div>';
            }
        ?>
    </td>

    <td>
        <?php if (!empty($r['user_email'])): ?>
            <?= htmlspecialchars((string)$r['user_email']) ?>
        <?php else: ?>
            <span class="muted">—</span>
        <?php endif; ?>
    </td>

    <td><?= htmlspecialchars((string)$r['created_at']) ?></td>

    <td>
        <a class="btn" href="consultation_detail.php?id=<?= (int)$r['id'] ?>">Details</a>
    </td>
</tr>
<?php endforeach; ?>
</tbody>
</table>

</body>
</html>
