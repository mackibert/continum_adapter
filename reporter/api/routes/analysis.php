<?php
requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonError(405, 'Method not allowed');
}

$period = $_GET['period'] ?? 'all';
if (!in_array($period, ['all', '3months'], true)) {
    jsonError(400, 'Ungültiger Zeitraum (all | 3months)');
}

// ── Helpers ───────────────────────────────────────────────────────────────────

function dowLabel(int $dow): string {
    return ['Mo','Di','Mi','Do','Fr','Sa','So'][$dow] ?? '?';
}

function monthLabel(int $m): string {
    return ['','Jan','Feb','Mär','Apr','Mai','Jun','Jul','Aug','Sep','Okt','Nov','Dez'][$m] ?? '?';
}

function fillWeekdays(array $raw): array {
    $map = array_column($raw, null, 'dow');
    $out = [];
    for ($i = 0; $i < 7; $i++) {
        $out[] = [
            'dow'   => $i,
            'label' => dowLabel($i),
            'count' => (int)($map[$i]['count'] ?? 0),
            'total' => (float)($map[$i]['total'] ?? 0),
        ];
    }
    return $out;
}

function fillMonths(array $raw): array {
    $map = array_column($raw, null, 'month');
    $out = [];
    for ($m = 1; $m <= 12; $m++) {
        $out[] = [
            'month' => $m,
            'label' => monthLabel($m),
            'count' => (int)($map[$m]['count'] ?? 0),
            'total' => (float)($map[$m]['total'] ?? 0),
        ];
    }
    return $out;
}

function fillHours(array $raw): array {
    $map = array_column($raw, null, 'hour');
    $out = [];
    for ($h = 0; $h < 24; $h++) {
        $out[] = ['hour' => $h, 'label' => sprintf('%02d:00', $h), 'count' => (int)($map[$h]['count'] ?? 0)];
    }
    return $out;
}

function insights(array $weekdays, array $months, ?array $hours, bool $hasAmounts): array {
    $ins = [];
    $total = array_sum(array_column($weekdays, 'count'));
    if ($total === 0) {
        return ['Keine Daten für diesen Zeitraum.'];
    }

    // Best / worst weekday
    $sorted = $weekdays;
    usort($sorted, fn($a, $b) => $b['count'] - $a['count']);
    $best  = $sorted[0];
    $worst = end($sorted);
    $bestPct = round($best['count'] / $total * 100);
    $ins[] = "Aktivster Wochentag: **{$best['label']}** ({$best['count']} Einträge, {$bestPct}%).";
    if ($worst['count'] < $best['count']) {
        $ins[] = "Ruhigster Wochentag: **{$worst['label']}** ({$worst['count']} Einträge).";
    }

    // Weekend vs weekday
    $weCount = array_sum(array_map(fn($d) => $d['dow'] >= 5 ? $d['count'] : 0, $weekdays));
    $wdCount = $total - $weCount;
    $wePct   = round($weCount / $total * 100);
    $wdPct   = 100 - $wePct;
    if ($weCount > 0 && $wdCount > 0) {
        $avgWeekday  = $wdCount / 5;
        $avgWeekend  = $weCount / 2;
        $ratio = $avgWeekend > 0 ? round($avgWeekday / $avgWeekend, 1) : 0;
        $ins[] = "Wochentage: **{$wdPct}%**, Wochenende: **{$wePct}%** (Ø {$ratio}× mehr Aktivität pro Werktag).";
    }

    // Amount insights
    if ($hasAmounts) {
        $sortedAmt = $weekdays;
        usort($sortedAmt, fn($a, $b) => $b['total'] <=> $a['total']);
        $bestAmt = $sortedAmt[0];
        if ($bestAmt['total'] > 0) {
            $ins[] = sprintf("Höchste Gesamtsumme am: **%s** (%.2f €).", $bestAmt['label'], $bestAmt['total']);
        }
    }

    // Best month
    $sortedM = $months;
    usort($sortedM, fn($a, $b) => $b['count'] - $a['count']);
    $bestM = $sortedM[0];
    $worstM = end($sortedM);
    $totalM = array_sum(array_column($months, 'count'));
    if ($totalM > 0 && $bestM['count'] > 0) {
        $bestMPct = round($bestM['count'] / $totalM * 100);
        $ins[] = "Stärkster Monat: **{$bestM['label']}** ({$bestM['count']} Einträge, {$bestMPct}%).";
    }
    if ($worstM['count'] < $bestM['count'] && $worstM['count'] >= 0) {
        $ins[] = "Schwächster Monat: **{$worstM['label']}** ({$worstM['count']} Einträge).";
    }

    // Quarterly breakdown
    $q = [0, 0, 0, 0];
    foreach ($months as $m) {
        $qi = intdiv($m['month'] - 1, 3);
        $q[$qi] += $m['count'];
    }
    $qMax = max($q);
    $qLabels = ['Q1 (Jan–Mär)', 'Q2 (Apr–Jun)', 'Q3 (Jul–Sep)', 'Q4 (Okt–Dez)'];
    $bestQ = array_search($qMax, $q);
    if ($qMax > 0) {
        $qTotal = array_sum($q);
        $qPct = round($qMax / $qTotal * 100);
        $ins[] = "Stärkstes Quartal: **{$qLabels[$bestQ]}** ({$qPct}% des Jahresvolumens).";
    }

    // Hourly insights (orders)
    if ($hours !== null) {
        $sortedH = $hours;
        usort($sortedH, fn($a, $b) => $b['count'] - $a['count']);
        $peakH = $sortedH[0];
        if ($peakH['count'] > 0) {
            $ins[] = "Aktivste Stunde: **{$peakH['label']} Uhr** ({$peakH['count']} Bestellungen).";
        }
        $totalH = array_sum(array_column($hours, 'count'));
        if ($totalH > 0) {
            $blocks = [
                'Nacht (0–6 Uhr)'       => array_sum(array_map(fn($h) => $h['hour'] < 6  ? $h['count'] : 0, $hours)),
                'Vormittag (6–12 Uhr)'  => array_sum(array_map(fn($h) => $h['hour'] >= 6  && $h['hour'] < 12 ? $h['count'] : 0, $hours)),
                'Nachmittag (12–18 Uhr)'=> array_sum(array_map(fn($h) => $h['hour'] >= 12 && $h['hour'] < 18 ? $h['count'] : 0, $hours)),
                'Abend (18–24 Uhr)'     => array_sum(array_map(fn($h) => $h['hour'] >= 18 ? $h['count'] : 0, $hours)),
            ];
            arsort($blocks);
            $topBlock = array_key_first($blocks);
            $topBlockPct = round($blocks[$topBlock] / $totalH * 100);
            $ins[] = "Meiste Bestellungen: **{$topBlock}** ({$topBlockPct}% aller Bestellungen).";
        }
    }

    return $ins;
}

