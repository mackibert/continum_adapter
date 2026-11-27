<?php
declare(strict_types=1);

/** Validate data, not HTML-encode it: encoding belongs at the output boundary. */
function memberDataErrors(array $data): array
{
    $limits = [
        'firstname' => 100, 'lastname' => 100, 'name' => 255,
        'salutation' => 50, 'title' => 100, 'email' => 255,
        'street' => 255, 'streetno' => 50, 'zipcode' => 20, 'city' => 100, 'country' => 100,
        'streetneu' => 255, 'housenumberneu' => 50, 'zipcodeneu' => 20,
        'cityneu' => 100, 'countryneu' => 100, 'username' => 255, 'userid' => 255,
    ];
    $errors = [];
    foreach ($limits as $field => $limit) {
        if (!array_key_exists($field, $data) || $data[$field] === null) continue;
        $value = $data[$field];
        if (!is_string($value) || preg_match('//u', $value) !== 1) {
            $errors[] = $field . ': gueltiger UTF-8-Text erforderlich.';
            continue;
        }
        if (mb_strlen($value, 'UTF-8') > $limit) {
            $errors[] = $field . ': maximal ' . $limit . ' Zeichen erlaubt.';
        }
        if (preg_match('/[<>\p{Cc}]/u', $value)) {
            $errors[] = $field . ': HTML-Markup und Steuerzeichen sind nicht erlaubt.';
        }
        if ($field === 'email' && $value !== '' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'email: gueltige E-Mail-Adresse erforderlich.';
        }
    }
    return $errors;
}

function frbNormalizeRaw(array $raw): array
{
    $text = static function (mixed $value): ?string {
        if ($value === null) return null;
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new InvalidArgumentException('FRB-Textfeld hat einen ungueltigen Datentyp.');
        }
        return (string)$value;
    };
    foreach (explode(' ', 'id person_id transaction_id salutation first_name last_name title email address post_code city country phone birthday company_name amount interval receipt_status source_name fb_type_id fb_source_id bank_iban bank_bic bank_account_owner bank_country created_at') as $key) {
        if (array_key_exists($key, $raw)) $raw[$key] = $text($raw[$key]);
    }
    if (isset($raw['meta_info']) && is_array($raw['meta_info'])) {
        foreach (['item_name', 'message', 'raw_title'] as $key) {
            if (array_key_exists($key, $raw['meta_info'])) $raw['meta_info'][$key] = $text($raw['meta_info'][$key]);
        }
    }
    foreach (['fb_donation_custom_fields', 'fb_person_custom_fields'] as $key) {
        if (!isset($raw[$key])) continue;
        if (!is_array($raw[$key])) throw new InvalidArgumentException('FRB-Custom-Fields muessen eine Liste sein.');
        foreach ($raw[$key] as &$field) {
            if ($field === null) continue;
            if (!is_array($field)) throw new InvalidArgumentException('FRB-Custom-Field muss ein Objekt sein.');
            foreach (['id', 'name', 'value'] as $property) {
                if (array_key_exists($property, $field)) $field[$property] = $text($field[$property]);
            }
        }
        unset($field);
    }
    return $raw;
}

/** FRB and legacy stored records cross the same trust boundary on every import. */
function frbValidateRecord(array $record): void
{
    $map = [
        'first_name' => 'firstname', 'last_name' => 'lastname', 'email' => 'email',
        'salutation' => 'salutation', 'title' => 'title', 'address' => 'street',
        'hausnummer' => 'streetno', 'post_code' => 'zipcode', 'city' => 'city', 'country' => 'country',
    ];
    $member = [];
    foreach ($map as $source => $target) {
        if (array_key_exists($source, $record)) {
            $member[$target] = $record[$source] === '-' ? '' : $record[$source];
        }
    }
    $errors = memberDataErrors($member);
    $limits = [
        'transaction_id' => 100, 'person_id' => 100, 'salutation' => 50,
        'first_name' => 100, 'last_name' => 100, 'title' => 100, 'email' => 255,
        'address' => 255, 'hausnummer' => 50, 'post_code' => 20, 'city' => 100, 'country' => 100,
        'phone' => 100, 'birthday' => 50, 'company_name' => 255, 'amount' => 50, 'rhythm' => 50,
        'receipt_status' => 100, 'source_name' => 255, 'fb_type_id' => 100, 'fb_source_id' => 100,
        'bank_iban' => 50, 'bank_bic' => 50, 'bank_account_owner' => 255, 'bank_country' => 50,
        'nachricht' => 16000, 'mitglied' => 100, 'anmerkungen' => 16000,
        'created_at' => 20, 'fetched_at' => 50, 'raw_json' => 4194304,
    ];
    foreach ($limits as $field => $limit) {
        $value = $record[$field] ?? null;
        if ($value === null) continue;
        if (!is_string($value) || preg_match('//u', $value) !== 1) {
            $errors[] = $field . ': gueltiger UTF-8-Text erforderlich.';
            continue;
        }
        if (mb_strlen($value, 'UTF-8') > $limit || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) {
            $errors[] = $field . ': Laenge oder Steuerzeichen ungueltig.';
        }
    }
    if ($errors) throw new InvalidArgumentException('FRB-Daten ungueltig: ' . implode(' ', array_unique($errors)));
}
