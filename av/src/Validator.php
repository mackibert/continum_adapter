<?php
declare(strict_types=1);

require_once __DIR__ . '/PlzRepository.php';
require_once __DIR__ . '/StreetRepository.php';
require_once __DIR__ . '/NameValidator.php';

/**
 * Validiert deutsche Anschriften gegen ein aus DIN 5008 (Fassung ab 2020)
 * und den Vorgaben der Deutschen Post (automationsfaehige Sendungen)
 * abgeleitetes Regelwerk.
 *
 * Eine Meldung hat die Struktur:
 *   ['level' => 'error'|'warning'|'info', 'code' => string, 'msg' => string]
 */
final class Validator
{
    /** @var array{street_suffix:string,house_number_suffix_space:bool} */
    private array $properties;

    /** @return array{street_suffix:string,house_number_suffix_space:bool} */
    public static function defaultProperties(): array
    {
        return [
            'street_suffix' => 'str.',
            'house_number_suffix_space' => true,
        ];
    }

    public function __construct(
        private PlzRepository $plz,
        private ?StreetRepository $streets = null,
        array $properties = []
    ) {
        $this->properties = self::normalizeProperties($properties);
    }

    /** @return array{street_suffix:string,house_number_suffix_space:bool} */
    private static function normalizeProperties(array $properties): array
    {
        $defaults = self::defaultProperties();

        $suffix = $properties['street_suffix'] ?? null;
        if (is_string($suffix)) {
            $raw = mb_strtolower(trim($suffix), 'UTF-8');
            if (in_array($raw, ['str.', 'str', 'abbr', 'abbrev', 'abbreviation'], true)) {
                $defaults['street_suffix'] = 'str.';
            } elseif (in_array($raw, ['strasse', 'straße', 'full', 'long'], true)) {
                $defaults['street_suffix'] = 'strasse';
            }
        }

        if (array_key_exists('house_number_suffix_space', $properties)) {
            $v = $properties['house_number_suffix_space'];
            if (is_bool($v)) {
                $defaults['house_number_suffix_space'] = $v;
            } elseif (is_string($v)) {
                $n = mb_strtolower(trim($v), 'UTF-8');
                if (in_array($n, ['1', 'true', 'yes', 'on'], true)) {
                    $defaults['house_number_suffix_space'] = true;
                } elseif (in_array($n, ['0', 'false', 'no', 'off'], true)) {
                    $defaults['house_number_suffix_space'] = false;
                }
            } elseif (is_int($v)) {
                $defaults['house_number_suffix_space'] = $v !== 0;
            }
        }

        return $defaults;
    }

