<?php
declare(strict_types=1);
require_once __DIR__ . '/order_number_check.php';
require_once __DIR__ . '/shopping_audit.php';
require_once __DIR__ . '/shopping_recovery.php';

function orderNumberRecoveryPlan(PDO $db, string $number): array
{
    $numbers = orderNumberCheckParse($number);
    if (count($numbers) !== 1 || $numbers[0] !== $number) {
        throw new RuntimeException('Eine normalisierte vollständige Bestellnummer ist erforderlich.');
    }
    if (orderNumberCheck($db, [$number])[0]['positions'] > 0) {
        throw new RuntimeException('Die Bestellung ist bereits in z2 vorhanden. Es wird nichts ergänzt.');
    }
    $suffix = substr($number, strrpos($number, '-') + 1);
    if (strlen($suffix) > 10 || (float)$suffix > 2147483647) throw new RuntimeException('Bestellnummer außerhalb des Shopping-Nummernbereichs.');
    $stmt = $db->prepare('SELECT sessionid FROM shoppingsession WHERE ordernumber=?');
    $stmt->execute([$suffix]);
    $sessions = array_values(array_unique($stmt->fetchAll(PDO::FETCH_COLUMN)));
    if (count($sessions) !== 1 || trim((string)$sessions[0]) === '') {
        throw new RuntimeException('Keine eindeutige Shopping-Session zur Bestellnummer gefunden.');
    }
    $cached = ['kind' => 'session', 'state' => 'missing_order', 'sid' => (string)$sessions[0], 'numbers' => [$suffix],
        'requested_identifier' => $number];
    $plan = (new ShoppingRecovery($db))->plan($cached);
    if ($plan['identifikation'] !== $number) {
        throw new RuntimeException('Shopping-Zahlungsart ergibt ' . $plan['identifikation'] . ', nicht ' . $number . '. Keine automatische Anlage.');
    }
    return ['cached' => $cached, 'plan' => $plan];
}
