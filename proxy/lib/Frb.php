<?php
declare(strict_types=1);

/**
 * Frb: alles rund um die FundraisingBox-API.
 *
 *  - fetchByToken() / fetchByTransactionId() — Lese-Calls mit Basic Auth
 *  - mapTransactionToFrbObject() — entspricht createFRB() im Java-Code
 *  - mapFrbObjectToUser() — entspricht dem User-Anlegen aus processFRBData()
 *
 * Die kompletten FRB-Mappings sind 1:1 aus UserController.createFRB()
 * übernommen, inklusive der Sonderfälle für meta_info, custom fields,
 * Hausnummer, Kinderherzstiftung etc.
 */
final class Frb
{
    /**
     * @return array{ok:bool, reason:string, httpCode:int, dataCount:int, firstRecord:?array, errorMessage:string}
     */
    public static function fetchByToken(string $token): array
    {
        $url = rtrim((string)Config::get('FRB_API_URL', 'https://api.fundraisingbox.com/v1'), '/')
            . '/transactions.json?criteria[token]=' . rawurlencode($token);
        return self::fetch($url);
    }

    /**
     * @return array{ok:bool, reason:string, httpCode:int, dataCount:int, firstRecord:?array, errorMessage:string}
     */
    public static function fetchByTransactionId(string $tid): array
    {
        $url = rtrim((string)Config::get('FRB_API_URL', 'https://api.fundraisingbox.com/v1'), '/')
            . '/transactions.json?criteria[transaction_id]=' . rawurlencode($tid);
        return self::fetch($url);
    }

