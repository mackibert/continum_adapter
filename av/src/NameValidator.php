<?php
declare(strict_types=1);

/**
 * Prueft die Schreibweise von Namens-/Empfaengerzeilen auf Plausibilitaet.
 *
 * Namen lassen sich nicht "hart validieren" (nahezu jede Schreibweise kann
 * korrekt sein). Erkannt werden daher nur typische Erfassungsfehler und
 * potenziell riskante Eingaben, ohne internationale Namensformen auszuschliessen.
 *   1. Trennzeichen in Doppelnamen normalisieren        ("Heini _ Meier")
 *   2. Leerzeichen um den Bindestrich entfernen         ("Heini -Meier")
 *   3. Feststelltasten-/Binnenmajuskel-Ausrutscher      ("SCHulz")
 *   4. moegliche Umlaut-Tippfehler                      ("Mueeller"/"Mueller")
 *   5. Format-Plausibilitaet (Unicode-Buchstaben, Laenge, Symbol-Blocker)
 *
 * Meldungsstruktur wie im Validator:
 *   ['level' => 'info'|'warning', 'code' => string, 'msg' => string]
 */
final class NameValidator
{
    /**
     * @return array{corrected:string, messages:array<array{level:string,code:string,msg:string}>}
     */
    public static function check(string $name): array
    {
        $messages = [];
        $value = $name;

        // --- 0. Fuehrende/nachgestellte Leerzeichen entfernen -------------
        $trimmed = trim($value);
        if ($trimmed !== $value) {
            $messages[] = ['level' => 'info', 'code' => 'name_trim',
                'msg' => "Leerzeichen am Anfang/Ende entfernt: \"{$value}\" → \"{$trimmed}\"."];
            $value = $trimmed;
        }

        // --- 1. Trennzeichen in Doppelnamen auf "-" normieren -------------
        $hyphenized = preg_replace('/(\p{L})\s*[_–—−]+\s*(\p{L})/u', '$1-$2', $value) ?? $value;
        if ($hyphenized !== $value) {
            $messages[] = ['level' => 'info', 'code' => 'name_hyphen_char',
                'msg' => "Trennzeichen im Namen vereinheitlicht: \"{$value}\" → \"{$hyphenized}\"."];
            $value = $hyphenized;
        }

        // --- 2. Leerzeichen um den Bindestrich entfernen -------------------
        $joined = preg_replace('/(\p{L})\s*-\s*(\p{L})/u', '$1-$2', $value) ?? $value;
        if ($joined !== $value) {
            $messages[] = ['level' => 'info', 'code' => 'name_hyphen_spacing',
                'msg' => "Leerzeichen um den Bindestrich entfernt: \"{$value}\" → \"{$joined}\"."];
            $value = $joined;
        }

        // --- 3. Ungewoehnliche Gross-/Kleinschreibung korrigieren ----------
        $cased = self::fixInternalCaps($value);
        if ($cased !== $value) {
            $messages[] = ['level' => 'info', 'code' => 'name_case',
                'msg' => "Ungewoehnliche Gross-/Kleinschreibung korrigiert: \"{$value}\" → \"{$cased}\"."];
            $value = $cased;
        }

        // --- 4. Moeglichen Umlaut-Tippfehler melden ------------------------
        if (($suggest = self::suggestUmlautTypo($value)) !== null) {
            $messages[] = ['level' => 'warning', 'code' => 'name_umlaut_typo',
                'msg' => "Moeglicher Tippfehler im Namen: \"{$value}\" – gemeint \"{$suggest}\"?"];
        }

        // --- 5. Plausibilitaet pruefen (Unicode-Namen, Laenge, Blocker) ---
        foreach (self::validateFormat($value) as $fmtMsg) {
            $messages[] = $fmtMsg;
        }

        return ['corrected' => $value, 'messages' => $messages];
    }

    /**
     * Fuehrt Woerter mit einem Feststelltasten-Ausrutscher in Titelschreibweise
     * ueber: nur wenn auf >=2 aufeinanderfolgende Grossbuchstaben ein
     * Kleinbuchstabe folgt (z. B. "SCHulz" -> "Schulz"). Reine Grossschreibung
     * (Firmenkuerzel "GmbH", "AG") und Binnenversalien ("McDonald", "DiCaprio")
     * bleiben unangetastet.
     */
    private static function fixInternalCaps(string $name): string
    {
        return preg_replace_callback('/\p{L}+/u', static function (array $m): string {
            $word = $m[0];
            $fixed = $word;
            if (!preg_match('/\p{Lu}{2,}\p{Ll}/u', $word)) {
                $fixed = $word;
            } else {
                $fixed = mb_strtoupper(mb_substr($word, 0, 1, 'UTF-8'), 'UTF-8')
                    . mb_strtolower(mb_substr($word, 1, null, 'UTF-8'), 'UTF-8');
            }

            // Mc-Praefix: bei "mc..." den dritten Buchstaben gross setzen
            // (z. B. mcdonalds -> McDonalds, mcmaster -> McMaster).
            if (preg_match('/^mc(\p{L})(.*)$/iu', $fixed, $mc)) {
                $tail = $mc[2] ?? '';
                if ($tail !== '' && mb_strtoupper($tail, 'UTF-8') === $tail) {
                    $tail = mb_strtolower($tail, 'UTF-8');
                }
                return 'Mc'
                    . mb_strtoupper($mc[1], 'UTF-8')
                    . $tail;
            }

            return $fixed;
        }, $name) ?? $name;
    }

    /**
     * Schlaegt eine Korrektur vor, wenn ein Umlaut unmittelbar von "e" gefolgt
     * wird ("üe"/"öe"/"äe"). Diese Kombination ist im Deutschen sehr selten und
     * meist ein Tippfehler fuer den reinen Umlaut ("Müeller" -> "Müller").
     * Nur als Vorschlag – die Schreibweise wird bewusst NICHT automatisch
     * geaendert, da seltene echte Namen so aussehen koennen.
     */
    private static function suggestUmlautTypo(string $name): ?string
    {
        $fixed = preg_replace('/([äöüÄÖÜ])e/u', '$1', $name);
        return ($fixed !== null && $fixed !== $name) ? $fixed : null;
    }

    /**
    * Robuste Namens-Plausibilitaet:
    * - Laenge 1..255 Zeichen (Mononyme/kurze Namen zulassen)
     * - keine Ziffern / typischen Code-Symbole
     * - Unicode-Buchstaben + optionale Trenner (Leerzeichen, Apostroph, Bindestrich)
     *
     * @return array<array{level:string,code:string,msg:string}>
     */
    private static function validateFormat(string $name): array
    {
        $messages = [];
        $len = mb_strlen($name, 'UTF-8');

        if ($len < 1 || $len > 255) {
            $messages[] = ['level' => 'warning', 'code' => 'name_length',
                'msg' => "Name-Laenge ausserhalb 1..255 Zeichen ({$len})."];
        }

        if (preg_match('/[0-9<>\/\\\\$%_*]/u', $name)) {
            $messages[] = ['level' => 'info', 'code' => 'name_blocked_chars',
                'msg' => 'Name enthaelt Ziffern oder potenziell riskante Code-Sonderzeichen (< > / \\ $ % _ *).'];
        }

        if ($name !== '' && !preg_match('/^[\p{L}\p{M}]+([\s\'\x{2019}\-][\p{L}\p{M}]+)*$/u', $name)) {
            $messages[] = ['level' => 'info', 'code' => 'name_format',
                'msg' => 'Name weicht vom empfohlenen Unicode-Format ab (Buchstaben mit optionalen Trennern).'];
        }

        return $messages;
    }
}
