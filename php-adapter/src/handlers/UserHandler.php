<?php
/**
 * UserHandler – Nutzerdetails per JWT-Token
 *
 * Endpunkt:
 *   GET /users/details
 *   Header: Authorization: Bearer <jwt>
 *
 * Das JWT enthält die Nutzerdaten (Payload). Die Spring-Boot-Implementierung
 * verifiziert das Token und liest Nutzerdaten aus einer Datenbank.
 *
 * Diese PHP-Implementierung:
 *   1. Dekodiert das JWT (und verifiziert optional die Signatur wenn jwt_secret gesetzt)
 *   2. Gibt die Nutzerdaten aus dem Payload als JSON zurück
 *   3. Füllt fehlende Felder mit Leer-Strings auf (Drupal erwartet alle Schlüssel)
 *
 * Response-Format:
 * {
 *   "firstname": "Maria", "lastname": "Muster", "email": "m@example.de",
 *   "salutation": "Frau", "title": "", "company": "", "department": "",
 *   "street": "Musterstr.", "housenumber": "1", "zipcode": "12345",
 *   "city": "Berlin", "country": "DE",
 *   "iban": "DE...", "bic": "...", "holder": ""
 * }
 *
 * Alle Felder, die im JWT-Payload nicht vorhanden sind, werden als "" zurückgegeben.
 * Damit funktioniert der Drupal-Code ohne null-Checks.
 */
class UserHandler
{
    private Auth   $auth;
    private Logger $logger;

    // Alle Felder die Drupal erwartet – fehlende werden mit "" aufgefüllt
    private const EXPECTED_FIELDS = [
        'firstname', 'lastname', 'email', 'salutation', 'title',
        'company', 'department',
        'street', 'housenumber', 'zipcode', 'city', 'country',
        'streetneu', 'housenumberneu', 'zipcodeneu', 'cityneu', 'countryneu',
        'iban', 'bic', 'holder', 'paymentmode', 'datenschutz',
    ];

    public function __construct(Auth $auth, Logger $logger)
    {
        $this->auth   = $auth;
        $this->logger = $logger;
    }

    // ─── GET /users/details ───────────────────────────────────────────────────

    /**
     * Gibt die Nutzerdaten aus dem JWT-Payload zurück.
     *
     * @param array $params (leer)
     */
    public function getDetails(array $params): void
    {
        $this->logger->info('getDetails aufgerufen');

        // Bearer-Token dekodieren
        $payload = $this->auth->decodeBearer();

        if ($payload === null) {
            $this->logger->warning('getDetails: Kein gültiger Bearer-Token');
            http_response_code(401);
            echo json_encode(['error' => 'Unauthorized – kein gültiger Bearer-Token']);
            $this->logger->response(401);
            return;
        }

        $this->logger->debug('getDetails: Token-Payload', [
            'sub'      => $payload->sub ?? 'n/a',
            'email'    => $payload->email ?? 'n/a',
            'has_name' => !empty($payload->firstname),
        ]);

        // Payload (stdClass) in Array konvertieren
        $payloadArray = (array) $payload;

        // Alle erwarteten Felder sicherstellen (fehlende → "")
        $user = [];
        foreach (self::EXPECTED_FIELDS as $field) {
            $user[$field] = $payloadArray[$field] ?? '';
        }

        // Standard-Country falls leer
        if (empty($user['country'])) {
            $user['country'] = 'DE';
        }

        $this->logger->debug('getDetails Antwort', [
            'firstname' => $user['firstname'],
            'lastname'  => $user['lastname'],
            'country'   => $user['country'],
        ]);

        $this->respond(200, $user);
    }

    // ─── Hilfsmethoden ────────────────────────────────────────────────────────

    private function respond(int $status, array $data): void
    {
        http_response_code($status);
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $this->logger->response($status);
    }
}
