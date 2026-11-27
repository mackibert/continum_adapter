<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/NameValidator.php';

/**
 * Sehr schlanker Regressionstest ohne externes Test-Framework.
 *
 * Aufruf:
 *   php tests/name_validator_tests.php
 */

$tests = [
    [
        'name' => 'Trim + Mc-Korrektur',
        'input' => ' Mcdonalds ',
        'expectedCorrected' => 'McDonalds',
        'mustHaveCodes' => ['name_trim', 'name_case'],
        'mustNotHaveCodes' => ['name_length'],
    ],
    [
        'name' => 'All-Caps Mc',
        'input' => 'MCDONALDS',
        'expectedCorrected' => 'McDonalds',
        'mustHaveCodes' => ['name_case'],
        'mustNotHaveCodes' => ['name_format'],
    ],
    [
        'name' => 'ASCII Apostroph',
        'input' => "O'Connor",
        'expectedCorrected' => "O'Connor",
        'mustHaveCodes' => [],
        'mustNotHaveCodes' => ['name_format', 'name_blocked_chars'],
    ],
    [
        'name' => 'Typografischer Apostroph',
        'input' => "D’Arcy",
        'expectedCorrected' => "D’Arcy",
        'mustHaveCodes' => [],
        'mustNotHaveCodes' => ['name_format', 'name_blocked_chars'],
    ],
    [
        'name' => 'Bindestrichname',
        'input' => 'Jean-Luc',
        'expectedCorrected' => 'Jean-Luc',
        'mustHaveCodes' => [],
        'mustNotHaveCodes' => ['name_format'],
    ],
    [
        'name' => 'Unicode Name',
        'input' => 'Иван',
        'expectedCorrected' => 'Иван',
        'mustHaveCodes' => [],
        'mustNotHaveCodes' => ['name_format'],
    ],
    [
        'name' => 'Mononym mit 1 Zeichen erlaubt',
        'input' => 'A',
        'expectedCorrected' => 'A',
        'mustHaveCodes' => [],
        'mustNotHaveCodes' => ['name_length'],
    ],
    [
        'name' => 'Code-Symbol + Zahl markiert',
        'input' => 'Max_1',
        'expectedCorrected' => 'Max_1',
        'mustHaveCodes' => ['name_blocked_chars', 'name_format'],
        'mustNotHaveCodes' => [],
    ],
    [
        'name' => 'Zu lang > 255',
        'input' => str_repeat('Ä', 260),
        'expectedCorrected' => str_repeat('Ä', 260),
        'mustHaveCodes' => ['name_length'],
        'mustNotHaveCodes' => [],
    ],
];

$failed = 0;
$passed = 0;

foreach ($tests as $t) {
    $result = NameValidator::check($t['input']);
    $codes = array_map(static fn(array $m): string => $m['code'], $result['messages']);

    $errors = [];
    if ($result['corrected'] !== $t['expectedCorrected']) {
        $errors[] = 'Korrektur ungleich erwartet';
    }

    foreach ($t['mustHaveCodes'] as $code) {
        if (!in_array($code, $codes, true)) {
            $errors[] = 'Fehlender Code: ' . $code;
        }
    }

    foreach ($t['mustNotHaveCodes'] as $code) {
        if (in_array($code, $codes, true)) {
            $errors[] = 'Unerwarteter Code: ' . $code;
        }
    }

    if ($errors === []) {
        $passed++;
        echo "OK   - {$t['name']}\n";
    } else {
        $failed++;
        echo "FAIL - {$t['name']}\n";
        foreach ($errors as $e) {
            echo "  * {$e}\n";
        }
        echo '  Input:     ' . $t['input'] . "\n";
        echo '  Corrected: ' . $result['corrected'] . "\n";
        echo '  Codes:     ' . implode(', ', $codes) . "\n";
    }
}

echo "\nErgebnis: {$passed} OK, {$failed} FAIL\n";
exit($failed === 0 ? 0 : 1);
