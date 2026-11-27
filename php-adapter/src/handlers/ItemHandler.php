<?php
/**
 * ItemHandler – Artikel-/Publikationsliste
 *
 * Endpunkte:
 *   GET /item/grouped     → Alle Artikel gruppiert nach Kategorie
 *   GET /item/grouped_fk  → Nur Artikel der Kinderherzstiftung (FK-Kategorie)
 *
 * Datenquelle: data/items.json
 *
 * Format data/items.json (Array von Gruppen):
 * [
 *   {
 *     "category": "Allgemein",
 *     "items": [
 *       {
 *         "id": "B10-045",
 *         "name": "Herzratgeber",
 *         "price": 5.00,
 *         "shipping": 2.8,
 *         "description": "Kurzbeschreibung",
 *         "imagebase": "https://adapter-neu.herzstiftung.de/serverimages/cdn/B10-045",
 *         "downloadfile": ""
 *       }
 *     ]
 *   },
 *   {
 *     "category": "Kinderherzstiftung",
 *     "items": [ ... ]
 *   }
 * ]
 *
 * Sync-Hinweis:
 *   Die items.json kann manuell gepflegt oder per Drush-Skript aus den
 *   Drupal-Nodes (field_article_id, field_price, field_preview_image) befüllt werden.
 *   Beispiel-Skript: data/sync_items_from_drupal.php.example
 */
class ItemHandler
{
    private string $dataDir;
    private Logger $logger;

    // Kategoriename der FK-Gruppe (muss mit items.json übereinstimmen)
    private const FK_CATEGORY = 'Kinderherzstiftung';

    public function __construct(string $dataDir, Logger $logger)
    {
        $this->dataDir = $dataDir;
        $this->logger  = $logger;
    }

    // ─── GET /item/grouped ────────────────────────────────────────────────────

    /**
     * Gibt alle Artikel-Gruppen zurück.
     *
     * @param array $params (leer)
     */
    public function getGrouped(array $params): void
    {
        $this->logger->info('getGrouped aufgerufen');

        $groups = $this->loadItems();

        $this->logger->debug('getGrouped', [
            'gruppen' => count($groups),
            'items'   => array_sum(array_map(fn($g) => count($g['items']), $groups)),
        ]);

        $this->respond(200, $groups);
    }

    // ─── GET /item/grouped_fk ─────────────────────────────────────────────────

    /**
     * Gibt nur Artikel der Kinderherzstiftung-Kategorie zurück.
     *
     * @param array $params (leer)
     */
    public function getGroupedFK(array $params): void
    {
        $this->logger->info('getGroupedFK aufgerufen');

        $groups = $this->loadItems();

        // Nur FK-Kategorie filtern
        $fkGroups = array_values(array_filter(
            $groups,
            fn($group) => ($group['category'] ?? '') === self::FK_CATEGORY
        ));

        $this->logger->debug('getGroupedFK', [
            'gesamt_gruppen' => count($groups),
            'fk_gruppen'     => count($fkGroups),
            'fk_items'       => array_sum(array_map(fn($g) => count($g['items']), $fkGroups)),
        ]);

        $this->respond(200, $fkGroups);
    }

    // ─── Hilfsmethoden ────────────────────────────────────────────────────────

    /**
     * Lädt und cached items.json.
     * Gibt leeres Array zurück wenn Datei fehlt (mit Warning-Log).
     */
    private function loadItems(): array
    {
        static $cache = null;

        if ($cache !== null) {
            return $cache;
        }

        $file = $this->dataDir . '/items.json';

        if (!file_exists($file)) {
            $this->logger->warning('data/items.json nicht gefunden – leere Liste zurückgeben', [
                'pfad'    => $file,
                'hinweis' => 'Datei aus data/items.example.json kopieren und befüllen',
            ]);
            $cache = [];
            return $cache;
        }

        $json = file_get_contents($file);
        $data = json_decode($json, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->logger->error('data/items.json ist kein valides JSON', [
                'error' => json_last_error_msg(),
            ]);
            $cache = [];
            return $cache;
        }

        $this->logger->debug('items.json geladen', ['gruppen' => count($data)]);
        $cache = $data;
        return $cache;
    }

    private function respond(int $status, array $data): void
    {
        http_response_code($status);
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $this->logger->response($status);
    }
}
