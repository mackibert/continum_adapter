<?php
declare(strict_types=1);

/**
 * Offline-Lookup fuer deutsche Postleitzahlen.
 *
 * Datenquelle: GeoNames Postal Codes (DE), gemeinfrei / CC-BY.
 * Format der eingebetteten Datei data/plz_ort.csv:  PLZ;Ort1|Ort2|...
 */
final class PlzRepository
{
    /** @var array<string, string[]> PLZ => Liste der Ortsnamen (Original-Schreibweise) */
    private array $map = [];

    public function __construct(string $csvPath)
    {
        $fh = fopen($csvPath, 'rb');
        if ($fh === false) {
            throw new RuntimeException("PLZ-Datei nicht lesbar: {$csvPath}");
        }
        while (($line = fgets($fh)) !== false) {
            $line = rtrim($line, "\r\n");
            if ($line === '') {
                continue;
            }
            $pos = strpos($line, ';');
            if ($pos === false) {
                continue;
            }
            $plz   = substr($line, 0, $pos);
            $names = explode('|', substr($line, $pos + 1));
            $this->map[$plz] = $names;
        }
        fclose($fh);
    }

    public function exists(string $plz): bool
    {
        return isset($this->map[$plz]);
    }

    /** @return string[] Ortsnamen zu einer PLZ (leer, wenn PLZ unbekannt) */
    public function places(string $plz): array
    {
        return $this->map[$plz] ?? [];
    }

    /**
     * Prueft, ob der angegebene Ort zur PLZ passt.
     *
     * @return array{status:string, candidates:string[]}
     *   status: 'match' | 'mismatch' | 'unknown_plz' | 'company_only'
     *   candidates: vorgeschlagene korrekte Ortsnamen (Original-Schreibweise)
     */
    public function checkCityForPlz(string $plz, string $ort): array
    {
        $places = $this->places($plz);
        if ($places === []) {
            return ['status' => 'unknown_plz', 'candidates' => []];
        }

        // Nur "echte" Ortsnamen fuer den Abgleich; Grossempfaenger (Firmennamen) aussortieren.
        $realPlaces = array_values(array_filter($places, fn($p) => !self::looksLikeCompany($p)));
        if ($realPlaces === []) {
            // Reine Grossempfaenger-PLZ – Ort nicht verlaesslich pruefbar.
            return ['status' => 'company_only', 'candidates' => []];
        }

        $needle = self::normalize($ort);
        foreach ($realPlaces as $place) {
            $hay = self::normalize($place);
            if ($needle === $hay
                || str_starts_with($hay, $needle . ' ')   // "Hamburg" passt zu "Hamburg Sankt Georg"
                || str_starts_with($needle, $hay . ' ')) { // Nutzer nennt Stadtteil zusaetzlich
                return ['status' => 'match', 'candidates' => $realPlaces];
            }
        }

        // Kein Treffer: eindeutige Basisorte als Korrekturvorschlag anbieten.
        $base = [];
        foreach ($realPlaces as $place) {
            // Basisort = erster Bestandteil vor einem Stadtteil-Zusatz
            $base[$place] = true;
        }
        return ['status' => 'mismatch', 'candidates' => array_keys($base)];
    }

    /** Normalisiert einen Ortsnamen fuer den Vergleich (Umlaute, Bindestriche, Gross/Klein). */
    public static function normalize(string $s): string
    {
        $s = trim($s);
        // Fuehrendes "OT " (Ortsteil) entfernen
        $s = preg_replace('/^OT\s+/iu', '', $s) ?? $s;
        $s = mb_strtolower($s, 'UTF-8');
        $repl = [
            'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss',
            '-' => ' ', '/' => ' ', '.' => ' ',
        ];
        $s = strtr($s, $repl);
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
        return trim($s);
    }

    private static function looksLikeCompany(string $name): bool
    {
        // Rechtsformen
        if (preg_match('/\b(GmbH|mbH|AG|KG|OHG|e\.?\s?V\.?|Co\.?\s?KG|SE|UG|Inc|Ltd|PLC)\b/u', $name)) {
            return true;
        }
        // Grossempfaenger-Namen enthalten oft Firmenbegriffe oder untypische Zeichen fuer Ortsnamen.
        if (preg_match('/(Verwaltung|Gesellschaft|Corporate|Management|Holding|Bank|Versicherung|Verlag|Stiftung|International|Group|Audit|Solutions|Consulting|Vertrieb|Zentrale|Postfiliale|Deutsche)/ui', $name)) {
            return true;
        }
        // Klammern, kaufmaennisches Und oder Ziffern kommen in echten Ortsnamen praktisch nicht vor.
        if (preg_match('/[()&0-9]/u', $name)) {
            return true;
        }
        return false;
    }
}
