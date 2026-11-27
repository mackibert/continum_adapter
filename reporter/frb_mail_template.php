<?php

declare(strict_types=1);

/**
 * Rendert ein FRB-Mail-Template mit den Daten einer Fundraisingbox-Transaktion.
 *
 * Die Template-Datei selbst bleibt unverändert; ersetzt wird ausschließlich
 * der für den Versand erzeugte HTML-String.
 */
function renderFrbMailTemplate(string $templateFile, array $frb): string
{
    if (!is_file($templateFile) || !is_readable($templateFile)) {
        throw new RuntimeException("Mail-Template nicht lesbar: {$templateFile}");
    }

    $template = file_get_contents($templateFile);
    if ($template === false) {
        throw new RuntimeException("Mail-Template nicht lesbar: {$templateFile}");
    }

    $anrede = match ((string)($frb['salutation'] ?? '')) {
        'Mr.'        => 'Herr',
        'Mrs.', 'Ms.' => 'Frau',
        default      => '',
    };

    $lieber = match ($anrede) {
        'Herr'  => 'Sehr geehrter Herr',
        'Frau'  => 'Sehr geehrte Frau',
        default => 'Sehr geehrte/r',
    };

    $intervallMap = [
        'monthly'   => 'monatliche',
        'yearly'    => 'jährliche',
        'annually'  => 'jährliche',
        'quarterly' => 'vierteljährliche',
        'once'      => 'einmalige',
        'one-time'  => 'einmalige',
        '-'         => 'einmalige',
    ];
    $rhythmus  = (string)($frb['rhythm'] ?? '');
    $intervall = $intervallMap[strtolower(trim($rhythmus))]
        ?? ($rhythmus !== '' ? $rhythmus : 'einmalige');

    $replacements = [
        '{{LIEBER}}'    => $lieber,
        '{{NACHNAME}}'  => (string)($frb['last_name'] ?? ''),
        '{{INTERVALL}}' => 'intervall',
        '{{BETRAG}}'    => number_format((float)($frb['amount'] ?? 0), 2, ',', '.'),
        '{{MAIL}}'      => (string)($frb['email'] ?? ''),
        '{{PASSWORD}}'  => '',
    ];

    return str_replace(array_keys($replacements), array_values($replacements), $template);
}
