<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }
function canDelete(): bool { return true; }
function e($value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function csrfToken(): string { return 'fixture-token'; }
?>
<!doctype html><html lang="de"><meta charset="utf-8"><title>Member merge selection fixture</title>
<style>
.d-none {display:none!important} .dropdown-menu {display:none;background:white;border:1px solid #aaa;padding:8px}
.dropdown-menu.show {display:block}.dropdown-item {display:block}.table-primary {background:#cff}.table-warning {background:#ffc}
td {padding:12px}
</style>
<table><tbody>
<?php foreach ([['11','500'], ['22','500'], ['33','501'], ['44','0']] as [$uid, $id]): ?>
<tr data-merge-uid="<?= e($uid) ?>" data-merge-id="<?= e($id) ?>" data-merge-label="UID <?= e($uid) ?> / ID <?= e($id) ?>">
    <td>UID <?= e($uid) ?></td><td>ID <?= e($id) ?></td><td><span data-merge-marker></span></td>
    <td><button type="button" data-merge-trigger>Merge <?= e($uid) ?></button></td>
</tr>
<?php endforeach; ?>
</tbody></table>
<?php require __DIR__ . '/../../lib/member_merge_search_view.php'; ?>
</html>
