<?php
declare(strict_types=1);
/** Shared membership exception; never grants a password or creates a user. */
function adapterAccessEmail(string $email): string { return strtolower(trim($email)); }
function adapterAccessAllowed(PDO $db, string $email): bool {
    $email=adapterAccessEmail($email);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return false;
    try {
        $q=$db->prepare('SELECT enabled FROM adapter_access_allowlist WHERE email = ?');
        $q->execute([$email]);
        return (int)$q->fetchColumn() === 1;
    } catch (PDOException $e) {
        // Before migration, continue normal membership checks, never grant access.
        if ($e->getCode()==='42S02' || ($e->getCode()==='HY000' && str_contains($e->getMessage(),'no such table'))) return false;
        throw $e;
    }
}
