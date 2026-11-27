<?php
declare(strict_types=1);

function managementOrderPeriods(string $today): array
{
    $end = new DateTimeImmutable($today);
    $periods = [];
    foreach ([7, 30] as $days) {
        $start = $end->modify('-' . ($days - 1) . ' days');
        $priorDate = static function (DateTimeImmutable $date): DateTimeImmutable {
            $year = (int)$date->format('Y') - 1;
            $month = (int)$date->format('m');
            $day = min((int)$date->format('d'), (int)(new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->format('t'));
            return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day));
        };
        $periods[$days] = ['from' => $start->format('Y-m-d'), 'to' => $end->format('Y-m-d'),
            'until' => $end->modify('+1 day')->format('Y-m-d'),
            'previous_from' => $priorDate($start)->format('Y-m-d'),
            'previous_to' => $priorDate($end)->format('Y-m-d'),
            'previous_until' => $priorDate($end)->modify('+1 day')->format('Y-m-d')];
    }
    return $periods;
}

function managementOrderHistory(PDO $db, string $today): array
{
    $periods = managementOrderPeriods($today);
    $query = $db->prepare("SELECT COUNT(DISTINCT NULLIF(identifikation, '')) FROM z2 WHERE timestamp >= :from AND timestamp < :until");
    foreach ($periods as &$period) {
        $query->execute([':from' => $period['from'], ':until' => $period['until']]);
        $period['count'] = (int)$query->fetchColumn();
        $query->execute([':from' => $period['previous_from'], ':until' => $period['previous_until']]);
        $period['previous_count'] = (int)$query->fetchColumn();
    }
    unset($period);
    return $periods;
}