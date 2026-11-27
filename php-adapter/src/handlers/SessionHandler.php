<?php
/**
 * SessionHandler – Shopping-Session-Verwaltung
 *
 * Verwaltet die Shopping-Sessions, die Drupal per SID (uniqid) anlegt.
 * Eine Session verbindet den Warenkorb mit den Nutzerdaten aus dem Checkout.
 *
 * Endpunkte:
 *
 *   POST /shoppingsession/startsession
 *     Body: Plain-Text SID-String (kein JSON!)
 *     → Legt Session an oder gibt 200 zurück wenn schon vorhanden
 *
 *   GET  /shoppingsession?sessionid={sid}
 *     → Gibt Session-Daten zurück (sessionid + user-Objekt)
 *
 *   POST /shoppingsession_v3
 *     Body: JSON { "sessionid": "...", "user": { salutation, title, firstname, ... } }
 *     → Speichert vollständige Nutzer-/Adressdaten zur Session
 *
 * Datenbankschema:
 *   shopping_sessions.user_data JSON-Spalte speichert das komplette user-Objekt
 */
class ShoppingSessionHandler
{
    private Database $db;
    private Logger   $logger;

    public function __construct(Database $db, Logger $logger)
    {
        $this->db     = $db;
        $this->logger = $logger;
    }

    // ─── POST /shoppingsession/startsession ───────────────────────────────────

    /**
     * Legt eine neue Shopping-Session an.
     *
     * Der Drupal-Code schickt die SID als reinen Text im Request-Body
     * (nicht als JSON). Wir lesen beides – damit es auch mit JSON-Clients funktioniert.
     *
     * @param array $params (leer – keine URL-Parameter)
     */
    public function startSession(array $params): void
    {
        // Body einlesen: erwartet plain-text SID oder {"sid":"..."} JSON
        $body = file_get_contents('php://input');
        $body = trim($body);

        $this->logger->info('startSession', ['body_length' => strlen($body)]);
        $this->logger->debug('startSession raw body', ['body' => substr($body, 0, 200)]);

        // Flexibel: JSON oder Plain-Text
        if (str_starts_with($body, '{')) {
            $data = json_decode($body, true);
            $sid  = $data['sid'] ?? $data['sessionid'] ?? null;
        } else {
            // Plain-Text: der Body IST die SID (Drupal-Verhalten)
            $sid = $body;
        }

        if (empty($sid)) {
            $this->logger->warning('startSession: Keine SID im Body');
            $this->respond(400, ['error' => 'SID fehlt im Body']);
            return;
        }

        $this->logger->debug('startSession SID', ['sid' => $sid]);

        // INSERT IGNORE: kein Fehler wenn Session bereits existiert
        $this->db->execute(
            'INSERT IGNORE INTO php_adapter_sessions (sid) VALUES (?)',
            [$sid]
        );

        $isNew = $this->db->lastInsertId() > 0;
        $this->logger->info('startSession', ['sid' => $sid, 'new' => $isNew]);

        $this->respond(200, [
            'status'    => $isNew ? 'created' : 'exists',
            'sessionid' => $sid,
        ]);
    }

    // ─── GET /shoppingsession?sessionid={sid} ────────────────────────────────

    /**
     * Gibt die gespeicherten Session-Daten zurück.
     *
     * Response-Format:
     * {
     *   "sessionid": "...",
     *   "user": { "firstname": "...", "lastname": "...", ... }
     * }
     *
     * @param array $params (leer – SID kommt aus Query-String)
     */
    public function getSession(array $params): void
    {
        $sid = $_GET['sessionid'] ?? null;

        $this->logger->info('getSession', ['sid' => $sid]);

        if (empty($sid)) {
            $this->logger->warning('getSession: ?sessionid fehlt');
            $this->respond(400, ['error' => 'Parameter sessionid fehlt']);
            return;
        }

        $row = $this->db->fetchOne(
            'SELECT sid, user_data, completed, completed_at FROM php_adapter_sessions WHERE sid = ?',
            [$sid]
        );

        if (!$row) {
            $this->logger->warning('getSession: Session nicht gefunden', ['sid' => $sid]);
            $this->respond(404, ['error' => 'Session nicht gefunden']);
            return;
        }

        $userData = [];
        if (!empty($row['user_data'])) {
            $userData = json_decode($row['user_data'], true) ?? [];
        }

        $this->logger->debug('getSession Ergebnis', [
            'sid'       => $sid,
            'has_user'  => !empty($userData),
            'completed' => (bool) $row['completed'],
        ]);

        $this->respond(200, [
            'sessionid'    => $row['sid'],
            'user'         => $userData,
            'completed'    => (bool) $row['completed'],
            'completed_at' => $row['completed_at'],
        ]);
    }

