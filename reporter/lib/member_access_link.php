<?php
declare(strict_types=1);

/** Commit before the external token mailer reads user.onetimetoken. */
function memberPrepareAccessLink(PDO $db, int $uid, int $id, callable $newToken): array {
    if ($uid <= 0 || $id <= 0) throw new InvalidArgumentException('UID und Mitglieds-ID müssen größer als 0 sein.');
    if ($db->inTransaction()) throw new LogicException('Tokenversand benötigt eine eigene Transaktion.');
    $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    if ($mysql) {
        $lockName = 'member-access:' . substr(hash('sha256', (string)$db->query('SELECT DATABASE()')->fetchColumn() . ':' . $uid), 0, 48);
        $lock = $db->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([$lockName]);
        if ((int)$lock->fetchColumn() !== 1) throw new RuntimeException('Für dieses Mitglied läuft bereits ein Tokenversand. Bitte warten.');
        // Keep the lock through the HTTP send, including handlers that exit with JSON.
        register_shutdown_function(static function() use ($db, $lockName): void {
            try {
                $release = $db->prepare('SELECT RELEASE_LOCK(?)');
                $release->execute([$lockName]);
            } catch (Throwable $error) {
                error_log('Access-link lock release failed: ' . get_class($error));
            }
        });
    }
    $db->beginTransaction();
    try {
        $query = $db->prepare('SELECT uid, id, email, status, onetimetoken FROM user WHERE uid = ?' . ($mysql ? ' FOR UPDATE' : ''));
        $query->execute([$uid]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 1) throw new RuntimeException('Mitglied nicht gefunden oder UID nicht eindeutig.');
        $member = $rows[0];
        if ((string)$member['id'] !== (string)$id) throw new RuntimeException('Die Mitglieds-ID wurde geändert. Bitte die Detailseite neu laden.');
        if (!filter_var(trim((string)$member['email']), FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Für dieses Mitglied ist keine gültige E-Mail-Adresse hinterlegt.');
        $token = $newToken();
        if (!is_string($token) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $token)
            || hash_equals((string)($member['onetimetoken'] ?? ''), $token)) {
            throw new RuntimeException('Es konnte kein neues gültiges Einmal-Token erzeugt werden.');
        }
        $update = $db->prepare('UPDATE user SET onetimetoken = ? WHERE uid = ?');
        $update->execute([$token, $uid]);
        if ($update->rowCount() !== 1) throw new RuntimeException('Das neue Einmal-Token wurde nicht eindeutig gespeichert.');
        $verify = $db->prepare('SELECT onetimetoken FROM user WHERE uid = ?');
        $verify->execute([$uid]);
        if ($verify->fetchColumn() !== $token) throw new RuntimeException('Das gespeicherte Einmal-Token stimmt nicht mit dem neuen Token überein.');
        $db->commit();
        unset($member['onetimetoken']);
        $member['access_link_token_hash'] = hash('sha256', $token);
        return $member;
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }

}

function memberVerifyAccessLinkToken(PDO $db, int $uid, string $expectedHash): string {
    $query = $db->prepare('SELECT onetimetoken FROM user WHERE uid = ?');
    $query->execute([$uid]);
    $tokens = $query->fetchAll(PDO::FETCH_COLUMN);
    if (count($tokens) !== 1 || !is_string($tokens[0]) || !hash_equals($expectedHash, hash('sha256', $tokens[0]))) {
        throw new RuntimeException('Das vor dem Versand gespeicherte Einmal-Token wurde zwischenzeitlich verändert. Der Versanddienst oder ein anderer Prozess überschreibt möglicherweise den Wert. Versand und Datenbankzuordnung prüfen; nicht erneut senden.');
    }
    return $tokens[0];
}
