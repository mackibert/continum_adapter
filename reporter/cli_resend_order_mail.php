<?php

declare(strict_types=1);

// Nur fuer CLI gedacht.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/mailer.php';

function usage(): void
{
    echo "Usage:\n";
    echo "  php cli_resend_order_mail.php --order-id B2020-353865 [--to mail@example.org] [--dry-run]\n";
    echo "  php cli_resend_order_mail.php --id 12345 [--to mail@example.org] [--dry-run]\n";
}

/**
 * @return array<int, array<string,mixed>>
 */
function loadOrderRows(PDO $db, ?int $id, ?string $orderId): array
{
    if ($orderId !== null && $orderId !== '') {
        $st = $db->prepare("SELECT * FROM z2 WHERE identifikation = :idf ORDER BY id ASC");
        $st->execute([':idf' => $orderId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($rows)) {
            return $rows;
        }
        throw new RuntimeException("Keine Bestellung zu order_id/identifikation gefunden: {$orderId}");
    }

    if ($id !== null && $id > 0) {
        $st = $db->prepare("SELECT * FROM z2 WHERE id = :id LIMIT 1");
        $st->execute([':id' => $id]);
        $order = $st->fetch(PDO::FETCH_ASSOC);
        if (!$order) {
            throw new RuntimeException("Keine Bestellung zur id gefunden: {$id}");
        }

        $ident = trim((string)($order['identifikation'] ?? ''));
        if ($ident !== '') {
            $st2 = $db->prepare("SELECT * FROM z2 WHERE identifikation = :idf ORDER BY id ASC");
            $st2->execute([':idf' => $ident]);
            $rows = $st2->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($rows)) {
                return $rows;
            }
        }
        return [$order];
    }

    throw new RuntimeException('Bitte --order-id oder --id angeben.');
}

/**
 * Nutzt dieselbe Datenlogik wie reporter/bestellungen.php (resend_mail),
 * nur ohne Session/CSRF fuer den CLI-Betrieb.
 *
 * @param array<int, array<string,mixed>> $rows
 * @return array{recipient:string,subject:string,html:string,ident:string}
 */
function buildConfirmationMail(array $rows): array
{
    $order = $rows[0];

    $ident = trim((string)($order['identifikation'] ?? ''));
    if ($ident === '') {
        $ident = 'MANUELL-' . (int)($order['id'] ?? 0);
    }

    $recipient = '';
    foreach ($rows as $r) {
        $candidate = trim((string)($r['email'] ?? ''));
        if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
            $recipient = $candidate;
            break;
        }
    }
    if ($recipient === '') {
        throw new RuntimeException('Keine gueltige Empfaenger-E-Mail in der Bestellung gefunden.');
    }

    $fullName = trim(((string)($order['vorname'] ?? '')) . ' ' . ((string)($order['nachname'] ?? '')));
    if ($fullName === '') {
        $fullName = $recipient;
    }

    $lineItems = [];
    $sum = 0.0;
    foreach ($rows as $r) {
        $qty = max(1, (int)($r['anzahlprivate'] ?? 1));
        $name = trim((string)($r['medium'] ?? 'Artikel'));
        if ($name === '') {
            $name = 'Artikel';
        }
        $itemId = trim((string)($r['mediumcodierung'] ?? ''));
        $line = round((float)($r['betrag'] ?? 0), 2);
        $sum += $line;
        $lineItems[] = [
            'name' => $name,
            'item_id' => $itemId,
            'qty' => $qty,
            'line' => $line,
        ];
    }

    $anrede = trim((string)($order['anrede'] ?? ''));
    $titel = trim((string)($order['titel'] ?? ''));
    $vorname = trim((string)($order['vorname'] ?? ''));
    $nachname = trim((string)($order['nachname'] ?? ''));
    $nameLine = trim(implode(' ', array_filter([$anrede, $titel, $vorname, $nachname], static fn($v) => $v !== '')));
    if ($nameLine === '') {
        $nameLine = $fullName;
    }

    $addrParts = [];
    if ($nameLine !== '') {
        $addrParts[] = e($nameLine);
    }
    $street = trim((string)($order['strasse'] ?? ''));
    if ($street !== '') {
        $addrParts[] = e($street);
    }
    $cityLine = trim((string)($order['plz'] ?? '') . ' ' . (string)($order['ort'] ?? ''));
    if ($cityLine !== '') {
        $addrParts[] = e($cityLine);
    }
    $country = trim((string)($order['land'] ?? ''));
    if ($country !== '') {
        $addrParts[] = e($country);
    }
    if ($recipient !== '') {
        $addrParts[] = e($recipient);
    }
    $userBlock = implode('<br />', $addrParts);

    $paymentMethod = trim((string)($order['zahlungsmethode'] ?? ''));

    $subject = 'Bestellbestaetigung ' . $ident;
    $html = buildOrderConfirmationHtml($fullName, $ident, $lineItems, $sum, [
        'salutation' => $nameLine,
        'title' => 'Lieferadresse',
        'user' => $userBlock,
        'payment_method' => $paymentMethod,
    ]);

    return [
        'recipient' => $recipient,
        'subject' => $subject,
        'html' => $html,
        'ident' => $ident,
    ];
}

$opts = getopt('', ['order-id:', 'order_id:', 'id:', 'to:', 'dry-run', 'dry_run', 'help']);
if (isset($opts['help'])) {
    usage();
    exit(0);
}

$orderId = isset($opts['order-id'])
    ? trim((string)$opts['order-id'])
    : (isset($opts['order_id']) ? trim((string)$opts['order_id']) : null);
$id = isset($opts['id']) ? (int)$opts['id'] : null;
$overrideTo = isset($opts['to']) ? trim((string)$opts['to']) : '';
$dryRun = isset($opts['dry-run']) || isset($opts['dry_run']);

try {
    $db = getDb();
    $rows = loadOrderRows($db, $id, $orderId);
    $mail = buildConfirmationMail($rows);

    if ($overrideTo !== '') {
        if (!filter_var($overrideTo, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Ungueltige --to Adresse: ' . $overrideTo);
        }
        $mail['recipient'] = $overrideTo;
    }

    echo "Order ident: " . $mail['ident'] . "\n";
    echo "Recipient  : " . $mail['recipient'] . "\n";
    echo "Subject    : " . $mail['subject'] . "\n";
    echo "Rows       : " . count($rows) . "\n";

    if ($dryRun) {
        echo "\nDRY RUN: Kein Versand durchgefuehrt.\n";
        exit(0);
    }

    $mailer = new SmtpMailer();
    $source = 'cli_resend_order_mail | ident:' . $mail['ident'];
    $ok = $mailer->sendAndLog($db, $mail['recipient'], $mail['subject'], $mail['html'], $source);

    if (!$ok) {
        $errs = $mailer->getErrors();
        $msg = !empty($errs) ? implode('; ', $errs) : 'SMTP-Versand fehlgeschlagen.';
        throw new RuntimeException($msg);
    }

    echo "\nOK: Bestellmail erneut versendet.\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, "FEHLER: " . $e->getMessage() . "\n");
    exit(1);
}
