<?php
declare(strict_types=1);

function managementBaInterfaceState(?array $latest, int $now, int $maxAge = 5400): array
{
    if (!$latest) return ['label' => 'Unbekannt', 'style' => 'secondary'];
    if ($latest['state'] === 'failed') return ['label' => 'Fehler', 'style' => 'danger'];
    $timestamp = strtotime((string)($latest['finished_at'] ?: $latest['started_at']));
    if (!$timestamp || $now - $timestamp > $maxAge) return ['label' => 'Veraltet', 'style' => 'warning'];
    if ($latest['state'] === 'processing') return ['label' => 'Import läuft', 'style' => 'info'];
    return $latest['state'] === 'succeeded'
        ? ['label' => 'Letzter Import erfolgreich', 'style' => 'success']
        : ['label' => 'Unbekannt', 'style' => 'secondary'];
}

function managementBaData(PDO $db): array
{
    $result = ['count' => null, 'updated_at' => null, 'update_source' => 'Nicht ermittelbar', 'interfaces' => []];
    try {
        $result['count'] = (int)$db->query('SELECT COUNT(*) FROM `ba`')->fetchColumn();
        $columns = $db->query('SHOW COLUMNS FROM `ba`')->fetchAll(PDO::FETCH_ASSOC);
        foreach (['updated_at', 'timestamp', 'ts', 'update'] as $candidate) {
            foreach ($columns as $column) {
                if (strcasecmp($column['Field'], $candidate) !== 0 || !preg_match('/^(date|datetime|timestamp)\b/i', $column['Type'])) continue;
                $field = $column['Field'];
                $result['updated_at'] = $db->query('SELECT MAX(`' . $field . '`) FROM `ba`')->fetchColumn() ?: null;
                $result['update_source'] = 'Datenstand aus ba.' . $field . ' (kein Importnachweis)';
                break 2;
            }
        }
    } catch (Throwable $error) {
        error_log('Management BA count: ' . get_class($error));
    }
    foreach (['rf_aktionspartner_runs' => 'Aktionspartner', 'rf_ba_runs' => 'Beauftragte', 'rf_lksk_runs' => 'LKSK', 'rf_ba_bestellungen_runs' => 'Bestellungen / Material'] as $table => $label) {
        $item = ['label' => $label, 'latest' => null, 'last_success' => null, 'status' => managementBaInterfaceState(null, time())];
        try {
            $item['latest'] = $db->query('SELECT state, started_at, finished_at, result_http FROM `' . $table . '` ORDER BY started_at DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: null;
            $item['last_success'] = $db->query("SELECT MAX(finished_at) FROM `" . $table . "` WHERE state='succeeded'")->fetchColumn() ?: null;
            $item['status'] = managementBaInterfaceState($item['latest'], time());
        } catch (Throwable $error) {
            error_log('Management BA interface ' . $table . ': ' . get_class($error));
        }
        $result['interfaces'][] = $item;
    }
    return $result;
}