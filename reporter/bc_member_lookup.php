<?php
/**
 * Wiederverwendbare LIVE-Mitglieds-Nachschlage gegen die Business-Central-Contacts.
 *
 * Zweck: EINE gemeinsame Quelle für alle Module, die ein Mitglied per E-Mail oder
 * Mitgliedsnummer (BC-Contact-Nummer 'no') suchen und BC als *erste Quelle* nutzen
 * sollen (index.php, manuelle_bestellung.php, history.php, der member_lookup-Endpunkt
 * in bc_contacts.php …).
 *
 * Diese Datei enthält NUR Funktionsdefinitionen (kein Top-Level-Request-Handling),
 * ist also gefahrlos per require_once einbindbar. Eigener Präfix bcml* verhindert
 * Kollisionen mit den bc*-Funktionen in bc_contacts.php / index.php.
 *
 * bcmlLookup() wirft NIE — bei fehlender Konfiguration, Timeout oder API-Fehler
 * kommt ['ok'=>false,'error'=>…] zurück, sodass der lokale Fallback der Aufrufer
 * niemals blockiert wird.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/member_identity.php';

const BCML_READ_BASE_DEFAULT =
    'https://api.businesscentral.dynamics.com/v2.0/DHS_PRD/api/gob/dhs/v1.0'
    . '/companies(3eb770b0-2d60-f111-ab09-70a8a511e376)';

/** .env-Datei simpel parsen (Fallback-Quelle für OAuth-Keys). */
function bcmlLoadEnvFile(string $path): array
{
    if (!is_readable($path)) return [];
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) return [];
    $out = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || strpos($line, '=') === false) continue;
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k); $v = trim($v);
        if ((str_starts_with($v, '"') && str_ends_with($v, '"')) ||
            (str_starts_with($v, "'") && str_ends_with($v, "'"))) {
            $v = substr($v, 1, -1);
        }
        $out[$k] = $v;
    }
    return $out;
}

/** OAuth-/Basis-Werte aus der Backend-.env, sonst aus der Order-Sync-.env. */
function bcmlResolveAuth(): array
{
    $keys = ['OAUTH_TENANT_ID', 'OAUTH_CLIENT_ID', 'OAUTH_CLIENT_SECRET', 'OAUTH_SCOPE', 'BC_READ_BASE'];
    $vals = [];
    foreach ($keys as $k) $vals[$k] = env($k);

    $complete = static fn(array $v): bool =>
        $v['OAUTH_TENANT_ID'] !== '' && $v['OAUTH_CLIENT_ID'] !== '' && $v['OAUTH_CLIENT_SECRET'] !== '';

    if (!$complete($vals)) {
        $candidates = [];
        if (($ov = env('BC_ENV_PATH')) !== '')       $candidates[] = $ov;
        if (($sy = env('ORDER_SYNC_SCRIPT')) !== '')  $candidates[] = dirname($sy) . '/.env';
        foreach ($candidates as $path) {
            if (!is_readable($path)) continue;
            $fb = bcmlLoadEnvFile($path);
            foreach ($keys as $k) if ($vals[$k] === '' && !empty($fb[$k])) $vals[$k] = $fb[$k];
            if ($complete($vals)) break;
        }
    }
    return $vals;
}

/**
 * Konfiguration für einen Lookup. $opts['timeout'] begrenzt die HTTP-Antwortzeit
 * (Default niedrig, damit interaktive Suchen nicht hängen).
 */
function bcmlConfig(array $opts = []): array
{
    $vals = bcmlResolveAuth();
    $missing = [];
    foreach (['OAUTH_TENANT_ID', 'OAUTH_CLIENT_ID', 'OAUTH_CLIENT_SECRET'] as $k) {
        if ($vals[$k] === '') $missing[] = $k;
    }
    if ($missing) throw new RuntimeException('BC-OAuth unvollständig (' . implode(', ', $missing) . ').');

    return [
        'oauth' => [
            'tenant_id'     => $vals['OAUTH_TENANT_ID'],
            'client_id'     => $vals['OAUTH_CLIENT_ID'],
            'client_secret' => $vals['OAUTH_CLIENT_SECRET'],
            'scope'         => $vals['OAUTH_SCOPE'] !== '' ? $vals['OAUTH_SCOPE'] : 'https://api.businesscentral.dynamics.com/.default',
        ],
        'read_base' => $vals['BC_READ_BASE'] !== '' ? $vals['BC_READ_BASE'] : BCML_READ_BASE_DEFAULT,
        'timeouts'  => [
            'connect' => max(2, (int)($opts['connect_timeout'] ?? env('HTTP_CONNECT_TIMEOUT', '5'))),
            'request' => max(3, (int)($opts['timeout'] ?? env('BC_LOOKUP_TIMEOUT', '8'))),
        ],
    ];
}

