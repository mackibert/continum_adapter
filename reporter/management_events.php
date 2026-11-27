<?php
declare(strict_types=1);

function managementEventData(PDO $db, string $today): array
{
    $result = ['count' => null, 'next' => null, 'count_error' => false, 'next_error' => false];
    try {
        $result['count'] = (int)$db->query('SELECT COUNT(*) FROM `event`')->fetchColumn();
    } catch (Throwable $error) {
        $result['count_error'] = true;
        error_log('Management event count: ' . get_class($error));
    }
    try {
        $query = $db->prepare('SELECT id,event_id,date_intern,date_extern,time,thema,topic,city,location FROM `event`
            WHERE date_intern >= :today ORDER BY date_intern ASC,time ASC,id ASC LIMIT 1');
        $query->execute([':today' => $today]);
        $result['next'] = $query->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $error) {
        $result['next_error'] = true;
        error_log('Management next event: ' . get_class($error));
    }
    return $result;
}