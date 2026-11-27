<?php

declare(strict_types=1);

/** Importiert Beauftragte aus einem JSON-Endpunkt in die lokale ba-Tabelle. */

const SOURCE_URL = 'http://www.dhs.tips/ap.php';
const LOCAL_ENV_FILE = __DIR__ . '/../backend/.env';

function loadEnvFile(string $file): array
{
    if (!is_readable($file)) return [];
    $values = [];
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) continue;
        $separator = strpos($line, '=');
        if ($separator === false) continue;
        $key = trim(substr($line, 0, $separator));
        $value = trim(substr($line, $separator + 1));
        if ($value !== '' && (($value[0] === '"' && str_ends_with($value, '"')) || ($value[0] === "'" && str_ends_with($value, "'")))) {
            $value = substr($value, 1, -1);
        }
        $values[$key] = $value;
    }
    return $values;
}

function requiredEnv(array $env, array $keys, string $default = ''): string
{
    foreach ($keys as $key) {
        if (isset($env[$key]) && $env[$key] !== '') return $env[$key];
        $value = getenv($key);
        if ($value !== false && $value !== '') return $value;
    }
    if ($default !== '') return $default;
    throw new RuntimeException('Fehlende Konfiguration: ' . implode(' oder ', $keys));
}

function fetchJson(string $url): mixed
{
    if (function_exists('curl_init')) {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_USERAGENT => 'DocuFlow-Beauftragte-Sync/1.0',
        ]);
        $body = curl_exec($curl);
        $error = curl_error($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        if ($body === false) throw new RuntimeException('HTTP-Abruf fehlgeschlagen: ' . $error);
        if ($status >= 400) throw new RuntimeException("HTTP-Endpunkt antwortet mit {$status}");
    } else {
        $context = stream_context_create(['http' => [
            'timeout' => 60,
            'header' => "Accept: application/json\r\nUser-Agent: DocuFlow-Beauftragte-Sync/1.0\r\n",
        ]]);
        $body = @file_get_contents($url, false, $context);
        if ($body === false) throw new RuntimeException('HTTP-Abruf fehlgeschlagen.');
    }

    return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
}

function extractRows(mixed $payload): array
{
    if (!is_array($payload)) throw new RuntimeException('JSON-Wurzel ist kein Array.');
    if (isset($payload['rows']) && is_array($payload['rows'])) return $payload['rows'];
    if (isset($payload['data']) && is_array($payload['data'])) return $payload['data'];
    if (array_is_list($payload)) return $payload;
    throw new RuntimeException('Keine Datensatzliste in rows, data oder als Array gefunden.');
}

function localConnection(array $env): PDO
{
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        requiredEnv($env, ['DB_HOST']),
        (int) requiredEnv($env, ['DB_PORT'], '3306'),
        requiredEnv($env, ['DB_DATABASE', 'DB_NAME']),
    );
    return new PDO($dsn, requiredEnv($env, ['DB_USERNAME', 'DB_USER']), requiredEnv($env, ['DB_PASSWORD', 'DB_PASS']), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

try {
    $url = getenv('BEAUFTRAGTE_JSON_URL') ?: SOURCE_URL;
    $rows = extractRows(fetchJson($url));
    $db = localConnection(loadEnvFile(LOCAL_ENV_FILE));
    $db->beginTransaction();

    $db->exec('DELETE FROM `ba`');

    $insert = $db->prepare(
        'INSERT INTO `ba` (`baid`, `memberid`, `salutation`, `title`, `firstname`, `lastname`, `company1`, `company2`, `zipcode`, `city`, `street`, `phone`, `fax`, `mobile`, `email`, `country`, `password`, `role`, `status`, `streetno`, `userid`, `addressaddition`, `maincontact`, `plzliste`)
         VALUES (:baid, :memberid, :salutation, :title, :firstname, :lastname, :company1, :company2, :zipcode, :city, :street, :phone, :fax, :mobile, :email, :country, :password, :role, :status, :streetno, :userid, :addressaddition, :maincontact, :plzliste)'
    );

    foreach ($rows as $row) {
        if (!is_array($row)) continue;
        $email = trim((string) ($row['EMAIL'] ?? ''));
        $number = trim((string) ($row['B_NR'] ?? ''));
        $insert->execute([
            ':baid' => $row['B_NR'] ?? null,
            ':memberid' => $row['KDNR'] ?? null,
            ':salutation' => $row['ANR'] ?? null,
            ':title' => $row['TITEL'] ?? null,
            ':firstname' => $row['VORNAME'] ?? null,
            ':lastname' => $row['NACHNAME'] ?? null,
            ':company1' => $row['FIRMBEZ1'] ?? null,
            ':company2' => $row['FIRMBEZ2'] ?? null,
            ':zipcode' => $row['PLZ_N'] ?? null,
            ':city' => $row['ORT'] ?? null,
            ':street' => $row['STRASSE'] ?? null,
            ':phone' => $row['TELEFON'] ?? null,
            ':fax' => $row['FAX'] ?? null,
            ':mobile' => $row['HANDY'] ?? null,
            ':email' => $email !== '' ? $email : (string) ($row['KDNR'] ?? ''),
            ':country' => '',
            ':password' => strlen($number) < 4 ? str_pad($number, 4, '0', STR_PAD_LEFT) : $number,
            ':role' => '', ':status' => '', ':streetno' => '', ':userid' => '',
            ':addressaddition' => '', ':maincontact' => '', ':plzliste' => '',
        ]);
    }

    $message = sprintf('%d Beauftragte aus %s synchronisiert.', count($rows), $url);
    $log = $db->prepare('INSERT INTO `logbook` (`job`, `message`, `full`) VALUES (:job, :message, :full)');
    $log->execute([':job' => 'ba_sync', ':message' => 'BA synchronisiert', ':full' => $message]);
    $db->commit();
    echo $message . PHP_EOL;
} catch (Throwable $error) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) $db->rollBack();
    fwrite(STDERR, 'Synchronisation fehlgeschlagen: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