/** OAuth-Token holen (pro Request gecacht, damit mehrere Lookups nicht mehrfach auth'en). */
function bcmlToken(array $config): string
{
    static $cache = [];
    $ck = md5($config['oauth']['tenant_id'] . '|' . $config['oauth']['client_id'] . '|' . $config['oauth']['scope']);
    if (isset($cache[$ck])) return $cache[$ck];

    $url = 'https://login.microsoftonline.com/' . $config['oauth']['tenant_id'] . '/oauth2/v2.0/token';
    $ch  = curl_init($url);
    if ($ch === false) throw new RuntimeException('curl_init (Token) fehlgeschlagen.');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'grant_type'    => 'client_credentials',
            'client_id'     => $config['oauth']['client_id'],
            'client_secret' => $config['oauth']['client_secret'],
            'scope'         => $config['oauth']['scope'],
        ]),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_CONNECTTIMEOUT => $config['timeouts']['connect'],
        CURLOPT_TIMEOUT        => $config['timeouts']['request'],
    ]);
    $resp = curl_exec($ch);
    if ($resp === false) { $e = curl_error($ch); curl_close($ch); throw new RuntimeException("Token-Request: {$e}"); }
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code >= 400) throw new RuntimeException("Token-Request HTTP {$code}.");
    $data = json_decode((string)$resp, true);
    if (!is_array($data) || empty($data['access_token'])) throw new RuntimeException('Kein Access Token.');
    return $cache[$ck] = (string)$data['access_token'];
}

/** Einzelne GET-Seite der BC-API lesen und value[] zurückgeben. */
function bcmlHttpGetValue(string $url, string $token, array $timeouts): array
{
    $j = bcmlHttpJson($url, $token, $timeouts);
    return isset($j['value']) && is_array($j['value']) ? $j['value'] : [];
}

/** GET gegen die BC-API, dekodiertes JSON zurückgeben (wirft bei HTTP/cURL-Fehler). */
function bcmlHttpJson(string $url, string $token, array $timeouts, array $extraHeaders = []): array
{
    $ch = curl_init($url);
    if ($ch === false) throw new RuntimeException('curl_init fehlgeschlagen.');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPGET        => true,
        CURLOPT_HTTPHEADER     => array_merge(['Accept: application/json', 'Authorization: Bearer ' . $token], $extraHeaders),
        CURLOPT_CONNECTTIMEOUT => $timeouts['connect'],
        CURLOPT_TIMEOUT        => $timeouts['request'],
        // BC liefert JSON unkomprimiert; gzip spart bei Massenabrufen ~Faktor 5-8.
        CURLOPT_ENCODING       => 'gzip',
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($body === false) throw new RuntimeException("cURL: {$err}");
    if ($code >= 400)    throw new RuntimeException("HTTP {$code}: " . substr((string)$body, 0, 300));
    $data = json_decode((string)$body, true);
    return is_array($data) ? $data : [];
}

/**
 * Alle Seiten einer BC-Entity zu einem $filter einsammeln (folgt @odata.nextLink).
 * Begrenzt durch max_records / Seitenanzahl, damit nichts unkontrolliert läuft.
 */
function bcmlFetchAll(string $entityUrl, string $filter, string $token, array $timeouts, array $opts = []): array
{
    $max    = max(1, (int)($opts['max_records'] ?? 5000));
    $prefer = ['Prefer: odata.maxpagesize=' . max(50, (int)($opts['page_size'] ?? 500))];
    $url    = $entityUrl . ($filter !== '' ? '?' . http_build_query(['$filter' => $filter]) : '');
    $all    = [];
    $pages  = 0;
    while ($url !== null && $pages < 200 && count($all) < $max) {
        $j = bcmlHttpJson($url, $token, $timeouts, $prefer);
        foreach (($j['value'] ?? []) as $r) $all[] = is_array($r) ? bcmlStripOData($r) : $r;
        $url = $j['@odata.nextLink'] ?? null;
        $pages++;
    }
    return $all;
}

/**
 * Wie bcmlFetchAll, aber OHNE Akkumulation: ruft $onPage($rows) je Seite auf und
 * verwirft die Seite danach. Fuer Voll-Abrufe (zehntausende Datensaetze), bei denen
 * ein Gesamt-Array den Speicher sprengen wuerde. Optional `select` = OData $select.
 * @return int Anzahl verarbeiteter Datensaetze.
 */
function bcmlFetchAllPaged(string $entityUrl, string $filter, string $token, array $timeouts, array $opts, callable $onPage): int
{
    $max    = max(1, (int)($opts['max_records'] ?? 200000));
    $prefer = ['Prefer: odata.maxpagesize=' . max(50, (int)($opts['page_size'] ?? 5000))];
    $params = [];
    if ($filter !== '')           $params['$filter'] = $filter;
    if (!empty($opts['select']))  $params['$select'] = $opts['select'];
    $url    = $entityUrl . ($params ? '?' . http_build_query($params) : '');
    $seen   = 0;
    $pages  = 0;
    while ($url !== null && $pages < 1000 && $seen < $max) {
        $j    = bcmlHttpJson($url, $token, $timeouts, $prefer);
        $rows = $j['value'] ?? [];
        if ($rows) { $onPage($rows); $seen += count($rows); }
        $url  = $j['@odata.nextLink'] ?? null;
        $pages++;
        unset($j, $rows);
    }
    return $seen;
}

