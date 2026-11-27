<?php
declare(strict_types=1);
/** Shared membership exceptions and explicit administrative activation helpers. */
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

/** Membership-only override for the authenticated Java BC lookup endpoint. */
function adapterAccessMemberLookup(PDO $db, string $email, string $memberId, callable $lookup): array {
    if (adapterAccessAllowed($db, $email)) {
        return ['ok'=>true, 'found'=>true, 'allowed'=>true, 'status'=>'OK', 'source'=>'manual_allowlist'];
    }
    return $lookup($email, $memberId);
}

/** Profile for an already authorized exception: BC record first, otherwise user. */
function adapterAccessProfile(PDO $db, string $email, callable $lookup, callable $mapContact): array {
    $email=adapterAccessEmail($email);
    $profile=[];
    try {
        $result=$lookup($email, '');
        if (($result['ok']??false) && ($result['found']??false) && is_array($result['contact']??null)) {
            $profile=$mapContact($result['contact']);
        }
    } catch (Throwable $e) {
        error_log('Adapter exception profile: BC lookup unavailable');
    }
    if (!$profile) {
        // Never select passwords or access tokens; ambiguous accounts supply no profile.
        $q=$db->prepare('SELECT id,email,firstname,lastname,street,zipcode,city FROM user WHERE LOWER(TRIM(email)) = ? LIMIT 2');
        $q->execute([$email]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)===1) $profile=$rows[0];
    }
    $value=static function(string $key) use ($profile): ?string {
        $v=trim((string)($profile[$key]??''));
        return $v===''?null:$v;
    };
    return ['city'=>$value('city'),'email'=>$email,'address'=>$value('street'),
        'zipcode'=>$value('zipcode'),'status'=>'OK','firstname'=>$value('firstname'),
        'EMail'=>$email,'mitgliedsnummer'=>$value('id'),'lastname'=>$value('lastname'),'cnt'=>1];
}

/** Initialize only missing legacy passwords when an administrator enables access. */
function adapterAccessInitializePassword(PDO $db, string $email): int {
    $q=$db->prepare("UPDATE user SET password = ? WHERE LOWER(TRIM(email)) = ? AND (password IS NULL OR LENGTH(password) = 0)");
    $q->execute([defaultMemberCredential(), adapterAccessEmail($email)]);
    return $q->rowCount();
}

/** Explicit admin activation only; never called by public membership lookups. */
function adapterAccessEnsureUser(PDO $db, string $email, callable $profileLookup): bool {
    $email=adapterAccessEmail($email);
    if (!filter_var($email,FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Invalid email');
    $find=$db->prepare('SELECT uid FROM user WHERE LOWER(TRIM(email)) = ? LIMIT 2');
    $find->execute([$email]); $existing=$find->fetchAll(PDO::FETCH_COLUMN);
    if (count($existing)>1) throw new RuntimeException('Ambiguous user');
    if ($existing) { adapterAccessInitializePassword($db,$email); return false; }
    $profile=$profileLookup($email);
    $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    if ($mysql && (int)$db->query("SELECT GET_LOCK('adapter_access_create_user',10)")->fetchColumn()!==1) throw new RuntimeException('Creation busy');
    try {
        $find->execute([$email]);
        $existing=$find->fetchAll(PDO::FETCH_COLUMN);
        if (count($existing)>1) throw new RuntimeException('Ambiguous user');
        if ($existing) { adapterAccessInitializePassword($db,$email); return false; }
        $uid=(int)$db->query('SELECT COALESCE(MAX(uid),0)+1 FROM user')->fetchColumn();
        $id=$profile['mitgliedsnummer']??null;
        if (!$id || !ctype_digit((string)$id)) $id=(int)$db->query('SELECT COALESCE(MAX(id),0)+1 FROM user')->fetchColumn();
        $check=$db->prepare('SELECT uid FROM user WHERE id = ?'); $check->execute([$id]);
        if ($check->fetchColumn()!==false) throw new RuntimeException('Member number already assigned');
        $defaultCredential=defaultMemberCredential();
        $row=['uid'=>$uid,'id'=>$id,'email'=>$email,'userid'=>$email,'username'=>$email,
            'password'=>$defaultCredential,'access_token'=>$defaultCredential,'onetimetoken'=>$defaultCredential,
            'status'=>'ok','role'=>'user','source'=>'Manually created',
            'firstname'=>$profile['firstname']??null,'lastname'=>$profile['lastname']??null,
            'street'=>$profile['address']??null,'zipcode'=>$profile['zipcode']??null,'city'=>$profile['city']??null,
            'timestamp'=>date('Y-m-d H:i:s')];
        $q=$db->prepare('INSERT INTO user (`'.implode('`,`',array_keys($row)).'`) VALUES ('.implode(',',array_fill(0,count($row),'?')).')');
        $q->execute(array_values($row));
        return true;
    } finally {
        if ($mysql) $db->query("SELECT RELEASE_LOCK('adapter_access_create_user')");
    }
}
