<?php
declare(strict_types=1);

/**
 * Prueft die Schreibweise von Namens-/Empfaengerzeilen auf Plausibilitaet.
 *
 * Namen lassen sich nicht "validieren" (nahezu jede Schreibweise kann ein
 * echter Name sein). Erkannt werden daher nur typische Erfassungsfehler:
 *   1. Leerzeichen um den Bindestrich in Doppelnamen  ("Heini -Meier")
 *   2. Feststelltasten-/Binnenmajuskel-Ausrutscher     ("SCHulz")
 *   3. moegliche Umlaut-Tippfehler                     ("Mueeller"/"Mueller")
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

        // --- 1. Leerzeichen um den Bindestrich entfernen -------------------
        $joined = preg_replace('/(\p{L})\s*-\s*(\p{L})/u', '$1-$2', $value) ?? $value;
        if ($joined !== $value) {
            $messages[] = ['level' => 'info', 'code' => 'name_hyphen_spacing',
                'msg' => "Leerzeichen um den Bindestrich entfernt: \"{$value}\" → \"{$joined}\"."];
            $value = $joined;
        }

        // --- 2. Ungewoehnliche Gross-/Kleinschreibung korrigieren ----------
        $cased = self::fixInternalCaps($value);
        if ($cased !== $value) {
            $messages[] = ['level' => 'warning', 'code' => 'name_case',
                'msg' => "Ungewoehnliche Gross-/Kleinschreibung korrigiert: \"{$value}\" → \"{$cased}\"."];
            $value = $cased;
        }

        // --- 3. Moeglichen Umlaut-Tippfehler melden ------------------------
        if (($suggest = self::suggestUmlautTypo($value)) !== null) {
            $messages[] = ['level' => 'warning', 'code' => 'name_umlaut_typo',
                'msg' => "Moeglicher Tippfehler im Namen: \"{$value}\" – gemeint \"{$suggest}\"?"];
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
            if (!preg_match('/\p{Lu}{2,}\p{Ll}/u', $word)) {
                return $word;
            }
            return mb_strtoupper(mb_substr($word, 0, 1, 'UTF-8'), 'UTF-8')
                 . mb_strtolower(mb_substr($word, 1, null, 'UTF-8'), 'UTF-8');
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
}