/**
 * Liefert alle BC-Contacts, die seit $since geändert wurden. $since darf ein
 * Datum ('Y-m-d') oder Datum+Zeit sein (lokale Zeit). Bevorzugt das
 * DateTimeOffset-Feld systemModifiedAt (stundengenau); ist es auf der
 * Contacts-Seite nicht vorhanden (HTTP 400), Fallback auf lastDateModified
 * (datumsgenau). Wirft NIE — Rückgabe mit ok/field/records/error.
 */
function bcmlContactsSince(string $since, array $opts = []): array
{
    $ts = strtotime($since);
    if ($ts === false) $ts = time() - 48 * 3600;
    $iso  = gmdate('Y-m-d\TH:i:s\Z', $ts);   // UTC für systemModifiedAt
    $date = date('Y-m-d', $ts);              // lokales Datum für lastDateModified

    $out = ['ok' => false, 'field' => null, 'records' => [], 'count' => 0,
            'since_ts' => $ts, 'since_iso' => $iso, 'since_date' => $date, 'precise' => false];

    try {
        $config = bcmlConfig($opts + ['timeout' => (int)env('BC_LIST_TIMEOUT', '25')]);
        $token  = bcmlToken($config);
        $base   = rtrim($config['read_base'], '/');
    } catch (Throwable $e) {
        $out['error'] = $e->getMessage();
        return $out;
    }

    $attempts = [
        ['field' => 'systemModifiedAt', 'filter' => "systemModifiedAt ge {$iso}",  'precise' => true],
        ['field' => 'lastDateModified', 'filter' => "lastDateModified ge {$date}", 'precise' => false],
    ];
    $lastErr = '';
    foreach ($attempts as $a) {
        try {
            $records = bcmlFetchAll($base . '/contacts', $a['filter'], $token, $config['timeouts'], $opts);
            $out['ok']      = true;
            $out['field']   = $a['field'];
            $out['precise'] = $a['precise'];
            $out['records'] = $records;
            $out['count']   = count($records);
            return $out;
        } catch (Throwable $e) {
            $lastErr = $e->getMessage();   // nächsten Versuch probieren
        }
    }
    $out['error'] = $lastErr;
    return $out;
}


/** Mitglieds-Flag-Konfiguration (Feldname + Truthy-Werte) aus data/bc_member_config.json. */
function bcmlMemberConfig(): array
{
    $def = ['field' => 'gobMember', 'truthy' => ['1', 'true', 'yes', 'ja', 'y']];
    $f   = __DIR__ . '/data/bc_member_config.json';
    if (is_readable($f)) {
        $j = json_decode((string)@file_get_contents($f), true);
        if (is_array($j)) {
            if (!empty($j['field']))  $def['field']  = (string)$j['field'];
            if (!empty($j['truthy']) && is_array($j['truthy'])) $def['truthy'] = $j['truthy'];
        }
    }
    if (env('BC_MEMBER_FIELD', '') !== '') $def['field'] = env('BC_MEMBER_FIELD', '');
    return $def;
}

/** Wertet das Mitglieds-Flag eines Contact-Datensatzes aus (deny-by-default ohne Feld). */
function bcmlContactFlag(array $rec, array $cfg): array
{
    $field = trim((string)($cfg['field'] ?? ''));
    if ($field === '') return ['configured' => false, 'field' => null, 'value' => null, 'truthy' => false];
    $raw    = $rec[$field] ?? null;
    $sv     = is_bool($raw) ? ($raw ? 'true' : 'false') : strtolower(trim((string)$raw));
    $truthy = array_map(static fn($t) => strtolower((string)$t), $cfg['truthy'] ?: []);
    return [
        'configured' => true,
        'field'      => $field,
        'value'      => is_scalar($raw) ? (string)$raw : null,
        'truthy'     => ($raw === true) || ($sv !== '' && in_array($sv, $truthy, true)),
    ];
}

/** @odata-Metafelder entfernen. */
function bcmlStripOData(array $rec): array
{
    $out = [];
    foreach ($rec as $k => $v) if (!str_starts_with((string)$k, '@')) $out[$k] = $v;
    return $out;
}

/**
 * LIVE-Nachschlag eines Mitglieds in den BC-Contacts per E-Mail ODER Mitgliedsnummer.
 * MemberID (exakter Schlüssel 'no') hat Vorrang. Gibt immer ein Array zurück:
 *   ok, allowed, found, matched_by, contact, member_flag, query, ts, [error|warning]
 * und wirft nie — Aufrufer können BC als erste Quelle nutzen und bei ok=false lokal
 * weitermachen.
 */
