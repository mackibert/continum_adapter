<?php
// Shared Apple Wallet helpers — included by wallet.php and wallet_service.php

if (!defined('WALLET_P12')) {
    define('WALLET_P12',    dirname(__DIR__) . '/wallet/certs/pass_modern.p12');
    define('WALLET_WWDR',   dirname(__DIR__) . '/wallet/certs/wwdr.pem');
    define('WALLET_ASSETS', dirname(__DIR__) . '/wallet/assets');
    define('WALLET_PASS_ID', 'pass.de.objectix.dhs');
    define('WALLET_TEAM_ID', 'US2X6XP73G');
    define('WALLET_ORG',    'Deutsche Herzstiftung');
}

function walletAuthToken(string $serialNumber): string {
    $secret = env('WALLET_TOKEN_SECRET', '');
    return substr(hash_hmac('sha256', $serialNumber, $secret ?: 'dhs-wallet'), 0, 32);
}

function generatePkpass(array $user): string {
    $passJson = buildPassJson($user);

    $manifest = ['pass.json' => sha1($passJson)];
    $assets   = [];
    foreach (['icon.png', 'icon@2x.png', 'icon@3x.png', 'logo.png', 'logo@2x.png'] as $f) {
        $path = WALLET_ASSETS . '/' . $f;
        if (file_exists($path)) {
            $manifest[$f] = sha1_file($path);
            $assets[$f]   = $path;
        }
    }
    $manifestJson = json_encode($manifest);
    $signature    = signManifest($manifestJson);
    return buildZip($passJson, $manifestJson, $signature, $assets);
}

