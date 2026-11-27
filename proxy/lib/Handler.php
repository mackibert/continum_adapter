<?php
declare(strict_types=1);

/**
 * Handler: Geschäftslogik für die drei Hauptpfade des Java-Backends.
 *
 *   processDonation()      → /users/frb/donation/{token}
 *   processDonationDshf()  → /users/frb/donation_dshf/{token}
 *   processMember()        → /users/frb/register/{token}
 *
 * Jeder Handler liefert ein Result-Array zurück:
 *   [
 *     'redirect_url' => string,
 *     'status'       => 'ok' | 'error',
 *     'reason'       => string,
 *     'access_token' => ?string,   // nur Member
 *   ]
 */
final class Handler
{
    /**
     * @param array<string,mixed> $frbRecord  Bereits validierter FRB-Record (data[0])
     * @param array<string,mixed> $params     Request-Parameter (amount, successURL, jwt, usage, ...)
     */
    public static function processDonation(array $frbRecord, array $params): array
    {
        return self::processGeneric($frbRecord, $params, 'donation');
    }

    public static function processDonationDshf(array $frbRecord, array $params): array
    {
        return self::processGeneric($frbRecord, $params, 'donation_dshf');
    }

    public static function processMember(array $frbRecord, array $params): array
    {
        return self::processGeneric($frbRecord, $params, 'member');
    }