function bcmlLookup(?string $email, ?string $memberId, array $opts = []): array
{
    $email    = trim((string)$email);
    $memberId = trim((string)$memberId);
    $out = [
        'ok'         => false,
        'allowed'    => false,
        'found'      => false,
        'matched_by' => null,
        'contact'    => null,
        'member_flag'=> null,
        'query'      => ['email' => $email, 'memberId' => $memberId],
        'source'     => 'bc',
        'ts'         => date('c'),
    ];
    if ($email === '' && $memberId === '') {
        $out['error'] = 'email oder memberId erforderlich.';
        return $out;
    }

    $esc = static fn(string $s): string => str_replace("'", "''", $s);
    if ($memberId !== '') { $filter = "no eq '" . $esc($memberId) . "'";     $by = 'memberId'; }
    else                  { $filter = "eMail eq '" . $esc($email) . "'";     $by = 'email'; }

    try {
        $config   = bcmlConfig($opts);
        $token    = bcmlToken($config);
        $base     = rtrim($config['read_base'], '/');
        $url      = $base . '/contacts?' . http_build_query(['$filter' => $filter, '$top' => 10]);
        $records  = bcmlHttpGetValue($url, $token, $config['timeouts']);
    } catch (Throwable $e) {
        $out['error'] = 'BC-Abfrage fehlgeschlagen: ' . $e->getMessage();
        return $out;
    }

    $out['ok'] = true;   // API-Aufruf hat funktioniert (auch bei 0 Treffern)
    if (empty($records)) return $out;

    $cfg = bcmlMemberConfig();
    $chosen = null; $flag = null;
    foreach ($records as $rec) {
        if (!is_array($rec)) continue;
        $f = bcmlContactFlag($rec, $cfg);
        if ($chosen === null) { $chosen = $rec; $flag = $f; }
        if ($f['truthy']) { $chosen = $rec; $flag = $f; break; }   // Mitglied bevorzugen
    }

    $out['found']       = true;
    $out['matched_by']  = $by;
    $out['contact']     = bcmlStripOData($chosen);
    $out['member_flag'] = $flag;
    if (!$flag['configured']) {
        $out['warning'] = 'Mitglieds-Flag nicht konfiguriert (BC_MEMBER_FIELD) — allowed=false.';
    } else {
        $out['allowed'] = (bool)$flag['truthy'];
    }
    return $out;
}

// ── BC-Contact → user-Tabelle (Mapping + Abgleich) ───────────────────────────

/**
 * Mappt einen BC-Contact (raw_json) auf die Spalten der user-Tabelle.
 * firstName→firstname, surname→lastname, eMail→email, address→street (ungesplittet),
 * postCode→zipcode, city→city, countryRegionCode→country (2-stellig, Fallback DE),
 * no→id. Leere Werte → null. (Gemeinsam genutzt von bc_contacts.php.)
 */
function bcMapContactToUser(array $rec): array
{
    $pick = static function (array $r, array $keys): string {
        foreach ($keys as $k) {
            $v = trim((string)($r[$k] ?? ''));
            if ($v !== '') return $v;
        }
        return '';
    };
    $first   = $pick($rec, ['firstName']);
    $last    = $pick($rec, ['surname']);
    $company = $pick($rec, ['companyName']);
    if ($first === '' && $last === '') {
        // Kein getrennter Personenname: Firmen-Kontakt -> Firma als Name (keine
        // Personen-Splittung); sonst BC-Feld `name` in Vor-/Nachname zerlegen.
        if ($company !== '') {
            $full = $company;
        } else {
            $name = $pick($rec, ['name']);
            if ($name !== '') {
                $parts = preg_split('/\s+/', $name) ?: [];
                $last  = (string)array_pop($parts);
                $first = implode(' ', $parts);
            }
            $full = trim($first . ' ' . $last);
        }
    } else {
        $full = trim($first . ' ' . $last);
    }
    $country = $pick($rec, ['countryRegionCode', 'countryCode', 'country']);
    if (strlen($country) !== 2) $country = 'DE';
    $no   = $pick($rec, ['no', 'number', 'code']);

    $gender     = strtolower($pick($rec, ['gobGender', 'gender']));
    $salutation = in_array($gender, ['male', 'm', 'herr', '1'], true) ? 'Herr'
                : (in_array($gender, ['female', 'f', 'frau', '2'], true) ? 'Frau' : null);

    return [
        'id'         => $no !== '' ? $no : null,
        'salutation' => $salutation,
        'firstname'  => $first !== '' ? $first : null,
        'lastname'   => $last  !== '' ? $last  : null,
        'name'       => $full  !== '' ? $full  : null,
        'email'      => ($e = $pick($rec, ['eMail', 'email']))          !== '' ? $e : null,
        'street'     => ($s = $pick($rec, ['address']))                 !== '' ? $s : null,
        'zipcode'    => ($z = $pick($rec, ['postCode', 'postalCode']))  !== '' ? $z : null,
        'city'       => ($c = $pick($rec, ['city']))                    !== '' ? $c : null,
        'country'    => strtoupper($country),
    ];
}