    // ─── POST /shoppingsession_v3 ─────────────────────────────────────────────

    /**
     * Speichert vollständige Nutzer- und Adressdaten zur Session.
     *
     * Wird von oss_checkout aufgerufen wenn der Nutzer die Zusammenfassung
     * bestätigt. Enthält alle Adress-, Zahlungs- und Datenschutz-Felder.
     *
     * Erwarteter Body (JSON):
     * {
     *   "sessionid": "abc123",
     *   "user": {
     *     "salutation": "Frau", "title": "Dr.", "firstname": "Maria",
     *     "lastname": "Muster", "street": "Musterstr.", "housenumber": "1",
     *     "zipcode": "12345", "city": "Berlin", "country": "DE",
     *     "streetneu": "", "housenumberneu": "", "zipcodeneu": "", "cityneu": "",
     *     "countryneu": "", "company": "", "department": "", "email": "...",
     *     "paymentmode": "Lastschrift", "iban": "DE...", "bic": "...",
     *     "holder": "...", "datenschutz": "true"
     *   }
     * }
     *
     * @param array $params (leer)
     */
    public function storeSessionV3(array $params): void
    {
        $body = file_get_contents('php://input');
        $data = json_decode($body, true);

        $this->logger->info('storeSessionV3', ['body_length' => strlen($body)]);

        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->logger->error('storeSessionV3: Ungültiges JSON', ['error' => json_last_error_msg()]);
            $this->respond(400, ['error' => 'Ungültiges JSON']);
            return;
        }

        $sid      = $data['sessionid'] ?? null;
        $userData = $data['user']      ?? [];

        if (empty($sid)) {
            $this->logger->warning('storeSessionV3: sessionid fehlt');
            $this->respond(400, ['error' => 'sessionid fehlt']);
            return;
        }

        $this->logger->debug('storeSessionV3 Nutzerdaten', [
            'sid'         => $sid,
            'firstname'   => $userData['firstname'] ?? 'n/a',
            'lastname'    => $userData['lastname']  ?? 'n/a',
            'email'       => $userData['email']     ?? 'n/a',
            'paymentmode' => $userData['paymentmode'] ?? 'n/a',
            'country'     => $userData['country']   ?? 'n/a',
        ]);

        // IBAN im Log maskieren (DSGVO)
        if (!empty($userData['iban'])) {
            $iban = $userData['iban'];
            $this->logger->debug('storeSessionV3 IBAN', [
                'iban_masked' => substr($iban, 0, 4) . str_repeat('*', max(0, strlen($iban) - 4)),
            ]);
        }

        // Session anlegen falls noch nicht vorhanden
        $this->db->execute(
            'INSERT IGNORE INTO php_adapter_sessions (sid) VALUES (?)',
            [$sid]
        );

        // Nutzerdaten als JSON speichern
        $this->db->execute(
            'UPDATE php_adapter_sessions SET user_data = ?, updated_at = NOW() WHERE sid = ?',
            [json_encode($userData, JSON_UNESCAPED_UNICODE), $sid]
        );

        $this->logger->info('storeSessionV3 gespeichert', ['sid' => $sid]);
        $this->respond(200, ['status' => 'ok', 'sessionid' => $sid]);
    }

    // ─── Hilfsmethoden ────────────────────────────────────────────────────────

    private function respond(int $status, array $data): void
    {
        http_response_code($status);
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $this->logger->response($status);
    }
}
