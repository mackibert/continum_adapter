<?php
declare(strict_types=1);

/**
 * GobXml: baut das Navision/GOB-XML wie sendToGOB() im Java-Code.
 *
 * **Wichtig:** Im Java-Original ist der HTTP-Send (`callHTTPPut`) auskommentiert
 * — das XML wird nur in stdout geschrieben. Wir behalten dieses Verhalten bei
 * und reichen das XML stattdessen ans Monitoring weiter, sodass der DHS-Adapter
 * sehen kann, was in NAV gehen würde.
 *
 * Falls der NAV-Send irgendwann reaktiviert werden soll: siehe send() unten.
 */
final class GobXml
{
    /**
     * Baut das fb_transaction-XML zusammen.
     *
     * @param array<string,mixed> $f FRBObject
     * @param array<string,mixed> $u User
     */
    public static function build(array $f, array $u): string
    {
        $x = '<fb_transaction>';
        $x .= '<token></token><is_test>1</is_test><parent_url></parent_url>';
        $x .= self::tag('transaction_id', $f['transaction_id'] ?? '');
        $x .= '<fb_source_id type="integer">' . self::esc((string)($f['fb_source_id'] ?? '')) . '</fb_source_id>';
        $x .= self::tag('source_name', $f['source_name'] ?? '');
        $x .= '<fb_project_id type="integer"></fb_project_id>';
        $x .= '<fb_type_id type="integer">' . self::esc((string)($f['fb_type_id'] ?? '')) . '</fb_type_id>';
        $x .= self::tag('type_promotion_code', $f['type_promotion_code'] ?? '');
        $x .= self::tag('amount', $f['amount'] ?? '');
        $x .= self::tag('currency', $f['currency'] ?? 'EUR');
        $x .= '<interval type="integer">' . self::esc((string)($f['rhythm'] ?? '')) . '</interval>';
        $x .= '<fb_donation_id type="integer">' . self::esc((string)($f['fb_donation_id'] ?? '')) . '</fb_donation_id>';
        $x .= self::tag('by_recurring', $f['fb_recurring_payment_id'] ?? '');
        $x .= '<fb_recurring_payment_id type="integer">' . self::esc((string)($f['fb_recurring_payment_id'] ?? '')) . '</fb_recurring_payment_id>';
        $x .= self::tag('receipt_status', $f['receipt_status'] ?? '');

        $x .= '<fb_donation_custom_fields>';
        $x .= '<fb_custom_field>';
        $x .= '<id type="integer">6053</id>';
        $x .= '<name>Anmerkung</name>';
        $x .= self::tag('value', $f['nachricht'] ?? '');
        $x .= '</fb_custom_field>';
        $x .= '</fb_donation_custom_fields>';

        $x .= self::tag('salutation',         $u['salutation'] ?? '');
        $x .= self::tag('title',              $u['title'] ?? '');
        $x .= self::tag('first_name',         $u['firstname'] ?? '');
        $x .= self::tag('last_name',          $u['lastname'] ?? '');
        $x .= self::tag('birthday',           $u['birthdate'] ?? '');
        $x .= self::tag('email',              $u['email'] ?? '');
        $x .= self::tag('address',            $u['street'] ?? '');
        $x .= self::tag('post_code',          $u['zipcode'] ?? '');
        $x .= self::tag('city',               $u['city'] ?? '');
        $x .= self::tag('country',            $u['country'] ?? '');
        $x .= self::tag('bank_account_owner', $f['bank_account_owner'] ?? '');
        $x .= self::tag('bank_iban',          $f['bank_iban'] ?? '');
        $x .= self::tag('bank_bic',           $f['bank_bic'] ?? '');
        $x .= self::tag('bank_country',       $f['bank_country'] ?? '');

        $x .= '<fb_person_custom_fields>';
        $x .= '<fb_custom_field>';
        $x .= '<id type="integer">10304</id>';
        $x .= '<name>Hausnummer</name>';
        $x .= self::tag('value', $u['streetno'] ?? '');
        $x .= '</fb_custom_field>';
        $x .= '<fb_custom_field>';
        $x .= '<id type="integer">6052</id>';
        $x .= '<name>Titel</name>';
        $x .= self::tag('value', $u['title'] ?? '');
        $x .= '</fb_custom_field>';
        $x .= '</fb_person_custom_fields>';

        $x .= '</fb_transaction>';
        return $x;
    }

    /**
     * Optionaler Send-Pfad (im Java-Original auskommentiert).
     * Wird nur ausgeführt, wenn GOB_SEND_ENABLED=true in der .env.
     */
    public static function maybeSend(string $xml): void
    {
        if (!Config::bool('GOB_SEND_ENABLED', false)) {
            return;
        }
        $url = (string)Config::get('GOB_URL', '');
        $user = (string)Config::get('GOB_USER', '');
        $pass = (string)Config::get('GOB_PASS', '');
        if ($url === '' || $user === '') {
            return;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $xml,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/xml'],
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => $user . ':' . $pass,
            CURLOPT_TIMEOUT => 10,
        ]);
        curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        Log::audit('INFO', 'gob: xml sent', ['http' => $http]);
    }

    private static function tag(string $name, mixed $val): string
    {
        return "<{$name}>" . self::esc((string)$val) . "</{$name}>";
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
