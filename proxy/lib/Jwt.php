<?php
declare(strict_types=1);

/**
 * Jwt: HS256/HS512 JWT-Encoder/Decoder ohne externe Dependencies.
 *
 * Kompatibel mit dem Java-Backend (JJWT/Spring Security):
 *   - Algorithmus: HS256 (default) oder HS512
 *   - Claims-Konvention wie im Java-Code:
 *       sub      = E-Mail-Adresse (clean)
 *       userid   = access_token (OTT) — Java liest das via getUseridFromToken()
 *       iat      = issued at (Unix-Timestamp)
 *       exp      = expires at (Unix-Timestamp)
 *       iss      = "frb-proxy" (zur Quellen-Unterscheidung im Java-Backend)
 *
 * Das vom Java-Backend mitgegebene `JWT_SECRET` muss identisch sein, sonst
 * akzeptiert keine Seite Tokens der anderen.
 */
final class Jwt
{
    /**
     * Erzeugt einen JWT für einen FRB-User.
     *
     * @param string $email       Clean-E-Mail (ohne ___MITGLIEDSNR-Suffix)
     * @param string $accessToken Der OTT/access_token des Users
     * @param string $secret      Shared secret (gleiches wie im Java-Backend)
     * @param int    $ttlSeconds  Gültigkeitsdauer (default 24h)
     * @param string $alg         HS256 | HS512
     * @param string $issuer      iss-Claim
     */
    public static function generate(
        string $email,
        string $accessToken,
        string $secret,
        int $ttlSeconds = 86400,
        string $alg = 'HS256',
        string $issuer = 'frb-proxy'
    ): string {
        $now = time();
        $payload = [
            'sub'    => $email,
            'userid' => $accessToken,
            'iat'    => $now,
            'exp'    => $now + $ttlSeconds,
            'iss'    => $issuer,
        ];
        return self::encode($payload, $secret, $alg);
    }

    /**
     * Encodet beliebige Claims als JWT.
     *
     * @param array<string,mixed> $payload
     */
    public static function encode(array $payload, string $secret, string $alg = 'HS256'): string
    {
        $header = ['typ' => 'JWT', 'alg' => $alg];
        $h = self::b64uEncode((string)json_encode($header));
        $p = self::b64uEncode((string)json_encode($payload));
        $sig = self::b64uEncode(self::sign($h . '.' . $p, $secret, $alg));
        return $h . '.' . $p . '.' . $sig;
    }

    /**
     * Verifiziert + dekodiert einen JWT. Liefert die Claims oder null bei Fehler.
     *
     * @return array<string,mixed>|null
     */
    public static function decode(string $token, string $secret): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }
        [$h, $p, $s] = $parts;
        $headerJson = self::b64uDecode($h);
        $payloadJson = self::b64uDecode($p);
        if ($headerJson === false || $payloadJson === false) {
            return null;
        }
        $header = json_decode($headerJson, true);
        $payload = json_decode($payloadJson, true);
        if (!is_array($header) || !is_array($payload)) {
            return null;
        }
        $alg = (string)($header['alg'] ?? 'HS256');
        try {
            $expected = self::b64uEncode(self::sign($h . '.' . $p, $secret, $alg));
        } catch (\Throwable) {
            return null;
        }
        if (!hash_equals($expected, $s)) {
            return null;
        }
        // Ablauf prüfen
        if (isset($payload['exp']) && is_numeric($payload['exp']) && (int)$payload['exp'] < time()) {
            return null;
        }
        return $payload;
    }

    private static function sign(string $data, string $secret, string $alg): string
    {
        return match (strtoupper($alg)) {
            'HS256' => hash_hmac('sha256', $data, $secret, true),
            'HS512' => hash_hmac('sha512', $data, $secret, true),
            default => throw new \RuntimeException("Unsupported JWT algorithm: {$alg}"),
        };
    }

    private static function b64uEncode(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    private static function b64uDecode(string $s): string|false
    {
        $pad = strlen($s) % 4;
        if ($pad) {
            $s .= str_repeat('=', 4 - $pad);
        }
        return base64_decode(strtr($s, '-_', '+/'), true);
    }
}