/** Nächste freie UID (kleinste Lücke) — identisch zu index.php/bc_contacts.php. */
function bcNextFreeUid(PDO $db): int
{
    $q = $db->query("SELECT MIN(uid) AS first_free FROM (SELECT 1 AS uid UNION SELECT uid + 1 FROM user) AS candidates WHERE uid NOT IN (SELECT uid FROM user)");
    return (int)($q->fetchColumn() ?: 1);
}

/**
 * Nachvollziehbarer Audit-Eintrag in user_history (email, timestamp, action,
 * activity=JSON). Wirft nie — Audit-Logging darf keinen Vorgang blockieren.
 */
function logUserHistory(PDO $db, ?string $email, string $action, $activity = null): void
{
    try {
        $payload = is_string($activity)
            ? $activity
            : (string)json_encode($activity, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $st = $db->prepare("INSERT INTO user_history (email, timestamp, action, activity) VALUES (:e, NOW(), :a, :act)");
        $st->bindValue(':e', ($email !== null && $email !== '') ? mb_substr($email, 0, 64) : null);
        $st->bindValue(':a', mb_substr($action, 0, 32));
        $st->bindValue(':act', $payload);
        $st->execute();
    } catch (Throwable) {
        // bewusst geschluckt: Audit darf den Hauptvorgang nie abbrechen.
    }
}

/**
 * Gleicht BC-Contacts mit der user-Tabelle ab:
 *  - bekannt (per E-Mail, sonst per id = BC-Nummer 'no') → nur GEÄNDERTE Attribute
 *    übernehmen (Passwort nie; leere BC-Werte überschreiben lokale Daten nicht),
 *  - unbekannt → als neues Mitglied anlegen.
 * $execute=false liefert eine reine Vorschau (kein Schreiben). Pro Datensatz isoliert.
 *
 * $opts['uid_allocator'] (callable(PDO):int) erlaubt es, die UID-Vergabe zu ersetzen —
 * z. B. durch einen schnellen MAX+1-Allocator bei Massen-Importen (bcNextFreeUid ist
 * pro Insert zu teuer). Ohne Allocator wird bcNextFreeUid() genutzt (Lücken füllend).
 *
 * @return array{inserted:int,updated:int,unchanged:int,skipped:int,errors:array,details:array}
 */
function bcReconcileContactsToUsers(PDO $db, array $records, bool $execute, array $opts = []): array
{
    $updatable = ['id', 'salutation', 'firstname', 'lastname', 'name', 'email', 'street', 'zipcode', 'city', 'country'];
    $res = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'skipped_nonmember' => 0, 'errors' => [], 'details' => []];

    $cfg = bcmlMemberConfig();   // Mitglieds-Flag (gobMember): nur echte Mitglieder uebernehmen.
    $uidAlloc = (isset($opts['uid_allocator']) && is_callable($opts['uid_allocator'])) ? $opts['uid_allocator'] : null;
    // Fortschritts-Callback (Heartbeat) — hält bei Massen-Läufen die Streaming-Verbindung
    // am Leben und zeigt Bewegung, auch wenn eine Seite viele Sekunden schreibt.
    $onRec   = (isset($opts['on_progress']) && is_callable($opts['on_progress'])) ? $opts['on_progress'] : null;
    $recStep = max(1, (int)($opts['progress_step'] ?? 100));
    $processed = 0;



    foreach ($records as $rec) {
        $processed++;
        if ($onRec !== null && ($processed % $recStep === 0)) $onRec($processed, $res);
        if (!is_array($rec)) { $res['skipped']++; continue; }
        $m     = bcMapContactToUser($rec);
        $no    = $m['id'];
        $email = $m['email'];
        $label = (string)($no ?? $email ?? '?');

        // Deny-by-default: Contacts ohne gesetztes Mitglieds-Flag werden ignoriert.
        $flag = bcmlContactFlag($rec, $cfg);
        if (!empty($flag['configured']) && empty($flag['truthy'])) {
            $res['skipped_nonmember']++;
            $res['details'][] = ['key' => $label, 'bc_no' => $no, 'email' => $email, 'action' => 'skip_nonmember', 'uid' => null, 'fields' => []];
            continue;
        }

        $identityLock=null;
        try {
            if ($execute) $identityLock=memberIdentityLock($db);
            $existing=memberIdentityFind($db,$no,$email);

            if ($existing) {
                // Nur nicht-leere BC-Werte übernehmen, die vom lokalen Stand abweichen.
                $changes = [];
                foreach ($updatable as $col) {
                    $new = $m[$col] ?? null;
                    if ($new === null || $new === '') continue;
                    if ((string)$new !== (string)($existing[$col] ?? '')) $changes[$col] = $new;
                }
                if (empty($changes)) {
                    $res['unchanged']++;
                    $res['details'][] = ['key' => $label, 'bc_no' => $no, 'email' => $email, 'action' => 'unchanged', 'uid' => (int)$existing['uid'], 'fields' => []];
                } else {
                    $logChanges = [];
                    foreach ($changes as $c => $v) $logChanges[$c] = ['alt' => (string)($existing[$c] ?? ''), 'neu' => (string)$v];
                    if ($execute) {
                        $set = implode(', ', array_map(static fn($c) => "$c=:$c", array_keys($changes))) . ', timestamp=:ts';
                        $upd = $db->prepare("UPDATE user SET {$set} WHERE uid=:uid LIMIT 1");
                        foreach ($changes as $c => $v) $upd->bindValue(":$c", $v);
                        $upd->bindValue(':ts', date('Y-m-d H:i:s'));
                        $upd->bindValue(':uid', (int)$existing['uid'], PDO::PARAM_INT);
                        $upd->execute();
                        logUserHistory($db, $email, 'bc_update', [
                            'uid'     => (int)$existing['uid'],
                            'source'  => 'BC ' . ($no ?? '?'),
                            'by'      => $_SESSION['admin_user'] ?? 'BC-Abgleich',
                            'changes' => $logChanges,
                        ]);
                    }
                    $res['updated']++;
                    $res['details'][] = ['key' => $label, 'bc_no' => $no, 'email' => $email, 'action' => 'update', 'uid' => (int)$existing['uid'], 'fields' => array_keys($changes), 'changes' => $logChanges];
                }
            } else {
                $uid = null;
                if ($execute) {
                    $uid = $uidAlloc !== null ? (int)$uidAlloc($db) : bcNextFreeUid($db);
                    $row = [
                        'uid'          => $uid, 'id' => $no, 'salutation' => $m['salutation'],
                        'firstname'    => $m['firstname'], 'lastname' => $m['lastname'], 'name' => $m['name'],
                        'email'        => $email, 'userid' => $email, 'username' => $email,
                        'street'       => $m['street'], 'zipcode' => $m['zipcode'], 'city' => $m['city'], 'country' => $m['country'],
                        'status'       => 'ok', 'source' => 'BC Import', 'newsletter' => 0, 'protected_user' => 0,
                        'access_token' => 'fzertzfeertcfert', 'onetimetoken' => 'fzertzfeertcfert',
                        'timestamp'    => date('Y-m-d H:i:s'),
                    ];
                    $fields = array_keys($row);
                    $ins = $db->prepare("INSERT INTO user (" . implode(',', $fields) . ") VALUES ("
                        . implode(',', array_map(static fn($f) => ":$f", $fields)) . ")");
                    foreach ($row as $k => $v) $ins->bindValue(":$k", $v === '' ? null : $v);
                    $ins->execute();
                    logUserHistory($db, $email, 'bc_insert', [
                        'uid'    => $uid,
                        'source' => 'BC ' . ($no ?? '?'),
                        'by'     => $_SESSION['admin_user'] ?? 'BC-Abgleich',
                        'name'   => $m['name'],
                    ]);
                }
                $res['inserted']++;
                $newValues = [];
                foreach ($m as $c => $v) if ($v !== null && $v !== '') $newValues[$c] = ['alt' => null, 'neu' => (string)$v];
                $res['details'][] = ['key' => $label, 'bc_no' => $no, 'email' => $email, 'action' => 'insert', 'uid' => $uid, 'fields' => [], 'changes' => $newValues];
            }
        } catch (Throwable $e) {
            $res['errors'][] = ['key' => $label, 'bc_no' => $no, 'email' => $email, 'error' => $e->getMessage()];
        } finally { memberIdentityUnlock($db,$identityLock); }
    }
    return $res;
}

