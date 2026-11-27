<?php
declare(strict_types=1);

function ordersLiveBounds(string $period, DateTimeImmutable $now): array
{
    $start = match ($period) {
        'day' => $now->setTime(0, 0),
        'week' => $now->modify('monday this week')->setTime(0, 0),
        'month' => $now->modify('first day of this month')->setTime(0, 0),
        'year' => $now->setDate((int)$now->format('Y'), 1, 1)->setTime(0, 0),
        default => throw new InvalidArgumentException('Ungültiger Zeitraum.'),
    };
    return [$start->format('Y-m-d H:i:s'), $now->format('Y-m-d H:i:s')];
}

function ordersLiveCatalog(PDO $db): array
{
    $codes = $names = [];
    foreach (['item', 'item_ap'] as $table) {
        try {
            $rows = $db->query("SELECT item_id, name FROM $table WHERE item_id <> '' ORDER BY item_id, name");
        } catch (PDOException $error) {
            if ($table === 'item_ap' && ($error->errorInfo[1] ?? null) === 1146) {
                continue;
            }
            throw $error;
        }
        $tableNames = [];
        foreach ($rows as $row) {
            $code = trim((string)$row['item_id']);
            $name = trim((string)$row['name']);
            $key = mb_strtolower($code, 'UTF-8');
            $codes[$key] ??= ['code' => $code, 'name' => $name !== '' ? $name : $code];
            if ($name !== '') {
                $tableNames[mb_strtolower($name, 'UTF-8')][$key] = true;
            }
        }
        foreach ($tableNames as $name => $matches) {
            if (!array_key_exists($name, $names)) {
                $names[$name] = count($matches) === 1 ? array_key_first($matches) : null;
            }
        }
    }
    return [$codes, $names];
}

function ordersLiveArticle(array $catalog, array $row): array
{
    [$codes, $names] = $catalog;
    $medium = trim((string)$row['medium']);
    $coding = trim((string)$row['mediumcodierung']);
    foreach ([$coding, $medium, explode(' ', $medium, 2)[0]] as $candidate) {
        $key = mb_strtolower($candidate, 'UTF-8');
        if (isset($codes[$key])) {
            return $codes[$key];
        }
    }
    foreach ([$medium, $coding] as $candidate) {
        $key = $names[mb_strtolower($candidate, 'UTF-8')] ?? null;
        if ($key !== null) {
            return $codes[$key];
        }
    }
    return ['code' => '', 'name' => ($medium !== '' ? $medium : $coding) ?: 'Unbekannter Artikel'];
}

function ordersLiveRanking(PDO $db, string $period, DateTimeImmutable $now): array
{
    $bounds = ordersLiveBounds($period, $now);
    $catalog = ordersLiveCatalog($db);
    $stmt = $db->prepare('SELECT medium, mediumcodierung, SUM(anzahlprivate) AS qty
        FROM z2 WHERE `timestamp` >= ? AND `timestamp` <= ? AND anzahlprivate > 0
        GROUP BY medium, mediumcodierung');
    $stmt->execute($bounds);
    $totals = [];
    foreach ($stmt as $row) {
        $article = ordersLiveArticle($catalog, $row);
        $key = $article['code'] !== '' ? 'code:' . $article['code'] : 'name:' . mb_strtolower($article['name'], 'UTF-8');
        $totals[$key] ??= $article + ['qty' => 0];
        $totals[$key]['qty'] += (int)$row['qty'];
    }
    $items = array_values($totals);
    usort($items, static fn(array $a, array $b): int => ($b['qty'] <=> $a['qty'])
        ?: strnatcasecmp($a['name'], $b['name']) ?: strcmp($a['code'], $b['code']));
    return ['items' => $items, 'total' => array_sum(array_column($items, 'qty'))];
}

function ordersLiveRecent(PDO $db): array
{
    $orders = $numbers = $singleIds = [];
    $cursor = [];
    do {
        $where = $cursor === [] ? '' : ' AND (`timestamp` < ? OR (`timestamp` = ? AND id < ?))';
        $stmt = $db->prepare("SELECT id, identifikation, `timestamp` FROM z2
            WHERE `timestamp` IS NOT NULL $where ORDER BY `timestamp` DESC, id DESC LIMIT 200");
        $stmt->execute($cursor);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $number = (string)$row['identifikation'];
            $key = trim($number) === '' ? 'id:' . $id : 'order:' . mb_strtolower(rtrim($number), 'UTF-8');
            if (!isset($orders[$key])) {
                $orders[$key] = ['id' => $id, 'number' => trim($number), 'at' => $row['timestamp'], 'items' => []];
                if (trim($number) === '') {
                    $singleIds[] = $id;
                } else {
                    $numbers[] = $number;
                }
            }
            $cursor = [$row['timestamp'], $row['timestamp'], $id];
            if (count($orders) === 20) {
                break;
            }
        }
    } while (count($orders) < 20 && count($rows) === 200);

    if ($orders === []) {
        return [];
    }
    $catalog = ordersLiveCatalog($db);
    $clauses = [];
    foreach (['identifikation' => $numbers, 'id' => $singleIds] as $column => $values) {
        if ($values !== []) {
            $clauses[] = "$column IN (" . implode(',', array_fill(0, count($values), '?')) . ')';
        }
    }
    $stmt = $db->prepare('SELECT id, identifikation, medium, mediumcodierung, anzahlprivate FROM z2 WHERE '
        . implode(' OR ', $clauses) . ' ORDER BY id');
    $stmt->execute(array_merge($numbers, $singleIds));
    foreach ($stmt as $row) {
        $number = (string)$row['identifikation'];
        $key = trim($number) === '' ? 'id:' . $row['id'] : 'order:' . mb_strtolower(rtrim($number), 'UTF-8');
        if (isset($orders[$key])) {
            $orders[$key]['items'][] = ordersLiveArticle($catalog, $row) + ['qty' => (int)$row['anzahlprivate']];
        }
    }
    return array_values($orders);
}

function ordersLiveTransmits(string $file): array
{
    if (!is_file($file) || ($handle = @fopen($file, 'rb')) === false) {
        throw new RuntimeException('Das BC-Versandprotokoll fehlt oder ist nicht lesbar.');
    }
    try {
        $size = fstat($handle)['size'] ?? null;
        if ($size === null || fseek($handle, max(0, $size - 65536)) !== 0) {
            throw new RuntimeException('Das BC-Versandprotokoll konnte nicht gelesen werden.');
        }
        $tail = stream_get_contents($handle, 65536);
        if ($tail === false) {
            throw new RuntimeException('Das BC-Versandprotokoll konnte nicht gelesen werden.');
        }
    } finally {
        fclose($handle);
    }
    $lines = explode("\n", $tail);
    array_pop($lines); // Noch nicht vollständig geschriebene Zeile.
    if ($size > 65536) {
        array_shift($lines);
    }
    $entries = [];
    foreach (array_reverse($lines) as $line) {
        $fields = str_getcsv(rtrim($line, "\r"), ';', '"', '');
        if (count($fields) !== 3 || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $fields[0] . ' ' . $fields[1])) {
            continue;
        }
        $entries[] = ['at' => $fields[0] . ' ' . $fields[1], 'article' => $fields[2]];
        if (count($entries) === 25) {
            break;
        }
    }
    if ($entries === [] && trim(implode("\n", $lines)) !== '') {
        throw new RuntimeException('Das BC-Versandprotokoll enthält keine lesbaren Einträge.');
    }
    return $entries;
}