    /**
     * @return array{ok:bool, reason:string, httpCode:int, dataCount:int, firstRecord:?array, errorMessage:string}
     */
    private static function fetch(string $url): array
    {
        $user = (string)Config::get('FRB_API_USER', '');
        $pass = (string)Config::get('FRB_API_PASS', 'X');
        $timeout = Config::int('FRB_API_TIMEOUT', 8);

        Log::debug('FRB fetch', $url);
        $t0 = microtime(true);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPAUTH       => CURLAUTH_BASIC,
            CURLOPT_USERPWD        => $user . ':' . $pass,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        ]);
        $body = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        $dur = round((microtime(true) - $t0) * 1000, 2);
        Log::debug('FRB response', ['http' => $http, 'duration_ms' => $dur, 'len' => is_string($body) ? strlen($body) : 0]);

        if ($body === false) {
            return self::fail('frb_unreachable', 0, 0, $err);
        }
        if ($http < 200 || $http >= 300) {
            return self::fail('frb_http_' . $http, $http, 0, "HTTP {$http}");
        }
        $parsed = json_decode($body, true);
        if (!is_array($parsed)) {
            return self::fail('frb_bad_json', $http, 0, 'JSON parse failed');
        }
        $data = is_array($parsed['data'] ?? null) ? $parsed['data'] : [];
        $count = count($data);

        if ($count === 0) {
            return self::fail('token_invalid', $http, 0, '');
        }
        return [
            'ok'           => true,
            'reason'       => '',
            'httpCode'     => $http,
            'dataCount'    => $count,
            'firstRecord'  => $data[0],
            'errorMessage' => '',
        ];
    }

    private static function fail(string $reason, int $http, int $count, string $msg): array
    {
        return [
            'ok' => false, 'reason' => $reason, 'httpCode' => $http,
            'dataCount' => $count, 'firstRecord' => null, 'errorMessage' => $msg,
        ];
    }

    /**
     * Bildet einen FRB-Transaktions-JSON-Datensatz (data[0]) auf das interne
     * FRBObject-Schema ab. Entspricht createFRB() im Java-Code, inklusive
     * aller Sonderfälle.
     *
     * Erweitert um zusätzliche Felder, die das DB-Schema vorsieht und die
     * im FRB-Record verfügbar sind, aber im Java-Code nicht extrahiert wurden
     * (Bank-Number, Mandat-Daten, fb_donation_id u.ä.).
     *
     * @param array<string,mixed> $r FRB record (parsed JSON)
     * @return array<string,mixed>
     */
    public static function mapRecordToFrbObject(array $r): array
    {
        $f = [
            // Person/Adresse
            'salutation'         => self::s($r, 'salutation', '-'),
            'first_name'         => self::s($r, 'first_name', '-'),
            'last_name'          => self::s($r, 'last_name', '-'),
            'title'              => self::s($r, 'title', ''),
            'country'            => self::s($r, 'country', '-'),
            'post_code'          => self::s($r, 'post_code', '-'),
            'city'               => self::s($r, 'city', '-'),
            'address'            => self::s($r, 'address', '-'),
            'birthday'           => self::s($r, 'birthday', '-'),
            'company_name'       => self::s($r, 'company_name', ''),
            'phone'              => self::s($r, 'phone', '-'),
            'email'              => self::s($r, 'email', '-'),
            // Transaktion
            'transaction_id'     => self::s($r, 'transaction_id', ''),
            'amount'             => self::s($r, 'amount', '0'),
            'currency'           => self::s($r, 'currency', 'EUR'),
            'rhythm'             => self::s($r, 'interval', ''),
            'receipt_status'     => self::s($r, 'receipt_status', ''),
            'source_name'        => self::s($r, 'source_name', ''),
            'payment_method'     => self::s($r, 'payment_method', ''),
            'type'               => self::s($r, 'type', ''),
            'token'              => self::s($r, 'token', ''),
            // FRB-IDs
            'fb_type_id'         => self::s($r, 'fb_type_id', '-'),
            'fb_source_id'       => self::s($r, 'fb_source_id', '-'),
            'fb_donation_id'     => self::s($r, 'fb_donation_id', ''),
            'fb_project_id'      => self::s($r, 'fb_project_id', ''),
            'fb_recurring_payment_id' => self::s($r, 'fb_recurring_payment_id', ''),
            'type_promotion_code' => self::s($r, 'type_promotion_code', ''),
            // Bank
            'bank_iban'          => self::s($r, 'bank_iban', '-'),
            'bank_account_owner' => self::s($r, 'bank_account_owner', '-'),
            'bank_bic'           => self::s($r, 'bank_bic', '-'),
            'bank_country'       => self::s($r, 'bank_country', '-'),
            'bank_account_number' => self::s($r, 'bank_account_number', ''),
            'bank_name'          => self::s($r, 'bank_name', ''),
            'bank_number'        => self::s($r, 'bank_number', ''),
            // SEPA / Mandate
            'mandate_reference_id'    => self::s($r, 'mandate_reference_id', ''),
            'mandate_signature_date'  => self::s($r, 'mandate_signature_date', ''),
            'mandate_transaction_type'=> self::s($r, 'mandate_transaction_type', ''),
            'sepa_mandate_link'       => self::s($r, 'sepa_mandate_link', ''),
            'sepa_mandate_reference_id' => self::s($r, 'sepa_mandate_reference_id', ''),
            // Diverses
            'wants_newsletter'   => self::s($r, 'wants_newsletter', ''),
            // Custom-Field-Aggregate (werden unten gefüllt)
            'hausnummer'         => '',
            'mitglied'           => '',
            'nachricht'          => '',
            'anmerkungen'        => '',
            // Zeitstempel
            'created_at_raw'     => self::s($r, 'created_at', ''),
            'timestamp'          => '',
        ];

        // created_at → timestamp (nur Datum)
        if (isset($r['created_at']) && is_string($r['created_at']) && strlen($r['created_at']) >= 10) {
            $f['timestamp'] = substr($r['created_at'], 0, 10);
        }

        // meta_info: kann Object oder Array sein
        $meta = $r['meta_info'] ?? null;
        if (is_array($meta)) {
            // Wenn item_name == "Mitgliedschaft" → message als nachricht
            if (($meta['item_name'] ?? null) === 'Mitgliedschaft' && !empty($meta['message'])) {
                $f['nachricht'] = (string)$meta['message'];
            }
            // raw_title übersteuert title
            if (!empty($meta['raw_title'])) {
                $f['title'] = (string)$meta['raw_title'];
            }
        }

        // fb_donation_custom_fields
        $donCustoms = $r['fb_donation_custom_fields'] ?? [];
        if (is_array($donCustoms)) {
            foreach ($donCustoms as $c) {
                if (!is_array($c)) continue;
                $name = (string)($c['name'] ?? '');
                $value = (string)($c['value'] ?? '');
                $cid = (string)($c['id'] ?? '');

                if ($name === 'Kinderherzstiftung' && $value === '1') {
                    $f['mitglied'] = 'Kinderherzstiftung';
                }
                if ($name === 'Herzstiftung') {
                    $f['mitglied'] = 'Herzstiftung';
                }
                if ($name === 'Informationen' && $value !== '') {
                    $f['nachricht'] = trim($f['nachricht'] . ' Informationen: ' . $value);
                }
                if ($cid === '6053' && $value !== '') {
                    $f['nachricht'] = trim($f['nachricht'] . ' Verwendungszweck: ' . $value);
                }
            }
        }

        // fb_person_custom_fields → Hausnummer
        $personCustoms = $r['fb_person_custom_fields'] ?? [];
        if (is_array($personCustoms)) {
            foreach ($personCustoms as $c) {
                if (!is_array($c)) continue;
                if ((string)($c['id'] ?? '') === '10304' && !empty($c['value'])) {
                    $f['hausnummer'] = (string)$c['value'];
                }
            }
        }

        return $f;
    }

    /**
     * Bildet ein FRBObject auf einen User-Datensatz ab.
     * Entspricht dem User-Set-Block in processFRBData().
     *
     * @param array<string,mixed> $f FRBObject
     * @return array<string,mixed>
     */
    public static function mapFrbObjectToUser(array $f): array
    {
        $sal = $f['salutation'] ?? '';
        if ($sal === 'Mr.') {
            $userSal = 'Herr';
        } elseif ($sal === 'diverse') {
            $userSal = 'Diverse';
        } else {
            // Java-Default: alles andere → "Frau" (so wie im Original).
            $userSal = 'Frau';
        }

        $email = (string)($f['email'] ?? '-');
        return [
            'firstname'    => (string)($f['first_name'] ?? '-'),
            'lastname'     => (string)($f['last_name'] ?? '-'),
            'title'        => (string)($f['title'] ?? ''),
            'salutation'   => $userSal,
            'street'       => (string)($f['address'] ?? '-'),
            'streetno'     => (string)($f['hausnummer'] ?? '-'),
            'zipcode'      => (string)($f['post_code'] ?? '-'),
            'city'         => (string)($f['city'] ?? '-'),
            'country'      => (string)($f['country'] ?? ''),
            'birthdate'    => (string)($f['birthday'] ?? ''),
            'email'        => $email,
            'userid'       => $email,
            'username'     => $email,
            'password'     => (string)Config::get('DEFAULT_USER_PASSWORD', 'oxQWRtaW'),
            'access_token' => self::createAccessToken(),
            'status'       => (string)Config::get('DEFAULT_USER_STATUS', 'FRB_REGISTER'),
        ];
    }

    /**
     * Erzeugt einen zufälligen OTT (16-stelliger Hex-String, Großbuchstaben).
     * Format identisch zur Java-UUID-Kurzform, die das Backend erwartet.
     */
    public static function createAccessToken(): string
    {
        return strtoupper(bin2hex(random_bytes(8)));
    }

    private static function s(array $r, string $key, string $default): string
    {
        if (!isset($r[$key]) || $r[$key] === null) {
            return $default;
        }
        $v = $r[$key];
        if (is_bool($v)) return $v ? '1' : '0';
        if (is_scalar($v)) return (string)$v;
        return $default;
    }
}
