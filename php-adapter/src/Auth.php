<?php
/**
 * Auth – HTTP-Authentifizierung
 *
 * Zwei Mechanismen werden vom Drupal-Code verwendet:
 *
 * 1. Basic-Auth (goldland:123456) für GET /basket/{sid}/complete
 *    → validateBasic() prüft Authorization: Basic … Header
 *
 * 2. Bearer-JWT für GET /users/details
 *    → decodeBearer() extrahiert und dekodiert den Token.
 *    → Mit jwt_secret in config.php wird auch die Signatur verifiziert.
 *      Leer lassen = nur Decode (für Stage-Tests ausreichend).
 *
 * Der JWT-Payload wird als stdClass-Objekt zurückgegeben und enthält
 * typischerweise: sub, exp, firstname, lastname, email, salutation, …
 */
class Auth
{
    private array  $config;
    private Logger $logger;

    public function __construct(array $config, Logger $logger)
    {
        $this->config = $config;
        $this->logger = $logger;
    }

    // ─── Basic-Auth ───────────────────────────────────────────────────────────

    /**
     * Prüft den Authorization: Basic … Header gegen die konfigurierten Credentials.
     *
     * @return bool true wenn Credentials korrekt, sonst false
     */
    public function validateBasic(): bool
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';

        if (!str_starts_with($header, 'Basic ')) {
            // PHP hinter Apache: manchmal als PHP_AUTH_* übergeben
            $user = $_SERVER['PHP_AUTH_USER'] ?? '';
            $pass = $_SERVER['PHP_AUTH_PW']   ?? '';
        } else {
            $decoded = base64_decode(substr($header, 6));
            [$user, $pass] = explode(':', $decoded, 2) + ['', ''];
        }

        $valid = $user === $this->config['basic_user']
              && $pass === $this->config['basic_password'];

        $this->logger->debug('Basic-Auth', [
            'user'  => $user,
            'valid' => $valid,
        ]);

        return $valid;
    }

    // ─── Bearer JWT ───────────────────────────────────────────────────────────

    /**
     * Liest den Bearer-Token aus dem Authorization-Header und dekodiert ihn.
     *
     * @return object|null Payload-Objekt oder null bei ungültigem/fehlendem Token
     */
    public function decodeBearer(): ?object
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';

        if (!str_starts_with($header, 'Bearer ')) {
            $this->logger->warning('Bearer-Token fehlt im Authorization-Header');
            return null;
        }

        $token = trim(substr($header, 7));
        return $this->decodeJwt($token);
    }

    /**
     * Dekodiert einen JWT-Token (Header.Payload.Signature).
     *
     * Wenn jwt_secret konfiguriert ist, wird die HMAC-SHA256-Signatur verifiziert.
     * Andernfalls wird der Payload nur dekodiert (Stage-Modus).
     *
     * @param  string      $token Kompakter JWT-String
     * @return object|null Payload als stdClass oder null bei Fehler
     */
    public function decodeJwt(string $token): ?object
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            $this->logger->warning('Ungültiges JWT-Format (erwartet 3 Teile)', ['parts' => count($parts)]);
            return null;
        }

        [$headerB64, $payloadB64, $signatureB64] = $parts;

        // Signatur prüfen wenn Secret konfiguriert
        if (!empty($this->config['jwt_secret'])) {
            $expectedSig = base64_encode(hash_hmac(
                'sha256',
                $headerB64 . '.' . $payloadB64,
                $this->config['jwt_secret'],
                true
            ));

            // URL-safe Base64 für Vergleich normalisieren
            $expectedSig = rtrim(strtr($expectedSig, '+/', '-_'), '=');

            if (!hash_equals($expectedSig, $signatureB64)) {
                $this->logger->warning('JWT-Signatur ungültig');
                return null;
            }
            $this->logger->debug('JWT-Signatur verifiziert');
        } else {
            $this->logger->debug('JWT-Signaturprüfung übersprungen (kein Secret konfiguriert)');
        }

        // Payload dekodieren (URL-safe Base64 → JSON → Objekt)
        $json    = base64_decode(strtr($payloadB64, '-_', '+/') . str_repeat('=', 3));
        $payload = json_decode($json);

        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->logger->error('JWT-Payload ist kein valides JSON', ['error' => json_last_error_msg()]);
            return null;
        }

        // Ablaufdatum prüfen
        if (!empty($payload->exp) && time() > $payload->exp) {
            $this->logger->warning('JWT abgelaufen', [
                'exp'  => date('Y-m-d H:i:s', $payload->exp),
                'now'  => date('Y-m-d H:i:s'),
            ]);
            return null;
        }

        $this->logger->debug('JWT dekodiert', [
            'sub'      => $payload->sub ?? 'n/a',
            'exp'      => isset($payload->exp) ? date('Y-m-d H:i:s', $payload->exp) : 'n/a',
            'has_name' => !empty($payload->firstname),
        ]);

        return $payload;
    }
}