// ── DB queries ────────────────────────────────────────────────────────────────

try {
    $db = getDb();

    $cond    = $period === '3months' ? "AND timestamp >= DATE_SUB(CURDATE(), INTERVAL 3 MONTH)" : '';
    $condZ2  = $period === '3months' ? "AND timestamp >= DATE_SUB(NOW(), INTERVAL 3 MONTH)" : '';

    // Date range info
    $stmtFrom = $db->query("SELECT MIN(timestamp) FROM frbobject WHERE timestamp IS NOT NULL");
    $firstDate = $period === '3months'
        ? date('Y-m-d', strtotime('-3 months'))
        : ($stmtFrom->fetchColumn() ?? date('Y-m-d'));

    // ── Members ──────────────────────────────────────────────────────────────
    $stmt = $db->prepare(
        "SELECT WEEKDAY(timestamp) AS dow,
                COUNT(*) AS count,
                COALESCE(SUM(CAST(amount AS DECIMAL(10,2))), 0) AS total
         FROM frbobject
         WHERE source_name LIKE '%live_Mitglied%' {$cond}
         GROUP BY WEEKDAY(timestamp)"
    );
    $stmt->execute();
    $membersWeekday = fillWeekdays($stmt->fetchAll());

    $stmt = $db->prepare(
        "SELECT MONTH(timestamp) AS month,
                COUNT(*) AS count,
                COALESCE(SUM(CAST(amount AS DECIMAL(10,2))), 0) AS total
         FROM frbobject
         WHERE source_name LIKE '%live_Mitglied%' {$cond}
         GROUP BY MONTH(timestamp)"
    );
    $stmt->execute();
    $membersMonth = fillMonths($stmt->fetchAll());

    // ── Donations ─────────────────────────────────────────────────────────────
    $stmt = $db->prepare(
        "SELECT WEEKDAY(timestamp) AS dow,
                COUNT(*) AS count,
                COALESCE(SUM(CAST(amount AS DECIMAL(10,2))), 0) AS total
         FROM frbobject
         WHERE source_name LIKE '%live_Spende%' {$cond}
         GROUP BY WEEKDAY(timestamp)"
    );
    $stmt->execute();
    $donationsWeekday = fillWeekdays($stmt->fetchAll());

    $stmt = $db->prepare(
        "SELECT MONTH(timestamp) AS month,
                COUNT(*) AS count,
                COALESCE(SUM(CAST(amount AS DECIMAL(10,2))), 0) AS total
         FROM frbobject
         WHERE source_name LIKE '%live_Spende%' {$cond}
         GROUP BY MONTH(timestamp)"
    );
    $stmt->execute();
    $donationsMonth = fillMonths($stmt->fetchAll());

    // ── Orders ───────────────────────────────────────────────────────────────
    $stmt = $db->prepare(
        "SELECT WEEKDAY(timestamp) AS dow, COUNT(*) AS count
         FROM z2 WHERE 1=1 {$condZ2}
         GROUP BY WEEKDAY(timestamp)"
    );
    $stmt->execute();
    $ordersWeekday = fillWeekdays($stmt->fetchAll());

    $stmt = $db->prepare(
        "SELECT MONTH(timestamp) AS month, COUNT(*) AS count
         FROM z2 WHERE 1=1 {$condZ2}
         GROUP BY MONTH(timestamp)"
    );
    $stmt->execute();
    $ordersMonth = fillMonths($stmt->fetchAll());

    $stmt = $db->prepare(
        "SELECT HOUR(timestamp) AS hour, COUNT(*) AS count
         FROM z2 WHERE 1=1 {$condZ2}
         GROUP BY HOUR(timestamp)
         ORDER BY HOUR(timestamp)"
    );
    $stmt->execute();
    $ordersHour = fillHours($stmt->fetchAll());

    // ── Newsletter-Korrelation ────────────────────────────────────────────────
    ob_start(); // Warnings nicht in den JSON-Output schreiben lassen
    $newsletterInsights = [];
    $nlRows = [];

    $tableCheck = $db->query("SHOW TABLES LIKE 'newsletter_sends'")->fetchColumn();
    if ($tableCheck) {
        $nlStmt = $db->query(
            "SELECT id, sent_at, subject FROM newsletter_sends ORDER BY sent_at ASC"
        );
        $nlRows = $nlStmt->fetchAll();
    }

    if (count($nlRows) >= 2) {
        // Newsletter werden über ~4 Tage in Chargen verschickt (Lastthema).
        // Der eingetragene Termin ist der mittlere Versandtag (±2 Tage = Versandfenster).
        // Baseline : Mitteltag -9 bis -3  (7 Tage vor Versandbeginn)
        // Effekt   : Mitteltag +3 bis +9  (7 Tage nach Versandende)
        // Das Versandfenster selbst (±2 Tage) wird nicht gewertet.
        $HALF = 2;   // Tage vom Mitteltag bis Rand des Versandfensters
        $WINDOW = 7; // Messtage für Baseline und Effekt

        $lifts = [];
        foreach ($nlRows as $nl) {
            $dt = new DateTime($nl['sent_at']);

            $baseStart = (clone $dt)->modify('-' . ($HALF + $WINDOW) . ' days')->format('Y-m-d');
            $baseEnd   = (clone $dt)->modify('-' . ($HALF + 1)       . ' days')->format('Y-m-d');
            $effStart  = (clone $dt)->modify('+' . ($HALF + 1)       . ' days')->format('Y-m-d');
            $effEnd    = (clone $dt)->modify('+' . ($HALF + $WINDOW) . ' days')->format('Y-m-d');

            $s1 = $db->prepare(
                "SELECT COALESCE(COUNT(*),0) AS cnt FROM frbobject
                 WHERE (source_name LIKE '%live_Mitglied%' OR source_name LIKE '%live_Spende%')
                   AND DATE(timestamp) BETWEEN :a AND :b"
            );
            $s1->execute([':a' => $baseStart, ':b' => $baseEnd]);
            $cntBefore = (int)$s1->fetchColumn();

            $s2 = $db->prepare(
                "SELECT COALESCE(COUNT(*),0) AS cnt FROM frbobject
                 WHERE (source_name LIKE '%live_Mitglied%' OR source_name LIKE '%live_Spende%')
                   AND DATE(timestamp) BETWEEN :a AND :b"
            );
            $s2->execute([':a' => $effStart, ':b' => $effEnd]);
            $cntAfter = (int)$s2->fetchColumn();

            $lifts[] = [
                'sent_at'    => $nl['sent_at'],
                'subject'    => $nl['subject'],
                'dow'        => (int)(new DateTime($nl['sent_at']))->format('N') - 1,
                'hour'       => (int)(new DateTime($nl['sent_at']))->format('G'),
                'base_start' => $baseStart,
                'base_end'   => $baseEnd,
                'eff_start'  => $effStart,
                'eff_end'    => $effEnd,
                'before'     => $cntBefore,
                'after'      => $cntAfter,
                'lift'       => $cntBefore > 0 ? round($cntAfter / $cntBefore, 2) : null,
            ];
        }

        // Auswertung
        $validLifts = array_values(array_filter($lifts, fn($l) => $l['lift'] !== null));
        $avgLift    = count($validLifts)
            ? array_sum(array_column($validLifts, 'lift')) / count($validLifts)
            : 0;

        $topLift   = array_reduce($validLifts, fn($c, $l) => $l['lift'] > ($c['lift'] ?? -INF) ? $l : $c, null);
        $worstLift = array_reduce($validLifts, fn($c, $l) => $l['lift'] < ($c['lift'] ?? INF)  ? $l : $c, null);

        // Bester Wochentag nach Ø Lift
        $dowLifts = [];
        foreach ($validLifts as $l) {
            $dowLifts[$l['dow']][] = $l['lift'];
        }
        $dowAvg = [];
        foreach ($dowLifts as $d => $vals) {
            $dowAvg[$d] = array_sum($vals) / count($vals);
        }
        arsort($dowAvg);
        $bestDow  = key($dowAvg);
        $dowNames = ['Montag','Dienstag','Mittwoch','Donnerstag','Freitag','Samstag','Sonntag'];

        // Beste Stunde nach Ø Lift
        $hourLifts = [];
        foreach ($validLifts as $l) {
            $hourLifts[$l['hour']][] = $l['lift'];
        }
        $hourAvg = [];
        foreach ($hourLifts as $h => $vals) {
            $hourAvg[$h] = array_sum($vals) / count($vals);
        }
        arsort($hourAvg);
        $bestHour = key($hourAvg);

        $newsletterInsights[] = sprintf(
            '**%d Newsletter** ausgewertet (Versandfenster +/-2 Tage um Mitteldatum, ' .
            'Messung je 7 Tage davor/danach). Durchschnittlicher Lift: **%.2f**x.',
            count($lifts), $avgLift
        );

        if ($topLift) {
            $subj = $topLift['subject'] ? ' ("' . $topLift['subject'] . '")' : '';
            $newsletterInsights[] = sprintf(
                'Stärkste Wirkung: Versendung vom **%s**%s mit Lift **%.2f**x.',
                (new DateTime($topLift['sent_at']))->format('d.m.Y'),
                $subj, $topLift['lift']
            );
        }
        if ($worstLift && $worstLift['lift'] < 1.0) {
            $subj = $worstLift['subject'] ? ' ("' . $worstLift['subject'] . '")' : '';
            $newsletterInsights[] = sprintf(
                'Geringste Wirkung: Versendung vom **%s**%s (Lift **%.2f**x - kein messbarer Anstieg).',
                (new DateTime($worstLift['sent_at']))->format('d.m.Y'),
                $subj, $worstLift['lift']
            );
        }

        if ($bestDow !== null && isset($dowAvg[$bestDow])) {
            $newsletterInsights[] = sprintf(
                '**Empfehlung Versandtag:** %s (Durchschnittlicher Lift %.2fx).',
                $dowNames[$bestDow], $dowAvg[$bestDow]
            );
        }
        if ($bestHour !== null && isset($hourAvg[$bestHour])) {
            $newsletterInsights[] = sprintf(
                '**Empfehlung Uhrzeit:** %02d:00 Uhr (Durchschnittlicher Lift %.2fx).',
                $bestHour, $hourAvg[$bestHour]
            );
        }
        if (empty($validLifts)) {
            $newsletterInsights[] = 'Keine auswertbaren Daten in den Messfenstern – bitte prüfen ob Mitglieder/Spenden-Daten für die Newsletter-Zeiträume vorhanden sind.';
        }

    } elseif (count($nlRows) === 1) {
        $newsletterInsights[] = 'Nur eine Versendung eingetragen – für Korrelationsanalyse werden mindestens 2 benötigt.';
    } else {
        $newsletterInsights[] = 'Noch keine Newsletter-Versendungen eingetragen.';
    }

    ob_end_clean(); // Warning-Output verwerfen
    jsonResponse([
        'period'    => $period,
        'from'      => $firstDate,
        'to'        => date('Y-m-d'),
        'members'   => [
            'weekday'  => $membersWeekday,
            'month'    => $membersMonth,
            'insights' => insights($membersWeekday, $membersMonth, null, true),
        ],
        'donations' => [
            'weekday'  => $donationsWeekday,
            'month'    => $donationsMonth,
            'insights' => insights($donationsWeekday, $donationsMonth, null, true),
        ],
        'orders'    => [
            'weekday'  => $ordersWeekday,
            'month'    => $ordersMonth,
            'hour'     => $ordersHour,
            'insights' => insights($ordersWeekday, $ordersMonth, $ordersHour, false),
        ],
        'newsletter' => [
            'sends'    => $nlRows,
            'insights' => $newsletterInsights,
        ],
    ]);

} catch (PDOException $e) {
    jsonError(500, 'Datenbankfehler: ' . $e->getMessage());
}
