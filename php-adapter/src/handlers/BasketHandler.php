<?php
/**
 * BasketHandler – Warenkorb-Operationen
 *
 * Implementiert alle /basket/* Endpunkte 1:1 wie vom Spring-Boot-Adapter erwartet.
 *
 * Wichtig: Der Drupal-Code nutzt größtenteils GET-Requests für schreibende
 * Operationen (push, modify, remove). Das ist ungewöhnliches REST-Design,
 * aber wir bilden es exakt so ab, damit kein Drupal-Code geändert werden muss.
 *
 * Datenbankschema (siehe schema.sql):
 *   shopping_sessions (sid, created_at, user_data, completed, completed_at)
 *   basket_items (row_id, session_id, item_id, name, amount, price,
 *                 shipping, description, imagebase, downloadfile, created_at)
 *
 * Response-Format GET /basket/{sid}:
 *   {"items": [{
 *     "row_id":1, "item_id":"B10-045", "name":"Herzratgeber",
 *     "amount":2, "price":5.00, "shipping":2.8,
 *     "description":"...", "imagebase":"...", "downloadfile":""
 *   }]}
 */
class BasketHandler
{
    private Database      $db;
    private Logger        $logger;
    private ?Auth         $auth;    // Nur für completeOrder benötigt
    private ?MailHandler  $mailer;  // Nur für completeOrder benötigt

    public function __construct(Database $db, /* Auth|Logger */ $authOrLogger, Logger $logger = null, MailHandler $mailer = null)
    {
        $this->db     = $db;
        $this->mailer = $mailer;

        // Flexibler Konstruktor: mit oder ohne Auth-Instanz aufrufbar
        if ($authOrLogger instanceof Auth) {
            $this->auth   = $authOrLogger;
            $this->logger = $logger;
        } else {
            $this->auth   = null;
            $this->logger = $authOrLogger;
        }
    }

    // ─── GET /basket/{sid} ────────────────────────────────────────────────────

    /**
     * Lädt alle Artikel eines Warenkorbs und gibt sie als JSON zurück.
     *
     * @param array $params ['sid' => '...']
     */
    public function getBasket(array $params): void
    {
        $sid = $params['sid'];
        $this->logger->info('getBasket', ['sid' => $sid]);

        // Session sicherstellen
        $this->ensureSession($sid);

        $items = $this->db->fetchAll(
            'SELECT row_id, item_id, name, amount, price, shipping,
                    description, imagebase, downloadfile
             FROM   php_adapter_basket_items
             WHERE  session_id = ?
             ORDER  BY created_at ASC',
            [$sid]
        );

        // Numerische Felder casten (PDO liefert alles als String)
        $items = array_map([$this, 'castItem'], $items);

        $this->logger->debug('getBasket Ergebnis', ['sid' => $sid, 'count' => count($items)]);
        $this->respond(200, ['items' => $items]);
    }

    // ─── GET /basket/{sid}/push/{itemId}/{image} ──────────────────────────────

    /**
     * Fügt einen Artikel zum Warenkorb hinzu oder erhöht dessen Menge um 1
     * wenn er bereits vorhanden ist.
     *
     * Artikeldetails (Name, Preis, Versand) werden aus data/items.json geladen.
     * Sind sie dort nicht vorhanden, werden Fallback-Werte verwendet.
     *
     * @param array $params ['sid'=>'...', 'itemId'=>'...', 'image'=>'...']
     */
    public function pushItem(array $params): void
    {
        $sid    = $params['sid'];
        $itemId = $params['itemId'];
        $image  = $params['image'] ?? '';

        $this->logger->info('pushItem', ['sid' => $sid, 'itemId' => $itemId, 'image' => $image]);

        $this->ensureSession($sid);

        // Prüfen ob Artikel bereits im Warenkorb
        $existing = $this->db->fetchOne(
            'SELECT row_id, amount FROM php_adapter_basket_items WHERE session_id = ? AND item_id = ?',
            [$sid, $itemId]
        );

        if ($existing) {
            // Bereits vorhanden → Menge +1
            $this->logger->debug('Artikel bereits vorhanden, Menge erhöhen', [
                'row_id'     => $existing['row_id'],
                'old_amount' => $existing['amount'],
            ]);
            $this->db->execute(
                'UPDATE php_adapter_basket_items SET amount = amount + 1 WHERE row_id = ?',
                [$existing['row_id']]
            );
        } else {
            // Neu → Artikeldetails aus Datei laden und INSERT
            $itemData = $this->loadItemData($itemId);

            $this->logger->debug('Neuer Artikel', ['item_id' => $itemId, 'data_found' => $itemData !== null]);

            $this->db->execute(
                'INSERT INTO php_adapter_basket_items
                    (session_id, item_id, name, amount, price, shipping, description, imagebase, downloadfile)
                 VALUES (?, ?, ?, 1, ?, ?, ?, ?, ?)',
                [
                    $sid,
                    $itemId,
                    $itemData['name']        ?? $itemId,
                    (float) ($itemData['price']    ?? 0),
                    (float) ($itemData['shipping'] ?? 0),
                    $itemData['description'] ?? '',
                    $image ?: ($itemData['imagebase'] ?? ''),
                    $itemData['downloadfile'] ?? '',
                ]
            );
            $this->logger->debug('Artikel eingefügt', ['new_row_id' => $this->db->lastInsertId()]);
        }

        $this->respond(200, ['status' => 'ok', 'item_id' => $itemId]);
    }