    /**
     * Gemeinsamer Flow für alle drei Pfade.
     *
     * Der Flow entspricht 1:1 der Java-Logik in registerDonation() /
     * registerDonationDshf() / registerUserFromFRB():
     *
     *   1. FRB-Record → FRBObject (Mapping)
     *   2. FRBObject → User (Mapping)
     *   3. User-Lookup per E-Mail (1/n/0 Treffer)
     *   4. Bei 0 Treffern: User anlegen
     *   5. Bei n>1 Treffern: Multi-Email-Mail senden
     *   6. FRBObject in DB schreiben (mit user_id)
     *   7. Useraction protokollieren
     *   8. Welcome-Mail senden
     *   9. GOB-XML bauen + (optional) versenden + ans Monitoring
     *  10. Redirect-URL bestimmen
     */
    private static function processGeneric(array $frbRecord, array $params, string $kind): array
    {
        Log::debug('HANDLER start', $kind);

        // 1. FRB-Mapping
        $frb = Frb::mapRecordToFrbObject($frbRecord);

        // Bei DSHF: usage als anmerkungen übernehmen (wie im Java-Code)
        if ($kind === 'donation_dshf' && !empty($params['usage'])) {
            $frb['anmerkungen'] = (string)$params['usage'];
        }

        // 2. User-Mapping
        $userFromFrb = Frb::mapFrbObjectToUser($frb);
        $cleanEmail = Db::cleanEmail((string)$userFromFrb['email']);

        // 3. User-Lookup
        $existing = [];
        try {
            $existing = Db::findUsersByEmailOrMembership($cleanEmail);
        } catch (\Throwable $e) {
            Log::audit('ERROR', 'db: user lookup failed', ['err' => $e->getMessage()]);
            Monitor::send('db_write_failed', 'ERROR', [
                'op'    => 'user_lookup',
                'error' => $e->getMessage(),
            ]);
        }

        $sourceLabel = self::sourceLabel($kind);
        $user = $userFromFrb;
        $userId = null;
        $isNewUser = false;

        if (count($existing) === 1) {
            $user = self::mergeExistingUser($userFromFrb, $existing[0]);
            $userId = (int)$existing[0]['id'];
            $action = "({$sourceLabel}) User identifiziert über E-Mail-Adresse ({$user['userid']})";
        } elseif (count($existing) > 1) {
            $user = self::mergeExistingUser($userFromFrb, $existing[0]);
            $userId = (int)$existing[0]['id'];
            $action = "({$sourceLabel}) User identifiziert über E-Mail-Adresse ({$user['userid']}), aber MULTI-E-Mail!!!";
            Log::audit('WARN', 'user: multi-email match', ['email_pii' => Monitor::hashPii($cleanEmail), 'count' => count($existing)]);
            Monitor::send('user_multi_email', 'WARN', [
                'email_pii' => Monitor::hashPii($cleanEmail),
                'count'     => count($existing),
            ]);
            // Multi-Email-Warnung an User schicken
            Mail::multiEmailCheck($user);
        } else {
            // Neuer User → anlegen
            try {
                $userId = Db::insertUser($userFromFrb);
                $isNewUser = true;
                $action = "({$sourceLabel}) User angelegt";
                Monitor::send('user_created', 'INFO', [
                    'user_id'   => $userId,
                    'email_pii' => Monitor::hashPii($cleanEmail),
                    'source'    => $frb['source_name'] ?? '',
                ]);
            } catch (\Throwable $e) {
                Log::audit('ERROR', 'db: user insert failed', ['err' => $e->getMessage()]);
                Monitor::send('db_write_failed', 'ERROR', [
                    'op'    => 'user_insert',
                    'error' => $e->getMessage(),
                ]);
                $action = "({$sourceLabel}) User-Anlage FEHLGESCHLAGEN";
            }
        }

        // 6. Useraction
        try {
            Db::insertUseraction($cleanEmail, $action);
        } catch (\Throwable $e) {
            Log::audit('ERROR', 'db: useraction insert failed', ['err' => $e->getMessage()]);
        }

        // Bei Member: neuer access_token (Java tut das immer, auch für existing users)
        if ($kind === 'member' && $userId !== null) {
            $newToken = Frb::createAccessToken();
            try {
                Db::updateUserAccessToken($userId, $newToken);
                $user['access_token'] = $newToken;
            } catch (\Throwable $e) {
                Log::audit('WARN', 'db: token update failed', ['err' => $e->getMessage()]);
            }
        }

        // 7. FRBObject speichern
        try {
            $frbId = Db::insertFrbObject($frb);
            Monitor::send('transaction_processed', 'INFO', [
                'frbobject_id'   => $frbId,
                'user_id'        => $userId,           // Korrelation: in DB nicht verlinkt
                'transaction_id' => $frb['transaction_id'],
                'source_name'    => $frb['source_name'],
                'amount'         => $frb['amount'],
                'rhythm'         => $frb['rhythm'],
                'mitglied'       => $frb['mitglied'],
                'is_new_user'    => $isNewUser,
                'kind'           => $kind,
                'email_pii'      => Monitor::hashPii($cleanEmail),
            ]);
        } catch (\Throwable $e) {
            Log::audit('ERROR', 'db: frbobject insert failed', ['err' => $e->getMessage()]);
            Monitor::send('db_write_failed', 'ERROR', [
                'op'    => 'frbobject_insert',
                'error' => $e->getMessage(),
            ]);
        }

        // 8. Welcome-Mail
        if ($kind === 'donation') {
            Mail::donation($user, $frb);
        } elseif ($kind === 'donation_dshf') {
            Mail::donationDshf($user, $frb);
        } elseif ($kind === 'member') {
            Mail::member($user, $frb);
        }

        try {
            Db::insertUseraction($cleanEmail, "({$sourceLabel}) Mail gesendet an {$cleanEmail}");
        } catch (\Throwable $e) {
            // ignore
        }

        // 9. GOB-XML
        try {
            $xml = GobXml::build($frb, $user);
            Monitor::send('gob_xml_built', 'INFO', [
                'transaction_id' => $frb['transaction_id'],
                'xml_length'     => strlen($xml),
                'xml_preview'    => substr($xml, 0, 500),
            ]);
            GobXml::maybeSend($xml);
        } catch (\Throwable $e) {
            Log::audit('WARN', 'gob: build failed', ['err' => $e->getMessage()]);
        }

        // 10. Redirect-URL (inkl. JWT bei Member)
        $jwt = null;
        if ($kind === 'member') {
            $jwt = self::buildJwt($user);
        }
        $redirectUrl = self::buildRedirectUrl($kind, $params, $user, $jwt);

        return [
            'status'       => 'ok',
            'reason'       => '',
            'redirect_url' => $redirectUrl,
            'access_token' => $kind === 'member' ? ($user['access_token'] ?? null) : null,
            'jwt'          => $jwt,
        ];
    }