/**
 * Umgekehrter Abgleich: prueft lokale user gegen die BC-Contacts.
 * Ist ein user in BC vorhanden, dort aber NICHT gobMember -> status='kein Mitglied'.
 * Wird jemand wieder gobMember, ist lokal aber noch 'kein Mitglied' -> zurueck auf 'ok'.
 * Nur diese beiden Statuswerte werden angefasst; andere Status bleiben unberuehrt.
 * $execute=false = reine Vorschau. Wirft nie (Fehler landen in ['error']).
 *
 * PERFORMANCE: $opts['since'] (Y-m-d[ H:i:s]) aktiviert den Delta-Modus — es werden
 * nur seit diesem Zeitpunkt in BC geaenderte Contacts geladen und ausschliesslich
 * die davon betroffenen user geprueft. Ohne 'since' Vollabgleich (alle Contacts/user).
 *
 * @return array{ok:bool,mode:string,contacts:int,checked:int,in_bc:int,downgraded:int,upgraded:int,unchanged:int,not_in_bc:int,errors:array,details:array,since?:string,error?:string}
 */
function bcReconcileUsersMembership(PDO $db, bool $execute, array $opts = []): array
{
    $NONMEMBER = 'kein Mitglied';
    $MEMBER    = 'ok';
    $res = ['ok' => false, 'mode' => 'full', 'contacts' => 0, 'checked' => 0, 'in_bc' => 0,
            'downgraded' => 0, 'upgraded' => 0, 'unchanged' => 0, 'not_in_bc' => 0,
            'errors' => [], 'details' => []];

    // 1) Alle BC-Contacts SEITENWEISE einsammeln und je E-Mail/Nummer nur das
    //    Mitglieds-Flag behalten (kein Gesamt-Array -> speicherschonend).
    $cfg     = bcmlMemberConfig();
    $byEmail = [];
    $byNo    = [];
    $ingest = function (array $rows) use (&$byEmail, &$byNo, $cfg) {
        foreach ($rows as $c) {
            if (!is_array($c)) continue;
            $isMember = !empty(bcmlContactFlag($c, $cfg)['truthy']);
            $e = strtolower(trim((string)($c['eMail'] ?? '')));
            $n = trim((string)($c['no'] ?? ''));
            // Mehrere BC-Contacts je Schluessel: Mitglied gewinnt (kein Fehl-Downgrade).
            if ($e !== '') $byEmail[$e] = ($byEmail[$e] ?? false) || $isMember;
            if ($n !== '') $byNo[$n]    = ($byNo[$n] ?? false) || $isMember;
        }
    };
    // Delta-Modus: nur seit $opts['since'] geaenderte Contacts laden (systemModifiedAt,
    // Fallback lastDateModified). Ohne 'since' Vollabruf wie bisher.
    $sinceRaw = trim((string)($opts['since'] ?? ''));
    $delta    = $sinceRaw !== '';
    $res['mode'] = $delta ? 'delta' : 'full';
    if ($delta) {
        $sinceTs = strtotime(str_replace('T', ' ', $sinceRaw));
        if ($sinceTs === false) { $res['error'] = "Ungueltiger since-Wert: {$sinceRaw}"; return $res; }
        $res['since'] = date('c', $sinceTs);
        // contacts kennt nur lastDateModified (datumsgenau) — zuerst versuchen;
        // systemModifiedAt (stundengenau) nur als Fallback für evtl. andere Endpunkte.
        $filterAttempts = [
            'lastDateModified ge ' . date('Y-m-d', $sinceTs),
            'systemModifiedAt ge ' . gmdate('Y-m-d\TH:i:s\Z', $sinceTs),
        ];
    } else {
        $filterAttempts = [''];
    }

    try {
        $config = bcmlConfig($opts + ['timeout' => (int)env('BC_LIST_TIMEOUT', '25')]);
        $token  = bcmlToken($config);
        $base   = rtrim($config['read_base'], '/');
        $field  = trim((string)($cfg['field'] ?? ''));
        $fetch  = ['max_records' => (int)($opts['max_records'] ?? 200000), 'page_size' => (int)($opts['page_size'] ?? 5000)];

        // Jede Filtervariante mit und ohne $select probieren (aeltere Endpunkte
        // lehnen $select mit HTTP 400 ab); erste erfolgreiche gewinnt.
        $count = null; $lastErr = '';
        foreach ($filterAttempts as $flt) {
            foreach ([true, false] as $useSelect) {
                try {
                    $byEmail = []; $byNo = [];
                    $o = $fetch;
                    if ($useSelect) $o['select'] = $field !== '' ? "no,eMail,{$field}" : 'no,eMail';
                    $count = bcmlFetchAllPaged($base . '/contacts', $flt, $token, $config['timeouts'], $o, $ingest);
                    break 2;
                } catch (Throwable $eTry) { $lastErr = $eTry->getMessage(); }
            }
        }
        if ($count === null) throw new RuntimeException($lastErr !== '' ? $lastErr : 'Abruf fehlgeschlagen.');
    } catch (Throwable $e) {
        $res['error'] = 'BC-Abruf fehlgeschlagen: ' . $e->getMessage();
        return $res;
    }
    $res['contacts'] = $count;
    if (isset($opts['on_contacts']) && is_callable($opts['on_contacts'])) $opts['on_contacts']($res['contacts']);

    // 2) Alle lokalen user pruefen.
    $upd = $db->prepare("UPDATE user SET status = :s WHERE uid = :uid LIMIT 1");
    $onProgress = (isset($opts['on_progress']) && is_callable($opts['on_progress'])) ? $opts['on_progress'] : null;
    $step = max(50, (int)($opts['progress_step'] ?? 250));

    // Pro-user-Entscheidung (gemeinsam fuer Voll- und Delta-Iteration).
    $process = function (array $u) use (&$res, &$byNo, &$byEmail, $execute, $upd, $db, $NONMEMBER, $MEMBER) {
        $res['checked']++;
        $email = strtolower(trim((string)($u['email'] ?? '')));
        $no    = trim((string)($u['id'] ?? ''));

        $isMember = null;
        if ($no !== '' && array_key_exists($no, $byNo))              $isMember = $byNo[$no];        // no (Vorrang, wie bcmlLookup)
        elseif ($email !== '' && array_key_exists($email, $byEmail)) $isMember = $byEmail[$email];

        if ($isMember === null) { $res['not_in_bc']++; return; }
        $res['in_bc']++;

        $cur = trim((string)($u['status'] ?? ''));
        $uid = (int)$u['uid'];

        if ($isMember === false && $cur !== $NONMEMBER) {
            if ($execute) {
                try {
                    $upd->execute([':s' => $NONMEMBER, ':uid' => $uid]);
                    logUserHistory($db, $u['email'] ?? null, 'bc_status', [
                        'uid' => $uid, 'from' => $cur, 'to' => $NONMEMBER,
                        'reason' => 'nicht gobMember in BC', 'by' => $_SESSION['admin_user'] ?? 'BC-Status-Abgleich',
                    ]);
                } catch (Throwable $e) { $res['errors'][] = ['uid' => $uid, 'error' => $e->getMessage()]; return; }
            }
            $res['downgraded']++;
            $res['details'][] = ['uid' => $uid, 'email' => $u['email'] ?? '', 'from' => $cur, 'to' => $NONMEMBER, 'action' => 'downgrade'];
        } elseif ($isMember === true && $cur === $NONMEMBER) {
            if ($execute) {
                try {
                    $upd->execute([':s' => $MEMBER, ':uid' => $uid]);
                    logUserHistory($db, $u['email'] ?? null, 'bc_status', [
                        'uid' => $uid, 'from' => $cur, 'to' => $MEMBER,
                        'reason' => 'wieder gobMember in BC', 'by' => $_SESSION['admin_user'] ?? 'BC-Status-Abgleich',
                    ]);
                } catch (Throwable $e) { $res['errors'][] = ['uid' => $uid, 'error' => $e->getMessage()]; return; }
            }
            $res['upgraded']++;
            $res['details'][] = ['uid' => $uid, 'email' => $u['email'] ?? '', 'from' => $cur, 'to' => $MEMBER, 'action' => 'upgrade'];
        } else {
            $res['unchanged']++;
        }
    };

    if ($delta) {
        // Nur die vom Delta betroffenen user antesten (per Nummer=id ODER E-Mail).
        $nos    = array_values(array_filter(array_keys($byNo),    static fn($n) => $n !== ''));
        $emails = array_values(array_filter(array_keys($byEmail), static fn($e) => $e !== ''));
        $total  = count($nos) + count($emails);
        $seen   = [];   // uid-Deduplizierung (user kann per id UND email treffen)
        $runChunk = function (string $col, array $vals) use ($db, $process, &$seen, $onProgress, &$res, $step, $total) {
            foreach (array_chunk($vals, 500) as $chunk) {
                $ph   = implode(',', array_fill(0, count($chunk), '?'));
                $stmt = $db->prepare("SELECT uid, id, email, status FROM user WHERE {$col} IN ({$ph})");
                $stmt->execute($chunk);
                while ($u = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $uid = (int)$u['uid'];
                    if (isset($seen[$uid])) continue;
                    $seen[$uid] = true;
                    $process($u);
                    if ($onProgress !== null && (count($seen) % $step === 0)) $onProgress(count($seen), $total, $res);
                }
            }
        };
        try {
            if ($nos !== [])    $runChunk('id', $nos);
            if ($emails !== []) $runChunk('email', $emails);
        } catch (Throwable $e) {
            $res['error'] = 'user-Abfrage fehlgeschlagen: ' . $e->getMessage();
            return $res;
        }
    } else {
        // Vollabgleich: alle user streamen.
        try {
            $stmt = $db->query("SELECT uid, id, email, status FROM user");
        } catch (Throwable $e) {
            $res['error'] = 'user-Abfrage fehlgeschlagen: ' . $e->getMessage();
            return $res;
        }
        try { $total = (int)$db->query("SELECT COUNT(*) FROM user")->fetchColumn(); } catch (Throwable) { $total = 0; }
        while ($u = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $process($u);
            if ($onProgress !== null && ($res['checked'] % $step === 0)) $onProgress($res['checked'], $total, $res);
        }
    }

    if ($onProgress !== null) $onProgress($res['checked'], $total ?? 0, $res);
    $res['ok'] = true;
    return $res;
}

