<?php
declare(strict_types=1);

const CT_EVENTS_FILE = __DIR__ . '/data/ct_events.json';

function ctEventsPath(): string
{
    return getenv('CT_EVENTS_FILE') ?: CT_EVENTS_FILE;
}

function ctEventsRead(): array
{
    $path = ctEventsPath();
    if (!is_readable($path)) return ['active' => [], 'history' => []];
    $data = json_decode((string)file_get_contents($path), true);
    return is_array($data) ? $data + ['active' => [], 'history' => []] : ['active' => [], 'history' => []];
}

function ctEventsRecord(array $event): void
{
    $path = ctEventsPath();
    $directory = dirname($path);
    if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
        throw new RuntimeException('CT-Ereignisverzeichnis konnte nicht angelegt werden.');
    }
    $lock = fopen($path . '.lock', 'c');
    if ($lock === false) throw new RuntimeException('CT-Ereignissperre konnte nicht geöffnet werden.');
    try {
        if (!flock($lock, LOCK_EX)) throw new RuntimeException('CT-Ereignissperre fehlgeschlagen.');
        $data = ctEventsRead();
        $id = $event['source'] . ':' . $event['key'];
        $now = date('c');
        $previous = $data['active'][$id] ?? null;
        if ($event['status'] === 'error') {
            $data['active'][$id] = [
                'source' => $event['source'], 'key' => $event['key'], 'message' => $event['message'],
                'http_code' => $event['http_code'] ?? null, 'first_seen' => $previous['first_seen'] ?? $now,
                'last_seen' => $now, 'count' => (int)($previous['count'] ?? 0) + 1,
            ];
        } else {
            unset($data['active'][$id]);
        }
        $data['history'][] = [
            'source' => $event['source'], 'key' => $event['key'], 'status' => $event['status'],
            'message' => $event['message'], 'http_code' => $event['http_code'] ?? null, 'at' => $now,
        ];
        $data['history'] = array_slice($data['history'], -500);
        $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        try {
            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            if (file_put_contents($temporary, $json) === false || !rename($temporary, $path)) {
                throw new RuntimeException('CT-Ereignis konnte nicht gespeichert werden.');
            }
        } finally {
            if (is_file($temporary)) unlink($temporary);
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}