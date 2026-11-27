<?php
declare(strict_types=1);

/**
 * Offline-Existenzpruefung fuer Strassen je Postleitzahl.
 *
 * Reiner PHP-Datei-Index – KEINE PHP-Erweiterung (kein SQLite/PDO) noetig,
 * laeuft daher in jeder Hosting-Umgebung.
 *
 * Datenbasis: OpenPLZ API / OpenStreetMap (streets.updated.csv), aufbereitet mit
 * tools/build_streets.php zu:
 *   data/streets.dat      – je PLZ ein Block, Zeilen "key<TAB>Name"
 *   data/streets.pos.php   – return ['PLZ' => [offset, length], ...]
 *
 *   key = normalisierter Vergleichsschluessel (siehe normalizeKey)
 */
final class StreetRepository
{
    private string $datPath;
    /** @var array<string, array{0:int,1:int}> PLZ => [offset, length] */
    private array $pos;

    /** Reine PHP-Loesung – immer verfuegbar (Signatur aus Kompatibilitaet beibehalten). */
    public static function isAvailable(): bool
    {
        return true;
    }

    public function __construct(string $datPath)
    {
        $posPath = preg_replace('/\.dat$/', '.pos.php', $datPath);
        if (!is_readable($datPath) || $posPath === null || !is_readable($posPath)) {
            throw new RuntimeException("Strassenindex unvollstaendig (erwartet: {$datPath} + streets.pos.php).");
        }
        $this->datPath = $datPath;
        /** @var array<string, array{0:int,1:int}> $pos */
        $pos = require $posPath;
        $this->pos = $pos;
    }

    /** Gibt es fuer diese PLZ ueberhaupt Strassendaten? (Abdeckung) */
    public function hasPlz(string $plz): bool
    {
        return isset($this->pos[$plz]);
    }

    /** Existiert die Strasse in dieser PLZ? */
    public function exists(string $plz, string $street): bool
    {
        $needle = self::normalizeKey($street);
        foreach ($this->block($plz) as [$k, $name]) {
            if ($k === $needle) {
                return true;
            }
        }
        return false;
    }

    /**
     * Amtliche Schreibweise der Strasse in dieser PLZ (falls vorhanden), sonst null.
     * Beispiel: "Georg-Glock-Straße" -> "Georg-Glock-Str."
     */
    public function canonical(string $plz, string $street): ?string
    {
        $needle = self::normalizeKey($street);
        foreach ($this->block($plz) as [$k, $name]) {
            if ($k === $needle) {
                return $name;
            }
        }
        return null;
    }

    /**
     * Aehnlichste Strassen der PLZ mit Distanz, aufsteigend.
     * @return array<int, array{name:string, dist:int}>
     */
    public function suggestScored(string $plz, string $street, int $limit = 3): array
    {
        $needle = self::normalizeKey($street);
        $threshold = max(3, (int) floor(mb_strlen($needle) / 3));
        $scored = [];
        foreach ($this->block($plz) as [$k, $name]) {
            $d = levenshtein($needle, $k);
            if ($d <= $threshold) {
                $scored[] = ['name' => $name, 'dist' => $d];
            }
        }
        usort($scored, fn($a, $b) => $a['dist'] <=> $b['dist']);
        return array_slice($scored, 0, $limit);
    }

    /**
     * Aehnlichste Strassennamen in der PLZ (nur Namen).
     * @return string[]
     */
    public function suggest(string $plz, string $street, int $limit = 3): array
    {
        return array_map(fn($s) => $s['name'], $this->suggestScored($plz, $street, $limit));
    }

    /**
     * Liest den Datenblock einer PLZ und liefert Zeilen als [key, name].
     * @return array<int, array{0:string,1:string}>
     */
    private function block(string $plz): array
    {
        if (!isset($this->pos[$plz])) {
            return [];
        }
        [$off, $len] = $this->pos[$plz];
        $fh = fopen($this->datPath, 'rb');
        if ($fh === false) {
            return [];
        }
        fseek($fh, $off);
        $raw = (string) fread($fh, $len);
        fclose($fh);

        $rows = [];
        foreach (explode("\n", rtrim($raw, "\n")) as $line) {
            if ($line === '') {
                continue;
            }
            $p = explode("\t", $line, 2);
            $rows[] = [$p[0], $p[1] ?? $p[0]];
        }
        return $rows;
    }

    /**
     * Normalisiert einen Strassennamen zu einem vergleichbaren Schluessel.
     * Muss beim Aufbau des Index und bei der Abfrage identisch sein.
     */
    public static function normalizeKey(string $s): string
    {
        $s = mb_strtolower(trim($s), 'UTF-8');
        $s = strtr($s, [
            'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss',
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e',
            'ç' => 'c', 'ñ' => 'n', 'ô' => 'o', 'û' => 'u', 'î' => 'i',
        ]);
        $s = preg_replace('/[^a-z0-9]+/', '', $s) ?? $s; // Leerzeichen, Punkte, Bindestriche entfernen
        $s = str_replace('strasse', 'str', $s);          // "…strasse" == "…str."
        return $s;
    }
}