    // ─── GET /basket/modify/{rowId}/plus ─────────────────────────────────────

    /** Erhöht die Menge eines Artikels um 1. */
    public function modifyPlus(array $params): void
    {
        $rowId = (int) $params['rowId'];
        $this->logger->info('modifyPlus', ['row_id' => $rowId]);

        $affected = $this->db->execute(
            'UPDATE php_adapter_basket_items SET amount = amount + 1 WHERE row_id = ?',
            [$rowId]
        );

        $this->logger->debug('modifyPlus', ['affected' => $affected]);
        $this->respond(200, ['status' => 'ok', 'row_id' => $rowId]);
    }

    // ─── GET /basket/modify/{rowId}/minus ────────────────────────────────────

    /**
     * Reduziert die Menge eines Artikels um 1.
     * Mindestmenge ist 1 – der Artikel wird nie auf 0 gesetzt (nur via remove).
     */
    public function modifyMinus(array $params): void
    {
        $rowId = (int) $params['rowId'];
        $this->logger->info('modifyMinus', ['row_id' => $rowId]);

        // Aktuelle Menge prüfen
        $row = $this->db->fetchOne('SELECT amount FROM php_adapter_basket_items WHERE row_id = ?', [$rowId]);

        if (!$row) {
            $this->logger->warning('modifyMinus: Artikel nicht gefunden', ['row_id' => $rowId]);
            $this->respond(404, ['error' => 'Artikel nicht gefunden']);
            return;
        }

        if ((int) $row['amount'] <= 1) {
            $this->logger->debug('modifyMinus: Mindestmenge erreicht, keine Änderung', ['row_id' => $rowId]);
            $this->respond(200, ['status' => 'ok', 'row_id' => $rowId, 'amount' => 1]);
            return;
        }

        $this->db->execute(
            'UPDATE php_adapter_basket_items SET amount = amount - 1 WHERE row_id = ?',
            [$rowId]
        );

        $this->respond(200, ['status' => 'ok', 'row_id' => $rowId]);
    }

    // ─── GET /basket/modify/{rowId}/amount/{n} ───────────────────────────────

    /** Setzt die Menge eines Artikels auf einen bestimmten Wert (min. 1). */
    public function modifyAmount(array $params): void
    {
        $rowId  = (int) $params['rowId'];
        $amount = max(1, (int) $params['n']);

        $this->logger->info('modifyAmount', ['row_id' => $rowId, 'amount' => $amount]);

        $affected = $this->db->execute(
            'UPDATE php_adapter_basket_items SET amount = ? WHERE row_id = ?',
            [$amount, $rowId]
        );

        $this->logger->debug('modifyAmount', ['affected' => $affected]);
        $this->respond(200, ['status' => 'ok', 'row_id' => $rowId, 'amount' => $amount]);
    }

    // ─── GET /basket/remove/{rowId} ──────────────────────────────────────────

    /** Entfernt einen Artikel vollständig aus dem Warenkorb. */
    public function removeItem(array $params): void
    {
        $rowId = (int) $params['rowId'];
        $this->logger->info('removeItem', ['row_id' => $rowId]);

        $affected = $this->db->execute(
            'DELETE FROM php_adapter_basket_items WHERE row_id = ?',
            [$rowId]
        );

        $this->logger->debug('removeItem', ['affected' => $affected]);
        $this->respond(200, ['status' => 'ok', 'row_id' => $rowId, 'deleted' => $affected > 0]);
    }

    // ─── GET /basket/{sid}/complete ───────────────────────────────────────────