    /**
     * Generiert einen JWT für den Member-Login. Entspricht dem
     * `jwtTokenUtil.generateToken(userDetails, accessToken)`-Aufruf
     * im Java-UserController.registerUserFromFRB().
     *
     * Claims (kompatibel zum Java-Backend):
     *   sub    = clean E-Mail
     *   userid = access_token (OTT)
     */
    private static function buildJwt(array $user): ?string
    {
        $secret = (string)Config::get('JWT_SECRET', '');
        if ($secret === '') {
            Log::audit('WARN', 'jwt: secret missing — skipping JWT generation');
            return null;
        }
        try {
            $jwt = Jwt::generate(
                Db::cleanEmail((string)($user['email'] ?? '')),
                (string)($user['access_token'] ?? ''),
                $secret,
                Config::int('JWT_TTL_SECONDS', 86400),
                (string)Config::get('JWT_ALG', 'HS256'),
                (string)Config::get('JWT_ISSUER', 'frb-proxy')
            );
            Monitor::send('jwt_generated', 'INFO', [
                'sub_pii' => Monitor::hashPii(Db::cleanEmail((string)($user['email'] ?? ''))),
                'ttl'     => Config::int('JWT_TTL_SECONDS', 86400),
            ]);
            return $jwt;
        } catch (\Throwable $e) {
            Log::audit('ERROR', 'jwt: generation failed', ['err' => $e->getMessage()]);
            return null;
        }
    }

    private static function buildRedirectUrl(string $kind, array $params, array $user, ?string $jwt = null): string
    {
        $defaultOk = (string)Config::get('DEFAULT_SUCCESS_URL', '');

        if ($kind === 'member') {
            $token    = (string)($user['access_token'] ?? '');
            $ottBase  = rtrim((string)Config::get('OTT_LOGIN_URL', '/proxy/ott_login.php'), '?&');
            $sep      = (strpos($ottBase, '?') === false) ? '?' : '&';
            $url      = $ottBase . $sep . 'ott=' . rawurlencode($token);

            // Callback bereinigen und als Parameter übergeben (ott_login.php leitet weiter)
            $callback = str_replace('#fbForm', '', (string)($params['callback'] ?? ''));
            if ($callback !== '') {
                $url .= '&callback=' . rawurlencode($callback);
            }

            if ($jwt !== null && Config::bool('JWT_INJECT_INTO_URL', true)) {
                $url .= '&jwt=' . rawurlencode($jwt);
            }
            return $url;
        }

        // Donation / Donation_DSHF: successURL
        $url = (string)($params['successURL'] ?? '');
        if ($url === '') {
            return $defaultOk;
        }
        if (preg_match('~^https?%3A%2F%2F~i', $url)) {
            $url = urldecode($url);
        }
        $token = (string)($user['access_token'] ?? '');
        if ($token !== '') {
            $url .= (strpos($url, '?') === false ? '?' : '&') . 'ott=' . rawurlencode($token);
        }
        return $url;
    }

    /**
     * Übernimmt ID + access_token aus dem existierenden DB-Datensatz,
     * lässt aber die frischen FRB-Daten (Adresse, Name) gewinnen — so
     * werden Adress-Aktualisierungen mitgenommen.
     */
    private static function mergeExistingUser(array $fromFrb, array $fromDb): array
    {
        $merged = $fromFrb;
        $merged['id']           = (int)($fromDb['id'] ?? 0);
        $merged['email']        = (string)($fromDb['email'] ?? $fromFrb['email']);
        $merged['userid']       = (string)($fromDb['userid'] ?? $fromFrb['userid']);
        $merged['username']     = (string)($fromDb['username'] ?? $fromFrb['username']);
        $merged['access_token'] = (string)($fromDb['access_token'] ?? $fromFrb['access_token']);
        return $merged;
    }

    private static function sourceLabel(string $kind): string
    {
        return match ($kind) {
            'donation'      => 'Spende',
            'donation_dshf' => 'DSHF-Spende',
            'member'        => 'Mitglied',
            default         => 'Unbekannt',
        };
    }
}
