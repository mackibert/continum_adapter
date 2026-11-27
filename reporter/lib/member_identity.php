<?php
declare(strict_types=1);

/** A member number identifies the account; email may change, but may not claim another account. */
function memberIdentityFind(PDO $db, ?string $number, ?string $email): array|false
{
    $number=trim((string)$number); $email=mb_strtolower(trim((string)$email));
    if ($number==='0') $number='';
    if ($number==='' && $email==='') throw new RuntimeException('Mitgliedsnummer und E-Mail fehlen.');
    $byNumber=[]; $byEmail=[];
    if ($number!=='') {
        $q=$db->prepare('SELECT * FROM user WHERE id=?'); $q->execute([$number]); $byNumber=$q->fetchAll(PDO::FETCH_ASSOC);
    }
    if (count($byNumber)>1) throw new RuntimeException('Identitätskonflikt: mehrere UIDs zur Mitgliedsnummer. Keine automatische Änderung.');
    // Shared family/practice email addresses do not override a known member number.
    if ($byNumber) {
        $member=$byNumber[0];
        if ((int)$member['uid']<=0) throw new RuntimeException('Identitätskonflikt: Mitglied ohne gültige UID. Manuelle Zuordnung erforderlich.');
        $q=$db->prepare('SELECT COUNT(*) FROM user WHERE uid=?'); $q->execute([$member['uid']]);
        if ((int)$q->fetchColumn()!==1) throw new RuntimeException('Identitätskonflikt: UID mehrfach vergeben.');
        return $member;
    }
    if ($email!=='') {
        $q=$db->prepare('SELECT * FROM user WHERE LOWER(TRIM(email))=?'); $q->execute([$email]); $byEmail=$q->fetchAll(PDO::FETCH_ASSOC);
    }
    if ($number!=='' && $byEmail) {
        // Never take over an unnumbered account merely because its email matches.
        foreach ($byEmail as $mail) {
            if ((int)$mail['uid']<=0 || in_array(trim((string)($mail['id']??'')),['','0'],true)) {
                throw new RuntimeException('Identitätskonflikt: E-Mail mit ungeklärter Mitgliedsnummer oder UID. Manuell zuordnen.');
            }
        }
        // Different, authoritative BC member numbers may share an email address.
        return false;
    }
    if (count($byEmail)>1) throw new RuntimeException('Identitätskonflikt: E-Mail ist ohne Mitgliedsnummer nicht eindeutig.');
    if ($byEmail) throw new RuntimeException('Identitätskonflikt: Für eine sichere Änderung fehlt die Mitgliedsnummer.');
    if ($number==='') throw new RuntimeException('Mitgliedsnummer fehlt. Keine automatische Anlage.');
    return false;
}

/** Serialize both BC writers through lookup and write. Other writers require DB unique indexes. */
function memberIdentityLock(PDO $db): ?string
{
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql') return null;
    $name='member-identity:'.substr(hash('sha256',(string)$db->query('SELECT DATABASE()')->fetchColumn()),0,40);
    $q=$db->prepare('SELECT GET_LOCK(?,5)');$q->execute([$name]);
    if ((int)$q->fetchColumn()!==1) throw new RuntimeException('Mitgliedsabgleich läuft bereits. Bitte erneut versuchen.');
    return $name;
}
function memberIdentityUnlock(PDO $db, ?string $name): void
{
    if ($name!==null) $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
}