    /**
     * Schließt eine Bestellung ab.
     *
     * Erfordert Basic-Auth (goldland:123456 – konfigurierbar in config.php).
     * Markiert Session als completed und löscht die Warenkorb-Artikel.
     *
     * @param array $params ['sid' => '...']
     */
    public function completeOrder(array $params): void
    {
        $sid = $params['sid'];
        $this->logger->info('completeOrder', ['sid' => $sid]);

        // Basic-Auth pflicht
        if ($this->auth === null || !$this->auth->validateBasic()) {
            $this->logger->warning('completeOrder: Unauthorized', ['sid' => $sid]);
            header('WWW-Authenticate: Basic realm="PHP-Adapter"');
            $this->respond(401, ['error' => 'Unauthorized']);
            return;
        }

        // Session prüfen
        $session = $this->db->fetchOne(
            'SELECT sid, completed FROM php_adapter_sessions WHERE sid = ?',
            [$sid]
        );

        if (!$session) {
            $this->logger->warning('completeOrder: Session nicht gefunden', ['sid' => $sid]);
            $this->respond(404, ['error' => 'Session nicht gefunden']);
            return;
        }

        if ($session['completed']) {
            $this->logger->info('completeOrder: Session bereits abgeschlossen', ['sid' => $sid]);
            $this->respond(200, ['status' => 'already_completed', 'sid' => $sid]);
            return;
        }

        // Bestellung als completed markieren
        $this->db->execute(
            'UPDATE php_adapter_sessions SET completed = 1, completed_at = NOW() WHERE sid = ?',
            [$sid]
        );

        // Bestätigungsmails versenden – vor dem Löschen der Artikel, damit
        // MailHandler noch auf php_adapter_basket_items zugreifen kann.
        $mailOk = false;
        if ($this->mailer !== null) {
            $mailOk = $this->mailer->sendOrderConfirmation($sid);
            $this->logger->info('completeOrder: Mailversand', ['sid' => $sid, 'ok' => $mailOk]);
        } else {
            $this->logger->warning('completeOrder: Kein MailHandler konfiguriert', ['sid' => $sid]);
        }

        // Artikel aus dem aktiven Warenkorb entfernen (Session-Daten bleiben für Archiv)
        $deleted = $this->db->execute(
            'DELETE FROM php_adapter_basket_items WHERE session_id = ?',
            [$sid]
        );

        $this->logger->info('completeOrder erfolgreich', ['sid' => $sid, 'deleted_items' => $deleted]);
        $this->respond(200, ['status' => 'completed', 'sid' => $sid, 'mail_sent' => $mailOk]);
    }

    // ─── Hilfsmethoden ────────────────────────────────────────────────────────

    /**
     * Stellt sicher dass eine Shopping-Session in der DB existiert.
     * Legt sie ggf. an (silent – kein Fehler wenn bereits vorhanden).
     */
    private function ensureSession(string $sid): void
    {
        $existing = $this->db->fetchOne(
            'SELECT sid FROM php_adapter_sessions WHERE sid = ?',
            [$sid]
        );

        if (!$existing) {
            $this->logger->debug('ensureSession: Session wird angelegt', ['sid' => $sid]);
            $this->db->execute(
                'INSERT IGNORE INTO php_adapter_sessions (sid) VALUES (?)',
                [$sid]
            );
        }
    }

    /**
     * Lädt Artikeldetails aus data/items.json anhand der item_id.
     * Gibt null zurück wenn der Artikel nicht gefunden wird.
     */
    private function loadItemData(string $itemId): ?array
    {
        static $allItems = null;

        if ($allItems === null) {
            $file = dirname(__DIR__, 2) . '/data/items.json';
            if (!file_exists($file)) {
                $this->logger->warning('data/items.json nicht gefunden', ['file' => $file]);
                $allItems = [];
                return null;
            }
            $allItems = json_decode(file_get_contents($file), true) ?? [];
        }

        // Suche über alle Gruppen
        foreach ($allItems as $group) {
            foreach ($group['items'] ?? [] as $item) {
                if (($item['id'] ?? '') === $itemId) {
                    return $item;
                }
            }
        }

        $this->logger->warning('Artikel nicht in items.json gefunden', ['item_id' => $itemId]);
        return null;
    }

    /** Castet PDO-String-Werte auf korrekte PHP-Typen */
    private function castItem(array $row): array
    {
        $row['row_id']  = (int)   $row['row_id'];
        $row['amount']  = (int)   $row['amount'];
        $row['price']   = (float) $row['price'];
        $row['shipping']= (float) $row['shipping'];
        return $row;
    }

    /** Gibt JSON-Response aus und setzt HTTP-Statuscode */
    private function respond(int $status, array $data): void
    {
        http_response_code($status);
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $this->logger->response($status);
    }
}
