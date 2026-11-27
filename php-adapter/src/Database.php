<?php
/**
 * Database – Dünner PDO-Wrapper mit Debug-Logging
 *
 * Kapselt die PDO-Verbindung und gibt bei jedem Query eine Log-Zeile aus,
 * die SQL-Statement und Bindings enthält. Das macht Datenbankprobleme auf
 * Stage sofort sichtbar, ohne in den MySQL-Query-Log schauen zu müssen.
 *
 * Verwendung:
 *   $db  = new Database($config['db'], $logger);
 *   $row = $db->fetchOne('SELECT * FROM php_adapter_basket_items WHERE row_id = ?', [$id]);
 *   $db->execute('DELETE FROM php_adapter_basket_items WHERE row_id = ?', [$id]);
 */
class Database
{
    private PDO    $pdo;
    private Logger $logger;

    public function __construct(array $config, Logger $logger)
    {
        $this->logger = $logger;

        try {
            $this->pdo = new PDO(
                $config['dsn'],
                $config['user'],
                $config['password'],
                $config['options']
            );
            $this->logger->debug('DB-Verbindung hergestellt', ['dsn' => $config['dsn']]);
        } catch (PDOException $e) {
            $this->logger->error('DB-Verbindung fehlgeschlagen', ['error' => $e->getMessage()]);
            // Fehler nach oben weiterreichen – wird von index.php als 500 behandelt
            throw $e;
        }
    }

    // ─── Query-Methoden ───────────────────────────────────────────────────────

    /**
     * Führt einen SELECT aus und gibt alle Zeilen zurück.
     *
     * @param  string $sql      Prepared-Statement mit ? oder :name Platzhaltern
     * @param  array  $bindings Werte für die Platzhalter
     * @return array            Alle Zeilen als assoziative Arrays
     */
    public function fetchAll(string $sql, array $bindings = []): array
    {
        $stmt = $this->prepare($sql, $bindings);
        $result = $stmt->fetchAll();
        $this->logger->debug('fetchAll', ['rows' => count($result), 'sql' => $this->compact($sql)]);
        return $result;
    }

    /**
     * Führt einen SELECT aus und gibt die erste Zeile zurück (oder null).
     */
    public function fetchOne(string $sql, array $bindings = []): ?array
    {
        $stmt   = $this->prepare($sql, $bindings);
        $result = $stmt->fetch() ?: null;
        $this->logger->debug('fetchOne', ['found' => $result !== null, 'sql' => $this->compact($sql)]);
        return $result;
    }

    /**
     * Führt INSERT / UPDATE / DELETE aus und gibt die Anzahl betroffener Zeilen zurück.
     */
    public function execute(string $sql, array $bindings = []): int
    {
        $stmt   = $this->prepare($sql, $bindings);
        $count  = $stmt->rowCount();
        $this->logger->debug('execute', ['affected' => $count, 'sql' => $this->compact($sql)]);
        return $count;
    }

    /**
     * Gibt die zuletzt eingefügte Auto-Increment-ID zurück.
     */
    public function lastInsertId(): int
    {
        return (int) $this->pdo->lastInsertId();
    }

    // ─── Interne Hilfsmethoden ────────────────────────────────────────────────

    /** Bereitet Statement vor, führt es aus und gibt das Statement zurück. */
    private function prepare(string $sql, array $bindings): PDOStatement
    {
        $this->logger->debug('SQL', ['query' => $this->compact($sql), 'bindings' => $bindings]);
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($bindings);
            return $stmt;
        } catch (PDOException $e) {
            $this->logger->error('SQL-Fehler', [
                'error'    => $e->getMessage(),
                'sql'      => $sql,
                'bindings' => $bindings,
            ]);
            throw $e;
        }
    }

    /** Kürzt langes SQL für kompakte Log-Ausgabe */
    private function compact(string $sql): string
    {
        return preg_replace('/\s+/', ' ', trim($sql));
    }
}