    /**
     * Zerlegt einen eingefuegten Text in einzelne Datensaetze.
     * Trennung durch Leerzeile(n). Jeder Block = eine Anschrift.
     *
     * @return string[][] Liste von Zeilen-Bloecken
     */
    public static function splitRecords(string $text): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $blocks = preg_split('/\n[ \t]*\n+/', trim($text)) ?: [];
        $records = [];
        foreach ($blocks as $block) {
            $lines = [];
            foreach (explode("\n", $block) as $l) {
                $l = trim($l);
                if ($l !== '') {
                    $lines[] = $l;
                }
            }
            if ($lines !== []) {
                $records[] = $lines;
            }
        }
        return $records;
    }

    /**
     * Validiert einen einzelnen Datensatz (Zeilen-Block).
     *
     * @param string[] $lines
     * @return array{
     *   input:string, status:string, parsed:array, messages:array<array{level:string,code:string,msg:string}>,
     *   corrected:string
     * }
     */
    public function validateRecord(array $lines): array
    {
        $messages = [];
        $parsed = [
            'names'   => [],
            'street'  => null,
            'houseno' => null,
            'postfach'=> null,
            'plz'     => null,
            'ort'     => null,
            'country' => null,
            'plzOrtRaw' => null,
        ];

        // --- 1. Zeichensatz-Pruefung (ueber gesamten Datensatz) -------------
        foreach ($lines as $line) {
            // Nicht-lateinische Zeichen (Emoji, Kyrillisch, CJK ...) => Fehler
            if (preg_match_all('/[^\x20-\x7E\x{00A0}-\x{017F}\x{20AC}]/u', $line, $m)) {
                $bad = implode(' ', array_unique($m[0]));
                $messages[] = ['level' => 'error', 'code' => 'charset',
                    'msg' => "Nicht zulaessige Zeichen (nur lateinische Buchstaben/Ziffern erlaubt): {$bad}"];
            }
            // Ungewoehnliche ASCII-Sonderzeichen (nicht adressueblich) => Warnung.
            // Nicht-lateinische Zeichen wurden bereits oben als Fehler erfasst; hier nur ASCII pruefen.
            $ascii = preg_replace('/[^\x00-\x7F]/u', '', $line) ?? $line;
            if (preg_match_all('/[^A-Za-z0-9\s.,\-\/&\'()]/', $ascii, $m2)) {
                $bad = implode(' ', array_unique(array_filter($m2[0], fn($c) => trim($c) !== '')));
                if ($bad !== '') {
                    $messages[] = ['level' => 'warning', 'code' => 'charset_odd',
                        'msg' => "Ungewoehnliche Sonderzeichen: {$bad}"];
                }
            }
        }

        // --- 2. Zeilen klassifizieren --------------------------------------
        $plzIdx = null; $streetIdx = null; $postfachIdx = null; $countryIdx = null;
        foreach ($lines as $i => $line) {
            if ($plzIdx === null && ($hit = self::matchPlzOrt($line)) !== null) {
                $plzIdx = $i;
                $parsed['plz'] = $hit['plz'];
                $parsed['ort'] = $hit['ort'];
                $parsed['plzOrtRaw'] = $line;
                if ($hit['prefix']) {
                    $messages[] = ['level' => 'warning', 'code' => 'plz_prefix',
                        'msg' => "Laenderpraefix \"{$hit['prefix']}\" vor der PLZ ist unzulaessig und wird entfernt."];
                }
                continue;
            }
            if ($postfachIdx === null && preg_match('/postfach/i', $line)) {
                $postfachIdx = $i;
                $parsed['postfach'] = $line;
                continue;
            }
            if (($c = self::matchCountry($line)) !== null) {
                $countryIdx = $i;
                $parsed['country'] = $c;
                continue;
            }
        }

        // Strasse = letzte als Strasse erkennbare Zeile (auch wenn – fehlerhaft – nach der PLZ).
        for ($i = 0, $n = count($lines); $i < $n; $i++) {
            if ($i === $plzIdx || $i === $postfachIdx || $i === $countryIdx) { continue; }
            if (($st = self::matchStreet($lines[$i])) !== null) {
                $streetIdx = $i;
                $parsed['street']  = $st['street'];
                $parsed['houseno'] = $st['houseno'];
            }
        }

        // Namenszeilen = alles oberhalb von Strasse/Postfach/PLZ
        $firstStruct = min(array_filter([$streetIdx, $postfachIdx, $plzIdx], fn($v) => $v !== null) ?: [count($lines)]);
        for ($i = 0; $i < $firstStruct; $i++) {
            $parsed['names'][] = $lines[$i];
        }

        // --- 3. Pflichtangaben ---------------------------------------------
        if ($parsed['names'] === []) {
            $messages[] = ['level' => 'error', 'code' => 'no_name',
                'msg' => 'Kein Empfaengername/Firma erkennbar.'];
        }
        // Schreibweise/Plausibilitaet der Namenszeilen pruefen (Tippfehler).
        foreach ($parsed['names'] as $ni => $nameLine) {
            $nc = NameValidator::check($nameLine);
            foreach ($nc['messages'] as $nm) {
                $messages[] = $nm;
            }
            $parsed['names'][$ni] = $nc['corrected'];
        }
        if ($plzIdx === null) {
            $messages[] = ['level' => 'error', 'code' => 'no_plz',
                'msg' => 'Keine gueltige Zeile "PLZ Ort" gefunden (5-stellige PLZ + Ort in einer Zeile).'];
        }
        if ($streetIdx === null && $postfachIdx === null) {
            $messages[] = ['level' => 'error', 'code' => 'no_street',
                'msg' => 'Weder Strasse mit Hausnummer noch Postfach erkennbar.'];
        }
        if ($streetIdx !== null && $parsed['houseno'] === null) {
            $messages[] = ['level' => 'warning', 'code' => 'no_houseno',
                'msg' => 'Hausnummer fehlt in der Strassenzeile.'];
        }
        // Hausnummernzusatz normieren: "64a" / "64A" / "64 a" -> "64 A" (DIN 5008)
        if ($parsed['houseno'] !== null) {
            $normHn = self::normalizeHouseNumber($parsed['houseno'], $this->properties['house_number_suffix_space']);
            if ($normHn !== $parsed['houseno']) {
                $spacingNote = $this->properties['house_number_suffix_space']
                    ? 'mit Leerzeichen vor Buchstaben'
                    : 'ohne Leerzeichen vor Buchstaben';
                $messages[] = ['level' => 'info', 'code' => 'houseno_format',
                    'msg' => "Hausnummernzusatz normiert: \"{$parsed['houseno']}\" → \"{$normHn}\" ({$spacingNote}, Buchstabe gross)."];
                $parsed['houseno'] = $normHn;
            }
        }

        // Schreibweise der Strassenbezeichnung pruefen (Strasse-Familie)
        $streetSpellingError = false;
        if ($streetIdx !== null && $parsed['street'] !== null) {
            if (($sp = self::checkStreetSpelling($parsed['street'], $this->properties['street_suffix'])) !== null) {
                $messages[] = $sp['message'];
                if ($sp['message']['level'] === 'error') {
                    $streetSpellingError = true;
                }
                if ($sp['corrected'] !== null) {
                    $parsed['street'] = $sp['corrected'];
                }
            }
        }

        // Existenz der Strasse in der PLZ pruefen (offline, OSM-basiert)
        if ($this->streets !== null
            && $postfachIdx === null
            && $streetIdx !== null
            && $parsed['street'] !== null
            && $parsed['plz'] !== null
            && preg_match('/^\d{5}$/', $parsed['plz'])) {

            $origStreet = $parsed['street'];
            if (!$this->streets->hasPlz($parsed['plz'])) {
                if (!$streetSpellingError) {
                    $messages[] = ['level' => 'info', 'code' => 'street_no_data',
                        'msg' => "Fuer PLZ {$parsed['plz']} liegen keine Strassendaten vor – Strasse nicht pruefbar."];
                }
            } elseif (($canon = $this->streets->canonical($parsed['plz'], $origStreet)) !== null) {
                // Strasse existiert – amtliche Schreibweise zurueckliefern.
                if ($canon !== $origStreet) {
                    $parsed['street'] = $canon;
                    $styledCanon = self::applyStreetSuffixPreference($canon, $this->properties['street_suffix']);
                    $styledOrig  = self::applyStreetSuffixPreference($origStreet, $this->properties['street_suffix']);
                    // Nur melden, wenn sich die amtliche Schreibweise auch nach
                    // Anwendung des gewaehlten Stils wirklich unterscheidet.
                    if (!$streetSpellingError && $styledCanon !== $styledOrig) {
                        $messages[] = ['level' => 'info', 'code' => 'street_canonical',
                            'msg' => "Strasse in amtliche Schreibweise uebernommen: \"{$origStreet}\" → \"{$canon}\"."];
                    }
                }
            } elseif (!$streetSpellingError) {
                // Sehr kurze/spezielle Bezeichnungen (z. B. Mannheimer Quadrate "Q 4")
                // lassen sich nicht zuverlaessig per Aehnlichkeit korrigieren – nicht raten.
                if (mb_strlen(StreetRepository::normalizeKey($origStreet)) < 5) {
                    $messages[] = ['level' => 'info', 'code' => 'street_no_check',
                        'msg' => "Strasse \"{$origStreet}\" nicht im Verzeichnis der PLZ {$parsed['plz']} gefunden; kurze/spezielle Bezeichnung – nicht automatisch pruefbar."];
                } else {
                    // Bester aehnlicher Treffer als Korrektur zurueckliefern.
                    $scored = $this->streets->suggestScored($parsed['plz'], $origStreet, 3);
                    if ($scored !== []) {
                        $best   = $scored[0]['name'];
                        $others = array_slice(array_map(fn($s) => $s['name'], $scored), 1);
                        $parsed['street'] = $best;
                        $altHint = $others !== [] ? ' (Alternativen: ' . implode(', ', $others) . ')' : '';
                        $messages[] = ['level' => 'warning', 'code' => 'street_corrected',
                            'msg' => "Strasse \"{$origStreet}\" nicht im Verzeichnis der PLZ {$parsed['plz']} – korrigiert zu \"{$best}\"{$altHint}."];
                    } else {
                        $messages[] = ['level' => 'warning', 'code' => 'street_not_found',
                            'msg' => "Strasse \"{$origStreet}\" ist im Strassenverzeichnis der PLZ {$parsed['plz']} nicht auffindbar."];
                    }
                }
            }
        }

        if ($parsed['street'] !== null) {
            $styledStreet = self::applyStreetSuffixPreference($parsed['street'], $this->properties['street_suffix']);
            if ($styledStreet !== $parsed['street']) {
                $messages[] = ['level' => 'info', 'code' => 'street_style',
                    'msg' => "Strassenstil gemaess Eigenschaften gesetzt: \"{$parsed['street']}\" → \"{$styledStreet}\"."];
                $parsed['street'] = $styledStreet;
            }
        }

        // --- 4. PLZ-Format --------------------------------------------------
        if ($parsed['plz'] !== null) {
            if (!preg_match('/^\d{5}$/', $parsed['plz'])) {
                $messages[] = ['level' => 'error', 'code' => 'plz_format',
                    'msg' => "PLZ \"{$parsed['plz']}\" ist nicht 5-stellig/numerisch."];
            }
        } elseif ($plzIdx !== null) {
            $messages[] = ['level' => 'error', 'code' => 'plz_format',
                'msg' => 'PLZ konnte nicht als 5-stellige Zahl gelesen werden.'];
        }

        // --- 5. PLZ <-> Ort Abgleich (offline) -----------------------------
        $ortCorrection = null;
        if ($parsed['plz'] !== null && preg_match('/^\d{5}$/', $parsed['plz']) && $parsed['ort'] !== null) {
            $check = $this->plz->checkCityForPlz($parsed['plz'], $parsed['ort']);
            switch ($check['status']) {
                case 'unknown_plz':
                    $messages[] = ['level' => 'error', 'code' => 'plz_unknown',
                        'msg' => "PLZ {$parsed['plz']} existiert nicht im deutschen PLZ-Verzeichnis."];
                    break;
                case 'mismatch':
                    $cands = implode(', ', array_slice($check['candidates'], 0, 4));
                    $messages[] = ['level' => 'error', 'code' => 'plz_ort_mismatch',
                        'msg' => "Ort \"{$parsed['ort']}\" passt nicht zur PLZ {$parsed['plz']}. Erwartet: {$cands}."];
                    if (count($check['candidates']) === 1) {
                        $ortCorrection = $check['candidates'][0];
                        $parsed['ort'] = $ortCorrection; // korrigierten Ort in die Felder uebernehmen
                    }
                    break;
                case 'company_only':
                    $messages[] = ['level' => 'info', 'code' => 'plz_company',
                        'msg' => "PLZ {$parsed['plz']} ist eine Grossempfaenger-PLZ; Ort nicht automatisch pruefbar."];
                    break;
                // 'match' => keine Meldung
            }
        }

        // --- 6. Reihenfolge / Struktur -------------------------------------
        if ($plzIdx !== null && $streetIdx !== null && $streetIdx > $plzIdx) {
            $messages[] = ['level' => 'warning', 'code' => 'order',
                'msg' => 'Reihenfolge falsch: Strasse muss vor "PLZ Ort" stehen.'];
        }
        if ($countryIdx !== null && ($parsed['country']['iso'] ?? '') === 'DE') {
            $messages[] = ['level' => 'info', 'code' => 'country_domestic',
                'msg' => 'Landangabe entfaellt bei Inlandssendungen und wird entfernt.'];
        } elseif ($countryIdx !== null) {
            $messages[] = ['level' => 'warning', 'code' => 'country_foreign',
                'msg' => "Auslandsanschrift ({$parsed['country']['name']}) — ausserhalb des Pruefumfangs (nur DE)."];
        }

        // --- 7. Korrekturvorschlag (normgerecht) ---------------------------
        $corrected = $this->buildCorrected($parsed, $ortCorrection);

        // --- Status ableiten -----------------------------------------------
        $status = 'ok';
        foreach ($messages as $mMsg) {
            if ($mMsg['level'] === 'error') { $status = 'error'; break; }
            if ($mMsg['level'] === 'warning') { $status = 'warning'; }
        }

        return [
            'input'     => implode("\n", $lines),
            'status'    => $status,
            'parsed'    => $parsed,
            'messages'  => $messages,
            'corrected' => $corrected,
        ];
    }

    /** Baut die normgerechte Anschrift (ohne Leerzeilen, ohne Praefix, korrigierter Ort). */
    private function buildCorrected(array $p, ?string $ortCorrection): string
    {
        $out = [];
        foreach ($p['names'] as $n) {
            $out[] = self::squash($n);
        }
        if ($p['postfach'] !== null) {
            $out[] = self::squash($p['postfach']);
        } elseif ($p['street'] !== null) {
            $line = self::squash($p['street']);
            if ($p['houseno'] !== null) {
                $line .= ' ' . self::squash($p['houseno']);
            }
            $out[] = $line;
        }
        if ($p['plz'] !== null && $p['ort'] !== null) {
            $ort = $ortCorrection ?? $p['ort'];
            $out[] = self::squash($p['plz'] . ' ' . $ort);
        }
        return implode("\n", $out);
    }

    private static function squash(string $s): string
    {
        return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    }

    /**
     * Erkennt eine "PLZ Ort"-Zeile (inkl. unzulaessigem Praefix wie "D-").
     * @return array{plz:string, ort:string, prefix:string}|null
     */
    private static function matchPlzOrt(string $line): ?array
    {
        if (preg_match('/^\s*(?:(D|DE|A|CH)\s*-\s*)?(\d{5})\s+(\S.*?)\s*$/u', $line, $m)) {
            return ['plz' => $m[2], 'ort' => $m[3], 'prefix' => $m[1] !== '' ? $m[1] . '-' : ''];
        }
        // 4-stellige PLZ (veraltet) trotzdem melden koennen
        if (preg_match('/^\s*(?:(D|DE)\s*-\s*)?(\d{4})\s+(\S.*?)\s*$/u', $line, $m)) {
            return ['plz' => $m[2], 'ort' => $m[3], 'prefix' => $m[1] !== '' ? $m[1] . '-' : ''];
        }
        return null;
    }

    /**
     * Erkennt "Strasse Hausnummer". Hausnummer = am Zeilenende.
     * @return array{street:string, houseno:string|null}|null
     */
    private static function matchStreet(string $line): ?array
    {
        // Strasse + Hausnummer (z.B. "Musterstr. 12a", "Haupt-Str. 12-14", "Am Wall 3 b")
        if (preg_match('/^(.*?\p{L}.*?)\s+(\d+\s*[a-zA-Z]?(?:\s*[-\/]\s*\d+\s*[a-zA-Z]?)?)\s*$/u', $line, $m)) {
            return ['street' => trim($m[1]), 'houseno' => trim($m[2])];
        }
        // Strassenname ohne Hausnummer (enthaelt typische Endung)
        if (preg_match('/(stra(ss|ß)e|str\.|weg|allee|platz|gasse|ring|damm|ufer|chaussee|wall)\b/iu', $line)) {
            return ['street' => trim($line), 'houseno' => null];
        }
        return null;
    }

    /**
     * Prueft die Schreibweise der Strassenbezeichnung fuer die "Strasse"-Familie.
     * Zulaessig sind ausgeschrieben ("...strasse"/"...straße") oder die genormte
     * Abkuerzung "...str.". Verstuemmelte Formen wie "Hauptstra." werden beanstandet.
     *
     * @return array{message:array{level:string,code:string,msg:string}, corrected:?string}|null
     */
    private static function checkStreetSpelling(string $street, string $streetSuffixPreference = 'str.'): ?array
    {
        $street = trim($street);
        // Endet der Strassenname auf ein "str..."-Fragment? (Prefix nicht-gierig)
        if (!preg_match('/^(.*?)(str[a-zäöüß]*\.?)$/iu', $street, $m)) {
            return null; // keine Strasse-Familie (Weg, Platz, Allee ...)
        }
        $prefix   = $m[1];
        $fragment = $m[2];
        $norm     = str_replace('ß', 'ss', mb_strtolower($fragment, 'UTF-8'));

        // Vollstaendige Form "prefix" darf nicht leer sein bei reinem Suffix wie "-strasse"
        if ($norm === 'strasse' || $norm === 'str.') {
            return null; // korrekt
        }
        if ($norm === 'str') {
            $preferAbbr = $streetSuffixPreference === 'str.';
            $target = $preferAbbr ? 'Str.' : 'Straße';
            $replacement = $preferAbbr
                ? (rtrim($prefix) === '' ? $prefix . 'Str.' : $prefix . 'Str.')
                : (rtrim($prefix) === '' ? $prefix . 'Straße' : $prefix . 'straße');
            return [
                'message'   => ['level' => 'warning', 'code' => 'street_abbr_dot',
                    'msg' => "Strassen-Abkuerzung ohne Punkt: \"{$fragment}\" – korrekt ist \"{$target}\"."],
                'corrected' => $replacement,
            ];
        }
        // Alles andere im str-Bereich ist verstuemmelt/falsch geschrieben.
        $suggestFull = ($prefix !== '' ? $prefix : '') . 'straße';
        $suggestAbbr = ($prefix !== '' ? $prefix : '') . 'str.';
        $corrected = $streetSuffixPreference === 'str.' ? $suggestAbbr : $suggestFull;
        return [
            'message'   => ['level' => 'error', 'code' => 'street_spelling',
                'msg' => "Strassenbezeichnung \"{$fragment}\" ist unvollstaendig/fehlerhaft – korrekt: \"{$suggestFull}\" oder \"{$suggestAbbr}\"."],
            'corrected' => $corrected,
        ];
    }

    private static function applyStreetSuffixPreference(string $street, string $streetSuffixPreference): string
    {
        $street = trim($street);
        if (!preg_match('/^(.*?)(str(?:a(?:ss|ß)e)?\.?)+$/iu', $street, $m)) {
            return $street;
        }

        $prefix = $m[1];
        if ($streetSuffixPreference === 'str.') {
            return (rtrim($prefix) === '' ? $prefix . 'Str.' : $prefix . 'Str.');
        }

        return (rtrim($prefix) === '' ? $prefix . 'Straße' : $prefix . 'straße');
    }

    /**
     * Fuegt Strasse und ein SEPARATES Hausnummernfeld zusammen und vermeidet
     * dabei Doppelungen: Enthaelt die Strasse bereits eine Hausnummer, wird diese
     * entfernt und die Nummer aus dem Feld verwendet.
     *
     * @return array{line:string, note:?string}
     *   line = zusammengesetzte Strassenzeile
     *   note = Hinweis, falls eine Doppelung/Abweichung bereinigt wurde (sonst null)
     */
    public static function combineStreetAndHouseNumber(string $street, ?string $hausnr): array
    {
        $street = trim(preg_replace('/\s+/u', ' ', $street) ?? $street);
        $hausnr = $hausnr !== null ? trim(preg_replace('/\s+/u', ' ', $hausnr) ?? $hausnr) : '';

        if ($hausnr === '') {
            return ['line' => $street, 'note' => null];
        }

        // Endet die Strasse bereits mit einer Hausnummer?
        if (preg_match('/^(.*\p{L}.*?)\s+(\d+\s*[A-Za-z]?(?:\s*[-\/]\s*\d+\s*[A-Za-z]?)?)$/u', $street, $m)) {
            $base     = trim($m[1]);
            $embedded = trim($m[2]);
            // Sonderfall (z. B. Mannheimer Quadrate "Q 4"): ist die Basis nur ein
            // einzelner Buchstabe, gehoert die Zahl zur STRASSE, nicht zur Hausnummer.
            if (preg_match('/^\p{L}$/u', $base)) {
                return ['line' => trim($street . ' ' . $hausnr), 'note' => null];
            }
            $same     = self::hnKey($embedded) === self::hnKey($hausnr);
            $note = $same
                ? "Hausnummer \"{$hausnr}\" stand doppelt (Strasse + Feld) – Doppelung entfernt."
                : "Abweichende Hausnummer \"{$embedded}\" aus der Strasse entfernt; Feldwert \"{$hausnr}\" verwendet.";
            return ['line' => trim($base . ' ' . $hausnr), 'note' => $note];
        }

        // Keine Nummer in der Strasse -> normal anhaengen.
        return ['line' => trim($street . ' ' . $hausnr), 'note' => null];
    }

    /** Vergleichsschluessel fuer Hausnummern (Leerzeichen/Gross-Klein ignorieren). */
    private static function hnKey(string $s): string
    {
        return strtolower(preg_replace('/\s+/', '', $s) ?? $s);
    }

    /**
     * Normiert eine Hausnummer mit Zusatz nach DIN 5008:
     * Buchstabenzusatz durch Leerzeichen getrennt und gross geschrieben ("64 A").
     * Bereiche ("64-66") bleiben erhalten; ein evtl. Buchstabe wird ebenfalls normiert.
     */
    private static function normalizeHouseNumber(string $h, bool $withLetterSpace = true): string
    {
        $h = trim(preg_replace('/\s+/u', ' ', $h) ?? $h);

        // Bereich: 64-66 / 64-66a  (Bindestrich oder Schraegstrich)
        if (preg_match('/^(\d+)\s*([\/-])\s*(\d+)\s*([A-Za-z])?$/', $h, $m)) {
            $letter = $m[4] ?? '';
            $suffix = $letter !== '' ? (($withLetterSpace ? ' ' : '') . strtoupper($letter)) : '';
            return $m[1] . $m[2] . $m[3] . $suffix;
        }
        // Einzelne Nummer mit Buchstabenzusatz: 64a / 64A / 64 a
        if (preg_match('/^(\d+)\s*([A-Za-z])$/', $h, $m)) {
            return $m[1] . ($withLetterSpace ? ' ' : '') . strtoupper($m[2]);
        }
        return $h;
    }

    /** @return array{iso:string, name:string}|null */
    private static function matchCountry(string $line): ?array
    {
        $l = mb_strtolower(trim($line), 'UTF-8');
        $de = ['deutschland', 'germany', 'allemagne', 'brd', 'bundesrepublik deutschland'];
        if (in_array($l, $de, true)) {
            return ['iso' => 'DE', 'name' => 'Deutschland'];
        }
        $foreign = [
            'österreich' => 'Österreich', 'austria' => 'Österreich',
            'schweiz' => 'Schweiz', 'switzerland' => 'Schweiz', 'suisse' => 'Schweiz',
            'frankreich' => 'Frankreich', 'france' => 'Frankreich',
            'niederlande' => 'Niederlande', 'netherlands' => 'Niederlande',
            'belgien' => 'Belgien', 'italien' => 'Italien', 'italy' => 'Italien',
            'polen' => 'Polen', 'poland' => 'Polen',
        ];
        if (isset($foreign[$l])) {
            return ['iso' => 'XX', 'name' => $foreign[$l]];
        }
        return null;
    }
}
