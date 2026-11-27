<?php
declare(strict_types=1);
require_once __DIR__ . '/../management_beauftragte.php';
$now = strtotime('2026-10-10 12:00:00');
$latest = ['state' => 'succeeded', 'started_at' => '2026-10-10 11:55:00', 'finished_at' => '2026-10-10 11:56:00'];
if (managementBaInterfaceState($latest, $now)['style'] !== 'success') throw new RuntimeException('Recent success missing');
$latest['finished_at'] = '2026-10-09 11:56:00';
if (managementBaInterfaceState($latest, $now)['label'] !== 'Veraltet') throw new RuntimeException('Stale import green');
$latest['state'] = 'failed';
if (managementBaInterfaceState($latest, $now)['style'] !== 'danger') throw new RuntimeException('Failure missing');
if (managementBaInterfaceState(null, $now)['label'] !== 'Unbekannt') throw new RuntimeException('Missing evidence green');
$latest['state'] = 'processing'; $latest['finished_at'] = null;
if (managementBaInterfaceState($latest, $now)['label'] !== 'Import läuft') throw new RuntimeException('Processing missing');
echo "Management BA status checks passed.\n";