<?php
declare(strict_types=1);

function baDumpMapSourceRow(array $row): array
{
    $number = trim((string)($row['B_NR'] ?? ''));
    $email = trim((string)($row['EMAIL'] ?? ''));

    return [
        'baid' => $row['B_NR'] ?? null,
        'memberid' => $row['KDNR'] ?? null,
        'salutation' => $row['ANR'] ?? null,
        'title' => $row['TITEL'] ?? null,
        'firstname' => $row['VORNAME'] ?? null,
        'lastname' => $row['NACHNAME'] ?? null,
        'company1' => $row['FIRMBEZ1'] ?? null,
        'company2' => $row['FIRMBEZ2'] ?? null,
        'zipcode' => $row['PLZ_N'] ?? null,
        'city' => $row['ORT'] ?? null,
        'street' => $row['STRASSE'] ?? null,
        'phone' => $row['TELEFON'] ?? null,
        'fax' => $row['FAX'] ?? null,
        'mobile' => $row['HANDY'] ?? null,
        'email' => $email !== '' ? $email : (string)($row['KDNR'] ?? ''),
        'country' => '',
        'password' => strlen($number) < 4 ? str_pad($number, 4, '0', STR_PAD_LEFT) : $number,
        'role' => '',
        'status' => '',
        'streetno' => '',
        'userid' => '',
        'addressaddition' => '',
        'maincontact' => '',
        'plzliste' => '',
    ];
}
