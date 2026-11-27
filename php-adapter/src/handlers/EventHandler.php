<?php
/**
 * EventHandler – Veranstaltungen
 *
 * Endpunkte:
 *   GET /event/all               → Alle Veranstaltungen
 *   GET /event/plz?ort={ort}     → PLZ-Nummern für einen Ort (Geo-Suche)
 *   GET /event?location=&von=&bis= → Gefilterte Veranstaltungen
 *
 * Datenquelle: data/events.json
 *
 * Format data/events.json:
 * [
 *   {
 *     "event_id": "EVT-001",
 *     "title": "Herzwochen-Vortrag Frankfurt",
 *     "description": "...",
 *     "date": "15.11.2024",
 *     "date_end": "15.11.2024",
 *     "location": "Frankfurt am Main",
 *     "plz": "60311",
 *     "street": "Paulsplatz 1",
 *     "url": "https://..."
 *   }
 * ]
 *
 * PLZ-Geo-Suche:
 *   Der Drupal-Code (oss_liste) nutzt ogdbPLZnearby() um PLZ-Codes im Umkreis
 *   von 45 km zu finden und fragt dann die Events nach PLZ-Liste ab.
 *   GET /event/plz gibt alle PLZ zurück, die zum Ort passen.
 *   Für Stage: einfache Substring-Suche im Ortsnamen der events.json.
 */
class EventHandler
{
    private string $dataDir;
    private Logger $logger;

    public function __construct(string $dataDir, Logger $logger)
    {
        $this->dataDir = $dataDir;
        $this->logger  = $logger;
    }

    // ─── GET /event/all ───────────────────────────────────────────────────────

    /**
     * Gibt alle Veranstaltungen zurück.
     *
     * @param array $params (leer)
     */
    public function getAll(array $params): void
    {
        $this->logger->info('getAll aufgerufen');

        $events = $this->loadEvents();

        $this->logger->debug('getAll', ['events' => count($events)]);
        $this->respond(200, $events);
    }

    // ─── GET /event/plz?ort={ort} ─────────────────────────────────────────────

    /**
     * Gibt alle PLZ-Codes zurück, deren Ort den Suchbegriff enthält.
     *
     * Der Drupal-Code nutzt diese PLZ-Liste anschließend um Events zu filtern.
     * Original-Implementierung: SQL-Abfrage gegen PostCode-Tabelle.
     * Diese Implementierung: Suche in den Event-Daten nach Ortsübereinstimmung.
     *
     * Response-Format: Array von PLZ-Strings ["60311", "60313", ...]
     *
     * @param array $params (leer – Ort kommt aus Query-String)
     */
    public function getPLZ(array $params): void
    {
        $ort = trim($_GET['ort'] ?? '');
        $this->logger->info('getPLZ aufgerufen', ['ort' => $ort]);

        if (empty($ort)) {
            $this->logger->warning('getPLZ: ?ort fehlt');
            $this->respond(400, ['error' => 'Parameter ort fehlt']);
            return;
        }

        $events = $this->loadEvents();

        // PLZ aller Veranstaltungen sammeln, deren Ort den Suchbegriff enthält
        $plzList = [];
        foreach ($events as $event) {
            $eventLocation = $event['location'] ?? '';
            if (stripos($eventLocation, $ort) !== false) {
                $plz = $event['plz'] ?? '';
                if ($plz && !in_array($plz, $plzList, true)) {
                    $plzList[] = $plz;
                }
            }
        }

        $this->logger->debug('getPLZ Ergebnis', ['ort' => $ort, 'plz_count' => count($plzList)]);
        $this->respond(200, $plzList);
    }

    // ─── GET /event ───────────────────────────────────────────────────────────

    /**
     * Gibt gefilterte Veranstaltungen zurück.
     *
     * Query-Parameter:
     *   location  – Filtert nach Ort (Substring, case-insensitive)
     *   plz       – Filtert nach PLZ (exakt oder kommagetrennte Liste)
     *   von       – Startdatum im Format dd.mm.yyyy
     *   bis       – Enddatum im Format dd.mm.yyyy
     *   op        – Kontext-Flag (z. B. "liste"), wird nur geloggt
     *
     * @param array $params (leer)
     */
    public function getFiltered(array $params): void
    {
        $location = trim($_GET['location'] ?? '');
        $plzParam = trim($_GET['plz']      ?? '');
        $von      = trim($_GET['von']      ?? '');
        $bis      = trim($_GET['bis']      ?? '');
        $op       = trim($_GET['op']       ?? '');

        $this->logger->info('getFiltered aufgerufen', [
            'location' => $location,
            'plz'      => $plzParam,
            'von'      => $von,
            'bis'      => $bis,
            'op'       => $op,
        ]);

        $events = $this->loadEvents();

        // Datumsbereich normalisieren (dd.mm.yyyy → DateTime)
        $vonDate = $this->parseDate($von);
        $bisDate = $this->parseDate($bis);

        // PLZ-Filterliste aufbauen
        $plzFilter = !empty($plzParam)
            ? array_map('trim', explode(',', $plzParam))
            : [];

        $filtered = array_values(array_filter($events, function (array $event) use (
            $location, $plzFilter, $vonDate, $bisDate
        ): bool {
            // Ortsfilter
            if ($location && stripos($event['location'] ?? '', $location) === false) {
                return false;
            }

            // PLZ-Filter
            if ($plzFilter && !in_array($event['plz'] ?? '', $plzFilter, true)) {
                return false;
            }

            // Datumsfilter (Event-Datum muss im Bereich liegen)
            $eventDate = $this->parseDate($event['date'] ?? '');
            if ($eventDate) {
                if ($vonDate && $eventDate < $vonDate) {
                    return false;
                }
                if ($bisDate && $eventDate > $bisDate) {
                    return false;
                }
            }

            return true;
        }));

        $this->logger->debug('getFiltered Ergebnis', [
            'gesamt'    => count($events),
            'gefiltert' => count($filtered),
        ]);

        $this->respond(200, $filtered);
    }

    // ─── Hilfsmethoden ────────────────────────────────────────────────────────

    /** Lädt und cached events.json */
    private function loadEvents(): array
    {
        static $cache = null;

        if ($cache !== null) {
            return $cache;
        }

        $file = $this->dataDir . '/events.json';

        if (!file_exists($file)) {
            $this->logger->warning('data/events.json nicht gefunden', [
                'pfad'    => $file,
                'hinweis' => 'Datei aus data/events.example.json kopieren und befüllen',
            ]);
            $cache = [];
            return $cache;
        }

        $json = file_get_contents($file);
        $data = json_decode($json, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->logger->error('data/events.json ist kein valides JSON', [
                'error' => json_last_error_msg(),
            ]);
            $cache = [];
            return $cache;
        }

        $this->logger->debug('events.json geladen', ['events' => count($data)]);
        $cache = $data;
        return $cache;
    }

    /**
     * Parst ein Datum im Format dd.mm.yyyy in ein DateTime-Objekt.
     * Gibt null zurück bei leerem oder ungültigem String.
     */
    private function parseDate(string $date): ?\DateTimeImmutable
    {
        if (empty($date)) {
            return null;
        }
        $dt = \DateTimeImmutable::createFromFormat('d.m.Y', $date);
        if ($dt === false) {
            $this->logger->warning('Ungültiges Datumsformat', ['date' => $date]);
            return null;
        }
        return $dt;
    }

    private function respond(int $status, array $data): void
    {
        http_response_code($status);
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $this->logger->response($status);
    }
}