function buildPassJson(array $user): string {
    $serial      = 'DHS-' . ($user['uid'] ?? uniqid());
    $name        = trim(($user['firstname'] ?? '') . ' ' . ($user['lastname'] ?? ''));
    $memberId    = $user['id'] ?? '';
    $memberSince = !empty($user['timestamp'])
        ? date('d.m.Y', strtotime($user['timestamp']))
        : '–';

    $pass = [
        'formatVersion'      => 1,
        'passTypeIdentifier' => WALLET_PASS_ID,
        'serialNumber'       => $serial,
        'teamIdentifier'     => WALLET_TEAM_ID,
        'organizationName'   => WALLET_ORG,
        'description'        => 'DHS Mitgliedsausweis',
        'foregroundColor'    => 'rgb(255, 255, 255)',
        'backgroundColor'    => 'rgb(194, 0, 26)',
        'labelColor'         => 'rgb(255, 210, 210)',
        'generic' => [
            'primaryFields' => [
                ['key' => 'name', 'label' => 'MITGLIED', 'value' => $name ?: '–'],
            ],
            'secondaryFields' => [
                ['key' => 'member_id', 'label' => 'MITGLIEDSNUMMER', 'value' => (string)($memberId ?: '–')],
            ],
            'auxiliaryFields' => [
                ['key' => 'member_since', 'label' => 'MITGLIED SEIT', 'value' => $memberSince],
            ],
        ],
    ];

    $serviceUrl = rtrim(env('WALLET_SERVICE_URL', ''), '/');
    if ($serviceUrl !== '') {
        $pass['webServiceURL']       = $serviceUrl;
        $pass['authenticationToken'] = walletAuthToken($serial);
    }

    return json_encode($pass, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
}

function signManifest(string $manifestJson): string {
    $p12Pass = env('PASS_P12_PASS', '');
    $p12Raw  = @file_get_contents(WALLET_P12);
    if ($p12Raw === false) {
        throw new RuntimeException('Zertifikat nicht gefunden: ' . WALLET_P12);
    }

    $certs = [];
    if (!openssl_pkcs12_read($p12Raw, $certs, $p12Pass)) {
        throw new RuntimeException('P12 konnte nicht gelesen werden: ' . openssl_error_string());
    }
    if (empty($certs['cert']) || empty($certs['pkey'])) {
        throw new RuntimeException('Zertifikat oder Schlüssel fehlt im P12.');
    }

    $tmp = sys_get_temp_dir() . '/wallet_' . bin2hex(random_bytes(8));
    mkdir($tmp, 0700, true);

    $fManifest = $tmp . '/manifest.json';
    $fCert     = $tmp . '/cert.pem';
    $fKey      = $tmp . '/key.pem';
    $fSig      = $tmp . '/signature';
    $fSmime    = $tmp . '/signature.smime';

    try {
        file_put_contents($fManifest, $manifestJson);

        if (canExec()) {
            file_put_contents($fCert, $certs['cert']);
            openssl_pkey_export_to_file($certs['pkey'], $fKey);

            $openssl = findOpenssl();
            $cmd = sprintf(
                '%s smime -binary -sign -certfile %s -signer %s -inkey %s -in %s -out %s -outform DER 2>&1',
                escapeshellarg($openssl),
                escapeshellarg(WALLET_WWDR),
                escapeshellarg($fCert),
                escapeshellarg($fKey),
                escapeshellarg($fManifest),
                escapeshellarg($fSig)
            );
            exec($cmd, $out, $ret);

            if ($ret !== 0 || !file_exists($fSig) || filesize($fSig) === 0) {
                throw new RuntimeException('openssl smime fehlgeschlagen: ' . implode('; ', $out));
            }
            return file_get_contents($fSig);
        }

        $ok = openssl_pkcs7_sign(
            $fManifest, $fSmime,
            $certs['cert'], [$certs['pkey'], $p12Pass],
            [], PKCS7_BINARY | PKCS7_DETACHED, WALLET_WWDR
        );
        if (!$ok) {
            throw new RuntimeException('openssl_pkcs7_sign fehlgeschlagen: ' . openssl_error_string());
        }
        return extractDerFromSmime(file_get_contents($fSmime));

    } finally {
        foreach ([$fManifest, $fCert, $fKey, $fSig, $fSmime] as $f) {
            if (file_exists($f)) unlink($f);
        }
        @rmdir($tmp);
    }
}

function extractDerFromSmime(string $smime): string {
    if (!preg_match(
        '/Content-Type:\s*application\/(?:x-)?pkcs7-signature[^\n]*\n(?:[^\n]+\n)*\n([\s\S]+?)(?:\r?\n--)/i',
        $smime, $m
    )) {
        throw new RuntimeException('Signatur-Block nicht in SMIME-Ausgabe gefunden.');
    }
    $der = base64_decode(str_replace(["\r", "\n", " "], '', $m[1]), true);
    if ($der === false || $der === '') {
        throw new RuntimeException('Ungültige Base64-Signatur im SMIME-Block.');
    }
    return $der;
}

function buildZip(string $passJson, string $manifestJson, string $signature, array $assets): string {
    $tmpDir  = sys_get_temp_dir() . '/wallet_' . bin2hex(random_bytes(8));
    $tmpFile = $tmpDir . '.pkpass';
    mkdir($tmpDir, 0700, true);

    try {
        file_put_contents($tmpDir . '/pass.json',     $passJson);
        file_put_contents($tmpDir . '/manifest.json', $manifestJson);
        file_put_contents($tmpDir . '/signature',     $signature);
        foreach ($assets as $name => $path) {
            copy($path, $tmpDir . '/' . $name);
        }

        if (class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($tmpFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('ZipArchive::open fehlgeschlagen.');
            }
            foreach (scandir($tmpDir) as $f) {
                if ($f === '.' || $f === '..') continue;
                $zip->addFile($tmpDir . '/' . $f, $f);
            }
            $zip->close();
        } elseif (canExec()) {
            $cmd = sprintf('cd %s && zip -j %s * 2>&1', escapeshellarg($tmpDir), escapeshellarg($tmpFile));
            exec($cmd, $out, $ret);
            if ($ret !== 0 || !file_exists($tmpFile) || filesize($tmpFile) === 0) {
                throw new RuntimeException('zip CLI fehlgeschlagen: ' . implode('; ', $out));
            }
        } else {
            throw new RuntimeException('Kein ZIP verfügbar (php-zip fehlt, exec deaktiviert).');
        }

        $data = file_get_contents($tmpFile);
        if ($data === false) {
            throw new RuntimeException('Fehler beim Lesen der erzeugten .pkpass-Datei.');
        }
        return $data;
    } finally {
        foreach (glob($tmpDir . '/*') ?: [] as $f) @unlink($f);
        @rmdir($tmpDir);
        if (file_exists($tmpFile)) @unlink($tmpFile);
    }
}

function canExec(): bool {
    if (!function_exists('exec')) return false;
    $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
    return !in_array('exec', $disabled, true);
}

function findOpenssl(): string {
    foreach (['/usr/bin/openssl', '/usr/local/bin/openssl', '/opt/homebrew/bin/openssl'] as $p) {
        if (is_executable($p)) return $p;
    }
    return 'openssl';
}

// ── APN Push ─────────────────────────────────────────────────────────────────

function walletPushForUser(int $uid): void {
    try {
        $db = getDb();
        $db->query("SELECT 1 FROM wallet_devices LIMIT 0");
    } catch (Throwable) {
        return;
    }

    $serial = 'DHS-' . $uid;
    $stmt   = $db->prepare("SELECT DISTINCT push_token FROM wallet_devices WHERE serial_number = ?");
    $stmt->execute([$serial]);
    $tokens = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (empty($tokens)) return;

    foreach ($tokens as $token) {
        walletSendApnPush($token);
    }
    $db->prepare("UPDATE wallet_devices SET pass_version = ? WHERE serial_number = ?")
       ->execute([time(), $serial]);
}

function walletSendApnPush(string $pushToken): void {
    if (!function_exists('curl_init')) return;

    $ch = curl_init('https://api.push.apple.com/3/device/' . $pushToken);
    curl_setopt_array($ch, [
        CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_2_0,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => '{"aps":{}}',
        CURLOPT_HTTPHEADER     => [
            'apns-topic: ' . WALLET_PASS_ID,
            'apns-push-type: background',
            'Content-Type: application/json',
        ],
        CURLOPT_SSLCERT        => WALLET_P12,
        CURLOPT_SSLCERTTYPE    => 'P12',
        CURLOPT_SSLCERTPASSWD  => env('PASS_P12_PASS', ''),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
    ]);
    curl_exec($ch);
    curl_close($ch);
}
