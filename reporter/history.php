<?php
/**
 * Deep-Dive User — Chronologische Übersicht aller gespeicherten Daten zu einer Person
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/bc_member_lookup.php';

// ── Helpers ───────────────────────────────────────────────────

// ── Connection-Graph SVG ───────────────────────────────────────
function ddRenderGraph(array $nodes, int $W = 1100, int $H = 520): string {
    $cx = $W / 2; $cy = $H / 2;
    $R = 175; $nodeR = 25;

    $center = null; $sats = [];
    foreach ($nodes as $nd) { if ($nd['id'] === 'user') $center = $nd; else $sats[] = $nd; }
    if (!$center || !$sats) return '';

    $n   = count($sats);
    $out = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$W.' '.$H
         . '" style="width:100%;height:auto;max-height:420px;display:block" aria-label="Verbindungsgraph">';

    // ── Satellites ──────────────────────────────────────────────
    foreach ($sats as $i => $sat) {
        $angle = ($i / $n) * 2 * M_PI - M_PI / 2;
        $cos   = cos($angle); $sin = sin($angle);
        $nx    = $cx + $R * $cos; $ny = $cy + $R * $sin;
        $has   = $sat['count'] > 0;
        $c     = $has ? $sat['color'] : '#adb5bd';

        // Edge
        $sx = round($cx + 40 * $cos, 1); $sy = round($cy + 40 * $sin, 1);
        $ex = round($nx - ($nodeR + 1) * $cos, 1); $ey = round($ny - ($nodeR + 1) * $sin, 1);
        $out .= '<line x1="'.$sx.'" y1="'.$sy.'" x2="'.$ex.'" y2="'.$ey.'"'
              . ' stroke="'.$c.'" stroke-width="'.($has ? '2' : '1').'"'
              . ($has ? '' : ' stroke-dasharray="5,3"').'"/>';

        // Attribute chip on edge midpoint
        $mx = round(($sx + $ex) / 2, 1); $my = round(($sy + $ey) / 2, 1);
        $attrEsc = htmlspecialchars($sat['attr'], ENT_XML1);
        $bW = max(20, min(38, strlen($sat['attr']) * 5 + 6));
        $out .= '<rect x="'.($mx - $bW / 2).'" y="'.($my - 5.5).'" width="'.$bW.'" height="9" rx="3" fill="white" opacity="0.9"/>';
        $out .= '<text x="'.$mx.'" y="'.($my + 2).'" text-anchor="middle" font-size="7.5" fill="#6c757d" font-style="italic" font-family="system-ui,sans-serif">'.$attrEsc.'</text>';

        // Node circle (with optional link)
        $fill = $has ? $sat['color'].'22' : '#f0f0f0';
        if (!empty($sat['link'])) $out .= '<a href="'.htmlspecialchars($sat['link'], ENT_XML1).'">';
        $out .= '<circle cx="'.round($nx, 1).'" cy="'.round($ny, 1).'" r="'.$nodeR.'"'
              . ' fill="'.$fill.'" stroke="'.$c.'" stroke-width="'.($has ? '2' : '1.5').'"'
              . ($has ? '' : ' stroke-dasharray="5,3"')
              . (!empty($sat['link']) ? ' style="cursor:pointer"' : '').'/>';
        // Count text inside node
        $out .= '<text x="'.round($nx, 1).'" y="'.round($ny + 5, 1).'" text-anchor="middle"'
              . ' font-size="13" font-weight="700" fill="'.$c.'" font-family="system-ui,sans-serif">'.$sat['count'].'</text>';
        if (!empty($sat['link'])) $out .= '</a>';

        // Label outside node
        $lR  = $nodeR + 11;
        $lx  = round($nx + $lR * $cos, 1); $ly = round($ny + $lR * $sin, 1);
        $anc = $cos > 0.28 ? 'start' : ($cos < -0.28 ? 'end' : 'middle');
        $yB  = $ly + ($sin > 0.68 ? 10 : ($sin < -0.68 ? -3 : 4));
        $fC  = $has ? '#212529' : '#adb5bd'; $fW = $has ? '600' : '400';

        $words = explode(' ', $sat['label']); $wC = count($words);
        if ($wC > 1) {
            $mid = (int)ceil($wC / 2);
            $l1  = htmlspecialchars(implode(' ', array_slice($words, 0, $mid)), ENT_XML1);
            $l2  = htmlspecialchars(implode(' ', array_slice($words, $mid)), ENT_XML1);
            $out .= '<text x="'.$lx.'" y="'.($yB - 4).'" text-anchor="'.$anc.'" font-size="9.5" font-weight="'.$fW.'" fill="'.$fC.'" font-family="system-ui,sans-serif">'.$l1.'</text>';
            $out .= '<text x="'.$lx.'" y="'.($yB + 8).'" text-anchor="'.$anc.'" font-size="9.5" font-weight="'.$fW.'" fill="'.$fC.'" font-family="system-ui,sans-serif">'.$l2.'</text>';
        } else {
            $l1 = htmlspecialchars($sat['label'], ENT_XML1);
            $out .= '<text x="'.$lx.'" y="'.$yB.'" text-anchor="'.$anc.'" font-size="9.5" font-weight="'.$fW.'" fill="'.$fC.'" font-family="system-ui,sans-serif">'.$l1.'</text>';
        }
    }

    // ── Center node (drawn last so it's on top) ─────────────────
    $centerLbl = htmlspecialchars(mb_substr($center['label'], 0, 18), ENT_XML1);
    $out .= '<circle cx="'.$cx.'" cy="'.$cy.'" r="40" fill="#f0e5e7" stroke="#c0392b" stroke-width="3"/>';
    if (!empty($center['link'])) $out .= '<a href="'.htmlspecialchars($center['link'], ENT_XML1).'">';
    $out .= '<circle cx="'.$cx.'" cy="'.$cy.'" r="40" fill="transparent" '.(!empty($center['link'])?'style="cursor:pointer"':'').'/>';
    $out .= '<text x="'.$cx.'" y="'.($cy - 4).'" text-anchor="middle" font-size="9" font-weight="700" fill="#c0392b" font-family="system-ui,sans-serif">'.$centerLbl.'</text>';
    $out .= '<text x="'.$cx.'" y="'.($cy + 9).'" text-anchor="middle" font-size="7.5" fill="#c0392b" font-family="system-ui,sans-serif">user</text>';
    if (!empty($center['link'])) $out .= '</a>';

    $out .= '</svg>';
    return $out;
}

function ddEnsureAnalysisTable(PDO $db): void {
    static $done = false;
    if ($done) return;
    $db->exec("CREATE TABLE IF NOT EXISTS deep_dive_analysis (
        id         INT AUTO_INCREMENT PRIMARY KEY,
        email      VARCHAR(255) NOT NULL,
        analysis   TEXT NOT NULL,
        model      VARCHAR(100) DEFAULT '',
        tokens     INT DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uk_dda_email (email)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

function ddBuildAnalysisPrompt(array $d): string {
    $u = $d['user'] ?? null;
    $L = [];
    $L[] = 'Analysiere die folgenden Datenbankeinträge einer Person sachlich und faktisch.';
    $L[] = 'Verwende AUSSCHLIESSLICH die nachfolgenden Daten. Kein Raten, keine Spekulation.';
    $L[] = '';

    // Person
    $L[] = '## PERSON';
    if ($u) {
        $name = trim(($u['firstname'] ?? '') . ' ' . ($u['lastname'] ?? ''));
        if (!$name) $name = $u['name'] ?? '—';
        $L[] = 'Name: ' . $name;
        $L[] = 'Status: ' . ($u['status'] ?? '—') . ' · Quelle: ' . ($u['source'] ?? '—');
        if (!empty($u['timestamp'])) {
            $regTs  = strtotime($u['timestamp']);
            $months = max(0, (int)round((time() - $regTs) / (30 * 86400)));
            $L[] = 'Registriert: ' . date('d.m.Y', $regTs) . ' (' . $months . ' Monate)';
        }
    }

    // FRB Transaktionen
    $frb = $d['frb'] ?? [];
    $L[] = ''; $L[] = '## FRB TRANSAKTIONEN (' . count($frb) . ')';
    if ($frb) {
        $total = array_sum(array_map(fn($t) => (float)str_replace(',', '.', $t['amount'] ?? 0), $frb));
        $L[] = 'Anzahl: ' . count($frb) . ' | Summe: ' . number_format($total, 2, ',', '.') . ' EUR';
        $rhythms = array_count_values(array_filter(array_column($frb, 'rhythm')));
        if ($rhythms) $L[] = 'Rhythmen: ' . implode(', ', array_map(fn($r, $c) => "$r ({$c}x)", array_keys($rhythms), $rhythms));
        $sources = array_count_values(array_filter(array_column($frb, 'source_name')));
        if ($sources) $L[] = 'Quellen: ' . implode(', ', array_map(fn($s, $c) => "$s ({$c}x)", array_keys($sources), $sources));
        $L[] = 'Letzte Transaktion: ' . date('d.m.Y', strtotime($frb[0]['created_at'] ?? ''));
    }

    // FRB Objekte
    $fo = $d['frbobjects'] ?? [];
    $L[] = ''; $L[] = '## FRB OBJEKTE (' . count($fo) . ')';
    if ($fo) {
        $foTotal = array_sum(array_map(fn($t) => (float)str_replace(',', '.', $t['amount'] ?? 0), $fo));
        $L[] = 'Summe: ' . number_format($foTotal, 2, ',', '.') . ' EUR';
        $foSrc = array_count_values(array_filter(array_column($fo, 'source_name')));
        if ($foSrc) $L[] = 'Quellen: ' . implode(', ', array_map(fn($s, $c) => "$s ({$c}x)", array_keys($foSrc), $foSrc));
        $foRhythm = array_count_values(array_filter(array_column($fo, 'rhythm')));
        if ($foRhythm) $L[] = 'Rhythmen: ' . implode(', ', array_map(fn($r, $c) => "$r ({$c}x)", array_keys($foRhythm), $foRhythm));
    }

    // Bestellungen
    $ord = $d['orders'] ?? [];
    $L[] = ''; $L[] = '## BESTELLUNGEN (' . count($ord) . ')';
    if ($ord) {
        $media = array_count_values(array_filter(array_column($ord, 'medium')));
        if ($media) $L[] = 'Medien: ' . implode(', ', array_map(fn($m, $c) => "$m ({$c}x)", array_keys($media), $media));
        $ordTotal = array_sum(array_map(fn($o) => (float)str_replace(',', '.', $o['betrag'] ?? 0), $ord));
        if ($ordTotal > 0) $L[] = 'Gesamtwert: ' . number_format($ordTotal, 2, ',', '.') . ' EUR';
    }

    // Sprechstunden — mit Themen und Inhalten
    $cons = $d['consultations'] ?? [];
    $L[] = ''; $L[] = '## SPRECHSTUNDEN (' . count($cons) . ')';
    if ($cons) {
        $st = array_count_values(array_column($cons, 'status'));
        $L[] = 'Status: ' . implode(', ', array_map(fn($s, $c) => "$s ({$c}x)", array_keys($st), $st));
        foreach (array_slice($cons, 0, 8) as $c) {
            $line = '- [' . date('d.m.Y', strtotime($c['created_at'] ?? 'now')) . '] ';
            if (!empty($c['title']))  $line .= $c['title'];
            if (!empty($c['issue']))  $line .= ': ' . mb_substr(strip_tags($c['issue']), 0, 150);
            $L[] = $line;
        }
    }

    // Newsletter-Status der Person
    $nl = $d['newsletter'] ?? [];
    $L[] = ''; $L[] = '## NEWSLETTER-STATUS (' . count($nl) . ' Einträge)';
    foreach (array_slice($nl, 0, 8) as $n) {
        $type = match($n['remove'] ?? '') { 'cancel' => 'Kündigung', '1' => 'Abmeldung', default => 'Anmeldung' };
        $L[] = '- ' . $type . ' am ' . date('d.m.Y', strtotime($n['timestamp'] ?? 'now'));
    }

    // Newsletter-Versendungs-Korrelation
    $nlCorr = $d['nl_correlation'] ?? [];
    if ($nlCorr) {
        $corTotal  = count($nlCorr);
        $corHit    = count(array_filter($nlCorr, fn($c) => $c['activity_after']));
        $corPct    = $corTotal > 0 ? round($corHit / $corTotal * 100) : 0;
        $L[] = ''; $L[] = '## NEWSLETTER-KORRELATION (' . $corTotal . ' Versendungen analysiert)';
        $L[] = 'Aktivität +14 Tage nach Versendung: ' . $corHit . ' von ' . $corTotal . ' (' . $corPct . '%)';
        foreach (array_slice($nlCorr, -12) as $c) {
            $L[] = '- ' . $c['date'] . ' "' . mb_substr($c['subject'], 0, 60) . '" → ' . ($c['activity_after'] ? 'Aktivität ✓' : 'keine Aktivität');
        }
    }

    // Aktionspartner
    $ap = $d['ap'] ?? [];
    $L[] = ''; $L[] = '## AKTIONSPARTNER (' . count($ap) . ')';
    if ($ap) {
        $r = $ap[0];
        $L[] = 'ID: ' . ($r['ID'] ?? '—') . ' · KDNR: ' . ($r['kdnr'] ?? '—');
        $fields = [];
        foreach (['aktion','vortrag','hlw','infomaterial'] as $f) { if (!empty($r[$f]) && $r[$f] !== '0') $fields[] = $f; }
        if ($fields) $L[] = 'Tätigkeiten: ' . implode(', ', $fields);
        if (!empty($r['company1'])) $L[] = 'Firma: ' . $r['company1'];
        if (!empty($r['city'])) $L[] = 'Ort: ' . $r['city'];
    }

    // Beauftragter
    $ba = $d['ba'] ?? [];
    $L[] = ''; $L[] = '## BEAUFTRAGTER (' . count($ba) . ')';
    if ($ba) {
        $r = $ba[0];
        $L[] = 'BAID: ' . ($r['baid'] ?? '—') . ' · Status: ' . ($r['status'] ?? '—');
        if (!empty($r['company']) || !empty($r['company1'])) $L[] = 'Firma: ' . ($r['company'] ?? $r['company1'] ?? '—');
        if (!empty($r['city'])) $L[] = 'Ort: ' . $r['city'];
    }

    // Aktivitäten
    $L[] = ''; $L[] = '## AKTIVITÄTEN';
    $L[] = 'User-Aktionen: ' . ($d['useraction_count'] ?? 0);
    $L[] = 'Passwortänderungen: ' . ($d['pw_changes'] ?? 0);
    $L[] = 'Sync-Diffs: ' . ($d['sync_diff_count'] ?? 0);
    $L[] = 'Sync-Duplikate: ' . ($d['sync_dup_count'] ?? 0);

    $L[] = '';
    $L[] = '---';
    $L[] = 'Erstelle eine strukturierte Analyse auf Deutsch. Nur Fakten aus den Daten oben. Kein Fließtext, nur Stichpunkte.';
    $L[] = '';
    $L[] = '**1. MITGLIEDSCHAFT**';
    $L[] = '(Dauer, Status, Quelle)';
    $L[] = '';
    $L[] = '**2. SPENDENVERHALTEN**';
    $L[] = '(Häufigkeit, Gesamtbetrag, Rhythmus, Quellen)';
    $L[] = '';
    $L[] = '**3. BESTELLUNGEN**';
    $L[] = '(Medien, Gesamtwert)';
    $L[] = '';
    $L[] = '**4. SPRECHSTUNDEN & MÖGLICHE INTERESSEN**';
    $L[] = '(Themen der Anfragen; welche Inhalte/Themen könnten dieses Mitglied besonders interessieren?)';
    $L[] = '';
    $L[] = '**5. NEWSLETTER-RESPONSIVITÄT**';
    $L[] = '(Reagiert das Mitglied messbar auf Newsletter-Versendungen? Zeitliche Korrelation aus den Daten)';
    $L[] = '';
    $L[] = '**6. HANDLUNGSEMPFEHLUNG**';
    $L[] = '(Lohnt gezieltes Ansprechen — ja/nein und warum? Welche Themen/Kanäle empfehlen sich?)';
    $L[] = '';
    $L[] = '**7. AKTIVITÄTSÜBERSICHT**';
    $L[] = '(User-Aktionen, Passwortänderungen, Sync-Diffs)';
    $L[] = '';
    $L[] = '---';
    $L[] = 'Vergib abschließend einen Potential-Score:';
    $L[] = '**POTENTIAL-SCORE: XX/100** — Begründung in 1 Satz.';
    $L[] = '';
    $L[] = 'Bewertungskriterien (nur aus Daten ableitbar):';
    $L[] = '• Spendenfrequenz & -höhe (30 Punkte)';
    $L[] = '• Newsletter-Responsivität (25 Punkte)';
    $L[] = '• Sprechstunden-Engagement & Themeninteresse (25 Punkte)';
    $L[] = '• Gesamt-Aktivitätsniveau (20 Punkte)';
    $L[] = '';
    $L[] = 'Gesamtlänge: maximal 400 Wörter.';

    return implode("\n", $L);
}

function ddCallAnthropic(string $apiKey, string $prompt): array {
    if (!function_exists('curl_init')) return ['error' => 'cURL nicht verfügbar auf diesem Server.'];
    $payload = json_encode([
        'model'      => 'claude-haiku-4-5-20251001',
        'max_tokens' => 1800,
        'messages'   => [['role' => 'user', 'content' => $prompt]],
    ]);
    $ch = curl_init('https://api.anthropic.com/v1/messages');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'x-api-key: ' . $apiKey,
            'anthropic-version: 2023-06-01',
        ],
        CURLOPT_TIMEOUT => 50,
    ]);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);
    if ($curlErr) return ['error' => 'cURL: ' . $curlErr];
    $dec = json_decode($response, true);
    if ($httpCode !== 200) return ['error' => 'API ' . $httpCode . ': ' . ($dec['error']['message'] ?? $response)];
    return [
        'text'   => trim($dec['content'][0]['text'] ?? ''),
        'model'  => $dec['model'] ?? '',
        'tokens' => $dec['usage']['output_tokens'] ?? 0,
    ];
}

function ddSmtpBadge(?string $resp): string {
    if (!$resp) return '<span class="text-muted">–</span>';
    if (preg_match('/erhalten[:\s]+(\d{3})/i', $resp, $m)) $code = (int)$m[1];
    elseif (preg_match('/\b([2-5]\d{2})\b/', $resp, $m)) $code = (int)$m[1];
    else return '<span class="text-muted">–</span>';
    $cls = match(true) {
        $code >= 200 && $code < 300 => 'text-success',
        $code >= 400 && $code < 500 => 'text-warning',
        default                     => 'text-danger',
    };
    return "<span class=\"{$cls} fw-semibold\" style=\"font-size:.72rem\">{$code}</span>";
}

function ddTimeDiff(int $diff): string {
    $abs  = abs($diff);
    $sign = $diff >= 0 ? '+' : '−';
    if ($abs < 60)    return $sign . $abs . 's';
    if ($abs < 3600)  return $sign . round($abs / 60) . 'm';
    if ($abs < 86400) return $sign . round($abs / 3600, 1) . 'h';
    return $sign . round($abs / 86400, 1) . 'd';
}

// ── AJAX: Analyse ─────────────────────────────────────────────
if (($_GET['action'] ?? '') === 'analyse' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    if (!isLoggedIn())  { echo json_encode(['error' => 'Nicht angemeldet']); exit; }
    if (!verifyCsrf())  { echo json_encode(['error' => 'CSRF-Fehler']); exit; }
    $em = trim($_POST['email'] ?? '');
    if ($em === '')   { echo json_encode(['error' => 'E-Mail fehlt']); exit; }
    $apiKey = env('ANTHROPIC_API_KEY', '');
    if (!$apiKey)     { echo json_encode(['error' => 'ANTHROPIC_API_KEY nicht in .env konfiguriert.']); exit; }

    $db   = getDb();
    $data = ['user' => null, 'frb' => [], 'frbobjects' => [], 'orders' => [],
             'consultations' => [], 'newsletter' => [], 'ap' => [], 'ba' => [],
             'useraction_count' => 0, 'pw_changes' => 0, 'sync_diff_count' => 0, 'sync_dup_count' => 0];
    try {
        $s = $db->prepare("SELECT * FROM user WHERE email = :e LIMIT 1");
        $s->execute([':e' => $em]); $data['user'] = $s->fetch() ?: null;
        $uid = (int)($data['user']['id'] ?? 0);

        foreach ([
            ['frb',           "SELECT created_at,amount,rhythm,source_name,by_recurring FROM reporter_transactions WHERE email=:e ORDER BY created_at DESC"],
            ['frbobjects',    "SELECT timestamp,amount,rhythm,source_name,mitglied FROM frbobject WHERE email=:e ORDER BY timestamp DESC"],
            ['orders',        "SELECT timestamp,betrag,zahlungsmethode,medium FROM z2 WHERE email=:e ORDER BY timestamp DESC"],
            ['newsletter',    "SELECT timestamp,remove FROM newsletter WHERE email=:e ORDER BY timestamp DESC"],
        ] as [$key, $sql]) {
            try { $s=$db->prepare($sql); $s->execute([':e'=>$em]); $data[$key]=$s->fetchAll(); } catch(Throwable){}
        }
        if ($uid) {
            try {
                $s=$db->prepare("SELECT created_at,title,issue,status FROM consultation WHERE userid=:u ORDER BY created_at DESC");
                $s->execute([':u'=>$uid]); $data['consultations']=$s->fetchAll();
            } catch(Throwable){}
        }
        try { $s=$db->prepare("SELECT * FROM ap WHERE email=:e LIMIT 3"); $s->execute([':e'=>$em]); $data['ap']=$s->fetchAll(); } catch(Throwable){}
        try { $s=$db->prepare("SELECT * FROM ba WHERE email=:e LIMIT 3"); $s->execute([':e'=>$em]); $data['ba']=$s->fetchAll(); } catch(Throwable){}

        foreach ([
            ['useraction_count', "SELECT COUNT(*) FROM useraction WHERE email=:e"],
            ['pw_changes',       "SELECT COUNT(*) FROM passwordhistory WHERE email=:e"],
            ['sync_diff_count',  "SELECT COUNT(*) FROM user_sync_diff WHERE email=:e"],
            ['sync_dup_count',   "SELECT COUNT(*) FROM user_sync_duplicates WHERE email=:e"],
        ] as [$key, $sql]) {
            try { $s=$db->prepare($sql); $s->execute([':e'=>$em]); $data[$key]=(int)$s->fetchColumn(); } catch(Throwable){}
        }

        // Newsletter-Versendungen + Korrelation berechnen
        $nlSends = [];
        try {
            $nlSends = $db->query("SELECT id, sent_at, subject FROM newsletter_sends ORDER BY sent_at DESC LIMIT 50")->fetchAll();
        } catch (Throwable) {}

        // Alle Ereignis-Timestamps der Person sammeln (frb, frbobjects, orders)
        $personTs = [];
        foreach ($data['frb']        as $r) { $ts = strtotime($r['created_at'] ?? ''); if ($ts > 0) $personTs[] = $ts; }
        foreach ($data['frbobjects'] as $r) { $ts = strtotime($r['timestamp']  ?? ''); if ($ts > 0) $personTs[] = $ts; }
        foreach ($data['orders']     as $r) { $ts = strtotime($r['timestamp']  ?? ''); if ($ts > 0) $personTs[] = $ts; }
        // Useraction-Timestamps (wenn vorhanden, bis 200)
        try {
            $s=$db->prepare("SELECT ts FROM useraction WHERE email=:e ORDER BY ts DESC LIMIT 200");
            $s->execute([':e'=>$em]);
            foreach ($s->fetchAll() as $r) { $ts=strtotime($r['ts']??''); if ($ts>0) $personTs[]=$ts; }
        } catch (Throwable) {}

        $nlCorrelation = [];
        foreach ($nlSends as $nl) {
            $sendTs    = strtotime($nl['sent_at'] ?? '');
            if (!$sendTs) continue;
            $windowEnd = $sendTs + 14 * 86400;
            $hadActivity = false;
            foreach ($personTs as $evTs) {
                if ($evTs >= $sendTs && $evTs <= $windowEnd) { $hadActivity = true; break; }
            }
            $nlCorrelation[] = [
                'date'           => date('d.m.Y', $sendTs),
                'subject'        => $nl['subject'] ?? '',
                'activity_after' => $hadActivity,
            ];
        }
        // Älteste zuerst für die Trendanalyse
        $data['nl_correlation'] = array_reverse($nlCorrelation);

    } catch (Throwable $ex) { echo json_encode(['error' => $ex->getMessage()]); exit; }

    $prompt = ddBuildAnalysisPrompt($data);
    $result = ddCallAnthropic($apiKey, $prompt);
    if (isset($result['error'])) { echo json_encode($result); exit; }

    try {
        ddEnsureAnalysisTable($db);
        $db->prepare("INSERT INTO deep_dive_analysis (email,analysis,model,tokens,created_at) VALUES (:e,:a,:m,:t,NOW())
                      ON DUPLICATE KEY UPDATE analysis=VALUES(analysis),model=VALUES(model),tokens=VALUES(tokens),created_at=NOW()")
           ->execute([':e'=>$em, ':a'=>$result['text'], ':m'=>$result['model'], ':t'=>$result['tokens']]);
    } catch (Throwable) {}

    echo json_encode(['ok' => true, 'analysis' => $result['text'], 'created_at' => date('d.m.Y H:i'), 'model' => $result['model']]);
    exit;
}

// ── Page ──────────────────────────────────────────────────────

requireModule('history');
require_once __DIR__ . '/layout.php';

$q     = trim($_GET['q']     ?? '');
$field = $_GET['field']      ?? 'email';
$member              = null;
$searchEmail         = null; // email for all table queries (member email, or raw query in fragment mode)
$frb_person          = null;
$events              = [];
$timeless            = [];
$existingAnalysis    = null;
$mailerRows          = [];
$matchedPairs        = [];
$unmatchedUserMailer = [];
$mailerAdmin         = [];
$nlSends             = [];
$nlReactions         = [];
$apViewLink          = null;
$baViewLink          = null;
$graphNodes          = [];
$bcLookup            = null;

$validFields = ['email', 'uid', 'name'];
if (!in_array($field, $validFields, true)) $field = 'email';

if ($q !== '') {
    $db = getDb();
    try {
        switch ($field) {
            case 'uid':
                $s = $db->prepare("SELECT * FROM user WHERE uid = :q LIMIT 1");
                $s->execute([':q' => $q]);
                break;
            case 'name':
                $like = '%' . $q . '%';
                $s = $db->prepare("SELECT * FROM user WHERE firstname LIKE :q OR lastname LIKE :q OR name LIKE :q LIMIT 1");
                $s->execute([':q' => $like]);
                break;
            default:
                $s = $db->prepare("SELECT * FROM user WHERE email = :q LIMIT 1");
                $s->execute([':q' => $q]);
        }
        $member = $s->fetch() ?: null;
    } catch (Throwable) {}

    // Fragment mode: if no user record but field=email, search other tables anyway
    if ($member) {
        $searchEmail = $member['email'] ?? '';
    } elseif ($field === 'email') {
        $searchEmail = $q;
    }

    // BC als erste Quelle: passenden Contact/das Mitglied live aus Business Central
    // holen (E-Mail bevorzugt, sonst Mitgliedsnummer). Fehler brechen die Seite nie ab.
    $bcEmailQ  = ($field === 'email') ? $q : (string)($member['email'] ?? '');
    $bcMemberQ = ($bcEmailQ === '' && $member) ? (string)($member['id'] ?? '') : '';
    if ($bcEmailQ !== '' || $bcMemberQ !== '') {
        $bcLookup = bcmlLookup($bcEmailQ ?: null, $bcMemberQ ?: null);
    }

    if ($searchEmail !== null) {
        $email   = $searchEmail;
        $userId  = (int)($member['id'] ?? 0);

        // ── Registrierung (nur wenn Benutzerdatensatz vorhanden) ──
        if ($member && !empty($member['timestamp'])) {
            $ts = strtotime($member['timestamp']);
            if ($ts > 0) $events[] = [
                'ts'=>$ts,'type'=>'registration','icon'=>'bi-person-plus-fill','color'=>'#c0392b',
                'label'=>'Registrierung',
                'detail'=>'Status: '.($member['status']??'—').' · Quelle: '.($member['source']??'—'),
                'table'=>'user','link'=>'index.php?action=edit&id='.(int)$member['id'],
            ];
        }

        // ── FRB Transaktionen ──────────────────────────────────
        try {
            $s = $db->prepare("SELECT * FROM reporter_transactions WHERE email=:e ORDER BY created_at DESC");
            $s->execute([':e'=>$email]);
            foreach ($s->fetchAll() as $t) {
                $ts = strtotime($t['created_at']??'');
                if ($ts>0) $events[] = [
                    'ts'=>$ts,'type'=>'frb','icon'=>'bi-cash-coin','color'=>'#27ae60',
                    'label'=>'Spende / FRB',
                    'detail'=>trim(($t['amount']??'—').' · '.($t['rhythm']??'—').(!empty($t['source_name'])?' · '.$t['source_name']:''),' ·'),
                    'table'=>'reporter_transactions','link'=>null,
                    'fbType'=>trim($t['fb_type_id']??''),
                    'extra'=>['Transaction-ID'=>$t['transaction_id']??'—','fb_type_id'=>$t['fb_type_id']??'—','Quittung'=>$t['receipt_status']??'—','Wiederkehrend'=>($t['by_recurring']??false)?'Ja':'Nein'],
                ];
            }
        } catch (Throwable) {}

        // ── FRB Personen-Profil ────────────────────────────────
        try {
            $s = $db->prepare("SELECT * FROM reporter_persons WHERE email=:e ORDER BY fetched_at DESC LIMIT 1");
            $s->execute([':e'=>$email]); $frb_person = $s->fetch() ?: null;
        } catch (Throwable) {}

        // ── frbobject ──────────────────────────────────────────
        try {
            $s = $db->prepare("SELECT * FROM frbobject WHERE email=:e ORDER BY timestamp DESC");
            $s->execute([':e'=>$email]);
            foreach ($s->fetchAll() as $row) {
                $ts = strtotime($row['timestamp']??'');
                if ($ts>0) $events[] = [
                    'ts'=>$ts,'type'=>'frbobject','icon'=>'bi-cash-stack','color'=>'#17a589',
                    'label'=>'FRB-Objekt'.(!empty($row['source_name'])?': '.$row['source_name']:''),
                    'detail'=>trim(($row['amount']??'').(!empty($row['rhythm'])?' · '.$row['rhythm']:''),' ·'),
                    'table'=>'frbobject','link'=>null,
                    'fbType'=>trim($row['fb_type_id']??''),
                    'extra'=>array_filter(['Transaction-ID'=>$row['transaction_id']??'','fb_type_id'=>$row['fb_type_id']??'','Mitglied'=>$row['mitglied']??'']),
                ];
            }
        } catch (Throwable) {}

        // ── Bestellungen ───────────────────────────────────────
        try {
            $s = $db->prepare("SELECT * FROM z2 WHERE email=:e ORDER BY timestamp DESC");
            $s->execute([':e'=>$email]);
            foreach ($s->fetchAll() as $o) {
                $ts = strtotime($o['timestamp']??'');
                $oName = trim(($o['vorname']??'').' '.($o['nachname']??''));
                if ($ts>0) $events[] = [
                    'ts'=>$ts,'type'=>'order','icon'=>'bi-cart-fill','color'=>'#e67e22',
                    'label'=>'Bestellung #'.(int)$o['id'],
                    'detail'=>($o['betrag']??'—').' · '.($o['zahlungsmethode']??'—').($oName?' · '.$oName:''),
                    'table'=>'z2','link'=>'bestellungen.php?action=view&id='.(int)$o['id'],
                    'extra'=>['Medium'=>$o['medium']??'—'],
                ];
            }
        } catch (Throwable) {}

        // ── Sprechstunde (nur wenn userid bekannt) ─────────────
        if ($userId > 0) try {
            $s = $db->prepare("SELECT * FROM consultation WHERE userid=:uid ORDER BY created_at DESC");
            $s->execute([':uid'=>$userId]);
            foreach ($s->fetchAll() as $c) {
                $ts = strtotime($c['created_at']??'');
                if ($ts>0) $events[] = [
                    'ts'=>$ts,'type'=>'consultation','icon'=>'bi-chat-dots-fill','color'=>'#0984e3',
                    'label'=>$c['title']??'Sprechstunde',
                    'detail'=>trim(($c['issue']??'').($c['status']?' · Status: '.$c['status']:''),' ·'),
                    'table'=>'consultation','link'=>'sprechstunde.php?action=view&id='.(int)$c['id'],
                    'extra'=>['Abgeschlossen'=>!empty($c['completed_at'])?date('d.m.Y',strtotime($c['completed_at'])):'—'],
                ];
            }
        } catch (Throwable) {}

        // ── Newsletter ─────────────────────────────────────────
        try {
            $s = $db->prepare("SELECT * FROM newsletter WHERE email=:e ORDER BY timestamp DESC");
            $s->execute([':e'=>$email]);
            foreach ($s->fetchAll() as $n) {
                $ts = strtotime($n['timestamp']??'');
                if ($ts>0) {
                    $remove = $n['remove']??'';
                    [$lbl,$det] = match(true) {
                        $remove==='cancel' => ['Newsletter Kündigung','Kündigung des Abonnements'],
                        $remove==='1'||$remove===1 => ['Newsletter Abmeldung','Abmeldung vom Newsletter'],
                        default => ['Newsletter Anmeldung','Anmeldung zum Newsletter'],
                    };
                    $events[] = ['ts'=>$ts,'type'=>'newsletter','icon'=>'bi-envelope-fill','color'=>'#8e44ad',
                        'label'=>$lbl,'detail'=>$det,'table'=>'newsletter','link'=>null];
                }
            }
        } catch (Throwable) {}

        // ── User-Aktionen ──────────────────────────────────────
        try {
            $s = $db->prepare("SELECT * FROM useraction WHERE email=:e ORDER BY ts DESC");
            $s->execute([':e'=>$email]);
            foreach ($s->fetchAll() as $row) {
                $ts = strtotime($row['ts']??'');
                if ($ts>0) {
                    $act = $row['action']??($row['type']??($row['event']??''));
                    $events[] = [
                        'ts'=>$ts,'type'=>'useraction','icon'=>'bi-lightning-fill','color'=>'#fd7e14',
                        'label'=>'User-Aktion'.($act?': '.$act:''),
                        'detail'=>implode(' · ',array_filter([
                            !empty($row['description'])?$row['description']:null,
                            !empty($row['ip_address'])?'IP: '.$row['ip_address']:(!empty($row['ip'])?'IP: '.$row['ip']:null),
                        ])),
                        'table'=>'useraction','link'=>null,
                        'extra'=>array_filter(['ID'=>(string)($row['id']??'')]),
                    ];
                }
            }
        } catch (Throwable) {}

        // ── Passwort-Historie ──────────────────────────────────
        try {
            $s = $db->prepare("SELECT * FROM passwordhistory WHERE email=:e ORDER BY ts DESC");
            $s->execute([':e'=>$email]);
            foreach ($s->fetchAll() as $row) {
                $ts = strtotime($row['ts']??'');
                if ($ts>0) $events[] = [
                    'ts'=>$ts,'type'=>'passwordhistory','icon'=>'bi-key-fill','color'=>'#6610f2',
                    'label'=>'Passwort geändert',
                    'detail'=>!empty($row['uid'])?'UID: '.$row['uid']:'',
                    'table'=>'passwordhistory','link'=>null,
                ];
            }
        } catch (Throwable) {}

        // ── Sync-Diff ──────────────────────────────────────────
        try {
            $s = $db->prepare("SELECT * FROM user_sync_diff WHERE email=:e ORDER BY run_at DESC LIMIT 300");
            $s->execute([':e'=>$email]);
            foreach ($s->fetchAll() as $row) {
                $ts = strtotime($row['run_at']??'');
                if ($ts>0) {
                    $ct=$row['change_type']??''; $fn=$row['field_name']??'';
                    $events[] = [
                        'ts'=>$ts,'type'=>'sync_diff','icon'=>'bi-arrow-left-right','color'=>'#20c997',
                        'label'=>'Sync '.$ct.($fn?': '.$fn:''),
                        'detail'=>(($row['old_value']??'')!==''||($row['new_value']??'')!=='')?($row['old_value']??'—').' → '.($row['new_value']??'—'):'',
                        'table'=>'user_sync_diff','link'=>'sync_report.php',
                        'extra'=>array_filter(['Typ'=>$ct,'Feld'=>$fn]),
                    ];
                }
            }
        } catch (Throwable) {}

        // ── Sync-Duplikate ─────────────────────────────────────
        try {
            $s = $db->prepare("SELECT * FROM user_sync_duplicates WHERE email=:e ORDER BY run_at DESC");
            $s->execute([':e'=>$email]);
            foreach ($s->fetchAll() as $row) {
                $ts = strtotime($row['run_at']??'');
                if ($ts>0) $events[] = [
                    'ts'=>$ts,'type'=>'sync_dup','icon'=>'bi-people-fill','color'=>'#e83e8c',
                    'label'=>'Sync-Duplikat erkannt','detail'=>$row['email']??'',
                    'table'=>'user_sync_duplicates','link'=>null,
                ];
            }
        } catch (Throwable) {}

        // ── Mailer-Einträge für Abgleich ──────────────────────
        try {
            $s = $db->prepare("SELECT id, timestamp, address, subject, content, smtp_response
                                FROM mailer WHERE address=:e ORDER BY timestamp DESC LIMIT 500");
            $s->execute([':e' => $email]);
            $mailerRows = $s->fetchAll();
        } catch (Throwable) {}

        // ── Zeitlose Tabellen ──────────────────────────────────
        foreach ([
            ['Beauftragte',               'Beauftragte',       'bi-person-badge-fill', 'EMAIL = :e'],
            ['aktionspartner_adressen',   'AP Adressen',       'bi-geo-alt-fill',      'email = :e'],
            ['aktionspartner_aktionsmaterial','AP Aktionsmaterial','bi-box-fill',       'email = :e'],
            ['aktionspartner_bestellung', 'AP Bestellung',     'bi-bag-fill',          'email = :e'],
            ['ap',                        'Aktionspartner (ap)','bi-person-lines-fill','email = :e'],
            ['ba',                        'BA',                'bi-award-fill',         'email = :e'],
        ] as [$tbl, $lbl, $ico, $whr]) {
            try {
                $s = $db->prepare("SELECT * FROM `{$tbl}` WHERE {$whr}");
                $s->execute([':e'=>$email]);
                $rows = $s->fetchAll();
                if ($rows) $timeless[] = ['table'=>$tbl,'label'=>$lbl,'icon'=>$ico,'rows'=>$rows];
            } catch (Throwable) {}
        }

        // ── Sort ───────────────────────────────────────────────
        usort($events, fn($a,$b) => $b['ts']-$a['ts']);

        // ── Graph node data ─────────────────────────────────────
        if ($member) {
            $ddName = trim(($member['firstname']??'').' '.($member['lastname']??''));
            if ($ddName === '') $ddName = $member['name'] ?? 'Mitglied';
        } else {
            $ddName = $searchEmail; // Fragment: use email as display name
        }
        $gtc = array_count_values(array_column($events, 'type'));
        $tlc = []; foreach ($timeless as $tl) $tlc[$tl['table']] = count($tl['rows']);
        $graphNodes = [
            ['id'=>'user',                 'label'=>$ddName,          'count'=>$member ? 1 : 0,            'color'=>'#c0392b','attr'=>'—',      'link'=>$member ? 'index.php?action=view&id='.(int)$member['id'] : null],
            ['id'=>'reporter_transactions','label'=>'FRB Spenden',    'count'=>$gtc['frb']??0,             'color'=>'#27ae60','attr'=>'email',  'link'=>null],
            ['id'=>'frbobject',            'label'=>'FRB Objekte',    'count'=>$gtc['frbobject']??0,       'color'=>'#1abc9c','attr'=>'email',  'link'=>null],
            ['id'=>'z2',                   'label'=>'Bestellungen',   'count'=>$gtc['order']??0,           'color'=>'#e67e22','attr'=>'email',  'link'=>null],
            ['id'=>'consultation',         'label'=>'Sprechstunden',  'count'=>$gtc['consultation']??0,    'color'=>'#0984e3','attr'=>'userid', 'link'=>null],
            ['id'=>'newsletter',           'label'=>'Newsletter',     'count'=>$gtc['newsletter']??0,      'color'=>'#8e44ad','attr'=>'email',  'link'=>null],
            ['id'=>'useraction',           'label'=>'Aktionen',       'count'=>$gtc['useraction']??0,      'color'=>'#fd7e14','attr'=>'email',  'link'=>null],
            ['id'=>'passwordhistory',      'label'=>'Passwörter',     'count'=>$gtc['passwordhistory']??0, 'color'=>'#6610f2','attr'=>'email',  'link'=>null],
            ['id'=>'user_sync_diff',       'label'=>'Sync-Diffs',     'count'=>$gtc['sync_diff']??0,       'color'=>'#20c997','attr'=>'email',  'link'=>null],
            ['id'=>'mailer',               'label'=>'Mailer',         'count'=>count($mailerRows),         'color'=>'#2980b9','attr'=>'address','link'=>null],
            ['id'=>'reporter_persons',     'label'=>'FRB Person',     'count'=>$frb_person?1:0,            'color'=>'#16a085','attr'=>'email',  'link'=>null],
            ['id'=>'user_sync_duplicates', 'label'=>'Sync-Duplikate', 'count'=>$gtc['sync_dup']??0,        'color'=>'#e83e8c','attr'=>'email',  'link'=>null],
            ['id'=>'ap',                   'label'=>'Aktionspartner', 'count'=>$tlc['ap']??0,              'color'=>'#10b981','attr'=>'email',  'link'=>$apViewLink],
            ['id'=>'ba',                   'label'=>'Beauftragter',   'count'=>$tlc['ba']??0,              'color'=>'#0ea5e9','attr'=>'email',  'link'=>$baViewLink],
        ];

        // ── Existing analysis ──────────────────────────────────
        try {
            ddEnsureAnalysisTable($db);
            $s = $db->prepare("SELECT * FROM deep_dive_analysis WHERE email=:e LIMIT 1");
            $s->execute([':e'=>$email]);
            $existingAnalysis = $s->fetch() ?: null;
        } catch (Throwable) {}

        // ── Abgleich: Mailer ↔ Auslöser (z2 + frbobject) ──────
        // Klassifizierung: bekannte Benutzer-Schlüsselwörter → User-Pool, Rest → Admin
        $mailerUser  = [];
        $mailerAdmin = [];
        foreach ($mailerRows as $mail) {
            $subj = strtolower($mail['subject'] ?? '');
            $isUser = str_contains($subj, 'spende') || str_contains($subj, 'bestellung') ||
                      str_contains($subj, 'mitglied') || str_contains($subj, 'newsletter') ||
                      str_contains($subj, 'danke') || str_contains($subj, 'bestätigung') ||
                      str_contains($subj, 'receipt') || str_contains($subj, 'quittung');
            if ($isUser) {
                $mailerUser[] = $mail;
            } else {
                $mailerAdmin[] = $mail;
            }
        }

        // Greedy-Matching: für jeden Auslöser (z2+frbobject) nächste Mailer-Mail suchen
        $triggerPool     = array_filter($events, fn($ev) => in_array($ev['type'], ['order', 'frbobject'], true));
        $usedMailerIds   = [];
        $usedTriggerKeys = [];

        foreach ($triggerPool as $ev) {
            $key = $ev['type'] . '_' . $ev['ts'];
            if (isset($usedTriggerKeys[$key])) continue;

            $pool = $mailerUser;

            $bestMail  = null;
            $bestScore = PHP_INT_MAX;

            foreach ($pool as $mail) {
                if (isset($usedMailerIds[$mail['id']])) continue;
                $mailTs = strtotime($mail['timestamp']);
                $rawDiff = $mailTs - $ev['ts'];
                if (abs($rawDiff) > 7 * 86400) continue;
                // Mails nach dem Auslöser bevorzugen; Mails davor 2× schlechter bewerten
                $score = $rawDiff >= 0 ? $rawDiff : abs($rawDiff) * 2;
                if ($score < $bestScore) {
                    $bestMail  = $mail;
                    $bestScore = $score;
                }
            }

            $matchedPairs[]        = [
                'trigger' => $ev,
                'mailer'  => $bestMail,
                'diff'    => $bestMail ? (strtotime($bestMail['timestamp']) - $ev['ts']) : null,
            ];
            $usedTriggerKeys[$key] = true;
            if ($bestMail) $usedMailerIds[$bestMail['id']] = true;
        }

        $unmatchedUserMailer = array_values(array_filter($mailerUser, fn($m) => !isset($usedMailerIds[$m['id']])));
        usort($matchedPairs, fn($a, $b) => $b['trigger']['ts'] - $a['trigger']['ts']);

        // ── ap / ba view links (from timeless) ────────────────
        foreach ($timeless as $tl) {
            if ($tl['table'] === 'ap' && !empty($tl['rows']))
                $apViewLink = 'aktionspartner.php?action=view&id=' . (int)($tl['rows'][0]['ID'] ?? 0);
            if ($tl['table'] === 'ba' && !empty($tl['rows']))
                $baViewLink = 'beauftragte.php?action=view&id=' . urlencode((string)($tl['rows'][0]['baid'] ?? ''));
        }

        // ── Newsletter-Versendungen + Reaktions-Visualisierung ──
        try {
            $s = $db->query("SELECT id, sent_at, subject FROM newsletter_sends ORDER BY sent_at DESC LIMIT 30");
            $nlSends = $s->fetchAll();
        } catch (Throwable) {}

        foreach ($nlSends as $nl) {
            $sendTs = strtotime($nl['sent_at'] ?? '');
            if (!$sendTs) continue;
            $winEnd = $sendTs + 14 * 86400;
            $reactEvs = [];
            foreach ($events as $ev) {
                if ($ev['ts'] >= $sendTs && $ev['ts'] <= $winEnd) {
                    $reactEvs[] = $ev;
                }
            }
            // Auch useraction-Timestamps prüfen (eigene kompakte Abfrage)
            $nlReactions[] = [
                'nl'      => $nl,
                'sendTs'  => $sendTs,
                'events'  => $reactEvs,
                'reacted' => !empty($reactEvs),
            ];
        }
    }
}

$byDay  = [];
foreach ($events as $idx => $ev) $byDay[date('Y-m-d',$ev['ts'])][] = $idx;
$dbName = defined('DB_NAME') ? DB_NAME : 'DHSADAPTER_STAGE';

// ── Output ────────────────────────────────────────────────────

layoutStart('Deep-Dive User', 'member_history', 'mitglieder');
?>

<style>
/* ── Timeline ─────────────────────────────────────────────── */
.dd-timeline { position:relative; padding-left:80px; }
.dd-timeline::before {
    content:''; position:absolute; left:45px; top:0; bottom:0;
    width:2px; background:#dee2e6; border-radius:2px; z-index:0;
}
.dd-day-group { display:flex; gap:1.25rem; margin-bottom:1.75rem; align-items:flex-start; }
.dd-day-bubble {
    flex:0 0 90px; margin-left:-80px;
    display:flex; flex-direction:column; align-items:center; justify-content:center;
    background:#fff; border:2px solid #dee2e6; border-radius:50px;
    padding:8px 6px; text-align:center; position:relative; z-index:2;
    box-shadow:0 2px 8px rgba(0,0,0,.09); line-height:1.2;
}
.dd-day-bubble .day-num  { font-size:1.35rem; font-weight:700; color:#212529; }
.dd-day-bubble .day-mon  { font-size:.62rem; text-transform:uppercase; color:#6c757d; letter-spacing:.05em; }
.dd-day-bubble .day-year { font-size:.58rem; color:#adb5bd; }
.dd-events { flex:1; min-width:0; display:flex; flex-direction:column; gap:.5rem; padding-top:.25rem; }
.dd-event {
    display:flex; align-items:flex-start; gap:.6rem;
    background:#fff; border:1px solid #e9ecef; border-radius:10px;
    padding:.5rem .75rem; cursor:pointer; position:relative;
    transition:box-shadow .15s, border-color .15s;
}
.dd-event:hover { box-shadow:0 3px 10px rgba(0,0,0,.1); border-color:#ced4da; }
.dd-event.hidden { display:none !important; }
.dd-event::before {
    content:''; position:absolute; left:0; top:0; bottom:0;
    width:4px; border-radius:10px 0 0 10px; background:var(--ev-color);
}
.dd-event-icon {
    width:30px; height:30px; border-radius:50%; flex-shrink:0;
    display:flex; align-items:center; justify-content:center; font-size:.9rem;
    background:color-mix(in srgb, var(--ev-color) 15%, white); color:var(--ev-color);
}
.dd-event-time   { font-size:.65rem; color:#adb5bd; white-space:nowrap; padding-top:3px; flex-shrink:0; }
.dd-event-body   { flex:1; min-width:0; }
.dd-event-label  { font-size:.8rem; font-weight:600; color:#212529; line-height:1.3; }
.dd-event-detail { font-size:.72rem; color:#6c757d; line-height:1.3; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; max-width:400px; }
.dd-frb-type { display:inline-block; font-size:.62rem; font-weight:700; background:#fee2e2; color:#991b1b; border-radius:4px; padding:.05rem .35rem; margin-top:.2rem; }

/* Filter pills — toggle style */
.dd-filters .btn-filter {
    font-size:.75rem; padding:.25rem .65rem; border-radius:50px;
    border:1.5px solid var(--fc); color:var(--fc);
    background:transparent; transition:background .15s, color .15s, opacity .15s;
    cursor:pointer;
}
.dd-filters .btn-filter.active { background:var(--fc); color:#fff !important; }
.dd-filters .btn-filter:not(.active) { opacity:.7; }

/* Analysis card */
.dd-analysis { font-size:.82rem; line-height:1.6; white-space:pre-wrap; }
.dd-analysis-wrap { background:#f8f9fa; border-radius:8px; padding:.75rem 1rem; border:1px solid #e9ecef; }

/* Timeless */
.dd-timeless-table th { font-size:.72rem; font-weight:600; color:#6c757d; white-space:nowrap; }
.dd-timeless-table td { font-size:.75rem; vertical-align:top; }

/* Order group */
.dd-order-group { display:flex; flex-direction:column; gap:0; }
.dd-order-group.hidden { display:none !important; }
.dd-order-group-header { cursor:pointer; user-select:none; }
.dd-og-chevron { transition:transform .25s ease; color:#adb5bd; font-size:.8rem; flex-shrink:0; }
.dd-order-group-header[aria-expanded="true"] .dd-og-chevron { transform:rotate(180deg); }
.dd-order-sub { margin-left:.75rem; opacity:.92; }
.dd-order-sub::before { opacity:.55; }

@media print {
    .no-print { display:none !important; }
    .dd-event { break-inside:avoid; box-shadow:none !important; border-color:#dee2e6 !important; }
    .dd-day-bubble { border-color:#adb5bd; }
    body { font-size:11pt; }
}
</style>

<!-- ── Search ── -->
<form method="GET" action="history.php" class="mb-4 no-print">
    <div class="card">
        <div class="card-body">
            <div class="row g-3 align-items-end">
                <div class="col-md-5">
                    <label class="form-label small fw-semibold">Person suchen</label>
                    <input type="text" name="q" class="form-control" autofocus
                           value="<?= e($q) ?>" placeholder="E-Mail, UID oder Name eingeben...">
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-semibold">Suchfeld</label>
                    <div class="d-flex gap-3 mt-1">
                        <?php foreach (['email'=>'E-Mail','uid'=>'UID','name'=>'Name'] as $val=>$lbl): ?>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="field"
                                   id="f_<?= $val ?>" value="<?= $val ?>"
                                   <?= $field===$val?'checked':'' ?>>
                            <label class="form-check-label" for="f_<?= $val ?>"><?= $lbl ?></label>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="col-md-3">
                    <button class="btn btn-primary w-100" type="submit">
                        <i class="bi bi-search me-1"></i>Suchen
                    </button>
                </div>
            </div>
        </div>
    </div>
</form>

<?php if ($q !== '' && $member === null && $searchEmail === null): ?>
<div class="alert alert-warning no-print">
    <i class="bi bi-exclamation-triangle me-2"></i>
    Kein Mitglied gefunden für <strong><?= e($q) ?></strong> (Feld: <?= e($field) ?>).
    Fragmentsuche ist nur über das E-Mail-Feld möglich.
</div>
<?php elseif ($q !== '' && $member === null && $searchEmail !== null): ?>
<div class="alert alert-info no-print">
    <i class="bi bi-puzzle me-2"></i>
    Kein Benutzerdatensatz für <strong><?= e($q) ?></strong> – zeige verfügbare Fragment-Daten aus anderen Tabellen.
</div>
<?php endif; ?>

<?php if ($searchEmail !== null): ?>
<?php
$isFragment = ($member === null);
$fullName = $isFragment ? $searchEmail : trim(($member['firstname']??'').' '.($member['lastname']??''));
if (!$isFragment && $fullName === '') $fullName = $member['name'] ?? '—';
?>

<!-- ── Connection graph ── -->
<?php if (!empty($graphNodes)): ?>
<?php
$hasAny    = count(array_filter($graphNodes, fn($n) => $n['id'] !== 'user' && $n['count'] > 0));
$connCount = $hasAny;
?>
<div class="card mb-3 no-print" style="background:#fafafa">
    <div class="card-header d-flex align-items-center gap-2 py-2 border-bottom-0">
        <i class="bi bi-diagram-3 text-secondary"></i>
        <span class="fw-bold small">Datenbankverknüpfungen</span>
        <span class="badge bg-secondary-subtle text-secondary ms-1" style="font-size:.7rem"><?= $connCount ?> Tabellen mit Daten</span>
        <span class="text-muted ms-auto" style="font-size:.72rem">Verbindungen via Attribut · Klick auf Knoten öffnet Datensatz</span>
    </div>
    <div class="card-body p-2">
        <?= ddRenderGraph($graphNodes) ?>
    </div>
    <!-- Legend: connected vs. empty -->
    <div class="card-footer d-flex flex-wrap gap-3 py-2 border-top-0" style="font-size:.72rem;background:#fafafa">
        <span class="d-flex align-items-center gap-1">
            <span style="width:10px;height:10px;border-radius:50%;background:#27ae60;display:inline-block"></span>
            <span>Ausgefüllter Kreis = Datensatz vorhanden</span>
        </span>
        <span class="d-flex align-items-center gap-1">
            <span style="width:10px;height:10px;border-radius:50%;border:1.5px dashed #adb5bd;display:inline-block"></span>
            <span>Gestrichelter Kreis = kein Eintrag gefunden</span>
        </span>
        <span class="d-flex align-items-center gap-1">
            <i class="bi bi-link text-muted"></i>
            <span>Kantenbeschriftung = verknüpfendes Attribut</span>
        </span>
    </div>
</div>
<?php endif; ?>

<!-- ── Person header ── -->
<?php if (!empty($bcLookup)): ?>
<?php
    $bcC       = $bcLookup['contact'] ?? null;
    $bcFound   = !empty($bcLookup['found']);
    $bcOk      = !empty($bcLookup['ok']);
    $bcAllowed = !empty($bcLookup['allowed']);
    $bcName    = $bcC ? trim(((string)($bcC['name'] ?? '')) . ' ' . ((string)($bcC['name2'] ?? ''))) : '';
    if ($bcName === '' && $bcC) $bcName = trim(((string)($bcC['firstName'] ?? '')) . ' ' . ((string)($bcC['surname'] ?? '')));
?>
<div class="card mb-3" style="border-left:4px solid #0d6efd">
    <div class="card-body py-2 px-3">
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <i class="bi bi-cloud-arrow-down" style="color:#0d6efd"></i>
            <span class="fw-bold small" style="color:#0d6efd">Business Central (Live)</span>
            <?php if ($bcFound): ?>
                <span class="badge <?= $bcAllowed ? 'bg-success' : 'bg-secondary' ?>" style="font-size:.7rem"><?= $bcAllowed ? 'Mitglied' : 'Kontakt' ?></span>
            <?php elseif ($bcOk): ?>
                <span class="badge bg-light text-muted border" style="font-size:.7rem">kein BC-Treffer</span>
            <?php else: ?>
                <span class="badge bg-warning-subtle text-warning-emphasis border" style="font-size:.7rem" title="<?= e($bcLookup['error'] ?? '') ?>">BC nicht erreichbar</span>
            <?php endif; ?>
            <?php if ($bcFound): ?>
            <span class="text-muted ms-2" style="font-size:.8rem">
                <code><?= e($bcC['no'] ?? '') ?></code> · <?= e($bcName ?: '—') ?>
                <?php if (!empty($bcC['eMail'])): ?> · <?= e($bcC['eMail']) ?><?php endif; ?>
                <?php if (!empty($bcC['postCode']) || !empty($bcC['city'])): ?> · <?= e(trim(((string)($bcC['postCode'] ?? '')) . ' ' . ((string)($bcC['city'] ?? '')))) ?><?php endif; ?>
            </span>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ── Person header ext ── -->
<div class="card mb-3" style="border-left:4px solid <?= $isFragment ? '#6c757d' : 'var(--dhs-red)' ?>">
    <div class="card-body py-3">

        <!-- Top row: avatar + meta + actions -->
        <div class="row g-3 align-items-center">
            <div class="col-auto">
                <?php if ($isFragment): ?>
                <div style="width:52px;height:52px;border-radius:50%;background:#e9ecef;display:flex;align-items:center;justify-content:center;font-size:1.4rem;color:#6c757d">
                    <i class="bi bi-puzzle"></i>
                </div>
                <?php else: ?>
                <div style="width:52px;height:52px;border-radius:50%;background:#f0e5e7;display:flex;align-items:center;justify-content:center;font-size:1.4rem;color:var(--dhs-red)">
                    <i class="bi bi-person-fill"></i>
                </div>
                <?php endif; ?>
            </div>
            <div class="col">
                <div class="d-flex align-items-center gap-2 mb-1 flex-wrap">
                    <h5 class="mb-0 fw-bold"><?= e($fullName) ?></h5>
                    <?php if ($isFragment): ?>
                    <span class="badge bg-secondary-subtle text-secondary" style="font-size:.68rem">Fragment</span>
                    <?php endif; ?>
                </div>
                <div class="d-flex flex-wrap gap-3 text-muted small">
                    <?php if ($isFragment): ?>
                    <span><i class="bi bi-envelope me-1"></i><?= e($searchEmail) ?></span>
                    <span class="text-warning-emphasis"><i class="bi bi-info-circle me-1"></i>Kein Benutzerdatensatz vorhanden</span>
                    <?php else: ?>
                    <span><i class="bi bi-envelope me-1"></i><?= e($member['email']??'—') ?></span>
                    <?php if (!empty($member['uid'])): ?><span><i class="bi bi-hash me-1"></i>UID: <?= e($member['uid']) ?></span><?php endif; ?>
                    <?php if (!empty($member['id'])): ?><span><i class="bi bi-fingerprint me-1"></i>ID: <?= e($member['id']) ?></span><?php endif; ?>
                    <?php if (!empty($member['status'])): ?>
                    <span><span class="badge bg-<?= $member['status']==='active'?'success':'secondary' ?>"><?= e($member['status']) ?></span></span>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
            <div class="col-auto no-print">
                <div class="d-flex gap-2 align-items-center flex-wrap">
                    <span class="badge bg-light text-dark border px-3 py-2">
                        <i class="bi bi-calendar-event me-1"></i><?= count($events) ?> Ereignisse
                    </span>
                    <?php if (!empty($timeless)): ?>
                    <span class="badge bg-light text-dark border px-3 py-2">
                        <i class="bi bi-database me-1"></i><?= count($timeless) ?> zeitlose Tabellen
                    </span>
                    <?php endif; ?>
                    <?php if (!$isFragment): ?>
                    <a href="index.php?action=edit&id=<?= (int)$member['id'] ?>" class="btn btn-outline-primary btn-sm">
                        <i class="bi bi-pencil me-1"></i>Bearbeiten
                    </a>
                    <?php endif; ?>
                    <!-- Analyse button -->
                    <button id="btnAnalyse" class="btn btn-sm <?= $existingAnalysis ? 'btn-outline-secondary' : 'btn-outline-success' ?>"
                            data-email="<?= e($searchEmail) ?>"
                            data-csrf="<?= e(csrfToken()) ?>">
                        <i class="bi <?= $existingAnalysis ? 'bi-arrow-clockwise' : 'bi-cpu' ?> me-1"></i>
                        <?= $existingAnalysis ? 'Re-Analysiere Person' : 'Person analysieren' ?>
                    </button>
                </div>
            </div>
        </div>

        <!-- FRB person info -->
        <?php if ($frb_person): ?>
        <div class="d-flex flex-wrap gap-3 text-muted small mt-2 pt-2 border-top">
            <?php if (!empty($frb_person['person_id'])): ?><span><i class="bi bi-person-badge me-1"></i>FRB Person-ID: <?= e($frb_person['person_id']) ?></span><?php endif; ?>
            <?php if (!empty($frb_person['birthday'])): ?><span><i class="bi bi-cake me-1"></i><?= e($frb_person['birthday']) ?></span><?php endif; ?>
            <?php if (!empty($frb_person['phone'])): ?><span><i class="bi bi-telephone me-1"></i><?= e($frb_person['phone']) ?></span><?php endif; ?>
            <?php if (!empty($frb_person['city'])): ?><span><i class="bi bi-geo-alt me-1"></i><?= e($frb_person['city']) ?></span><?php endif; ?>
        </div>
        <?php endif; ?>

        <!-- Analysis section -->
        <div id="ddAnalysisSection" class="mt-3 pt-2 border-top <?= $existingAnalysis ? '' : 'd-none' ?>">
            <div class="d-flex align-items-center gap-2 mb-2 flex-wrap">
                <i class="bi bi-cpu text-success"></i>
                <span class="small fw-semibold text-success">KI-Analyse</span>
                <span class="text-muted small" id="ddAnalysisDate">
                    <?= $existingAnalysis ? e(date('d.m.Y H:i', strtotime($existingAnalysis['created_at']??'now'))) : '' ?>
                </span>
                <span class="text-muted small" id="ddAnalysisModel">
                    <?= $existingAnalysis ? ' · ' . e($existingAnalysis['model']??'') : '' ?>
                </span>
                <!-- Score badge — wird per JS befüllt -->
                <?php
                $initScore = null;
                if ($existingAnalysis && !empty($existingAnalysis['analysis'])) {
                    if (preg_match('/POTENTIAL-SCORE:\s*(\d+)\s*\/\s*100/i', $existingAnalysis['analysis'], $sm)) {
                        $initScore = (int)$sm[1];
                    }
                }
                ?>
                <span id="ddScoreBadge" class="ms-auto <?= $initScore !== null ? '' : 'd-none' ?>"
                      style="display:inline-flex;align-items:center;gap:.4rem;font-size:.78rem;font-weight:700;
                             padding:.3rem .75rem;border-radius:50px;background:<?= $initScore !== null ? ($initScore >= 70 ? '#d4edda' : ($initScore >= 40 ? '#fff3cd' : '#f8d7da')) : '#e9ecef' ?>;
                             color:<?= $initScore !== null ? ($initScore >= 70 ? '#155724' : ($initScore >= 40 ? '#856404' : '#721c24')) : '#6c757d' ?>">
                    <i class="bi <?= $initScore !== null ? ($initScore >= 70 ? 'bi-star-fill' : ($initScore >= 40 ? 'bi-star-half' : 'bi-star')) : 'bi-star' ?>"></i>
                    Potential: <span id="ddScoreValue"><?= $initScore !== null ? $initScore . '/100' : '' ?></span>
                </span>
            </div>
            <div class="dd-analysis-wrap">
                <div class="dd-analysis" id="ddAnalysisText"><?= $existingAnalysis ? e($existingAnalysis['analysis']??'') : '' ?></div>
                <div id="ddAnalysisSpinner" class="d-none py-3 text-center text-muted small">
                    <div class="spinner-border spinner-border-sm me-2"></div>Analysiere Person mit KI… (kann 20–30 Sek. dauern)
                </div>
                <div id="ddAnalysisError" class="d-none text-danger small mt-1"></div>
            </div>
        </div>

    </div>
</div>

<?php
// ── Newsletter-Reaktions-Karte ──────────────────────────────
$nlTotal    = count($nlReactions);
$nlHit      = count(array_filter($nlReactions, fn($r) => $r['reacted']));
$nlPct      = $nlTotal > 0 ? round($nlHit / $nlTotal * 100) : 0;
$nlWithEvs  = array_filter($nlReactions, fn($r) =>  $r['reacted']);
$nlNoEvs    = array_filter($nlReactions, fn($r) => !$r['reacted']);
$showNlCard = $nlTotal > 0;

// ── Kommunikationsabgleich ──────────────────────────────────
$cntMatched   = count(array_filter($matchedPairs, fn($p) => $p['mailer'] !== null));
$cntNoMail    = count(array_filter($matchedPairs, fn($p) => $p['mailer'] === null));
$cntNoTrigger = count($unmatchedUserMailer);
$cntAdmin     = count($mailerAdmin);
$showAbgleich = !empty($matchedPairs) || !empty($unmatchedUserMailer) || !empty($mailerAdmin);
?>

<?php if ($showNlCard): ?>
<!-- ── Newsletter-Reaktion ── -->
<div class="card mb-3 no-print">
    <div class="card-header d-flex align-items-center gap-2 flex-wrap py-2">
        <i class="bi bi-envelope-open text-primary"></i>
        <span class="fw-bold">Newsletter-Reaktion</span>
        <small class="text-muted">Aktivität in +14-Tage-Fenster nach Versand</small>
        <div class="ms-auto d-flex align-items-center gap-2 flex-wrap">
            <!-- Mini-Balkendiagramm -->
            <span class="d-inline-flex gap-px" style="gap:2px" title="Reaktionsmuster (neueste rechts)">
            <?php foreach (array_reverse($nlReactions) as $r): ?>
            <span title="<?= e(date('d.m.Y', $r['sendTs'])) . ': ' . ($r['reacted'] ? count($r['events']).' Reaktion(en)' : 'keine') ?>"
                  style="width:7px;height:18px;border-radius:2px;background:<?= $r['reacted'] ? '#28a745' : '#dee2e6' ?>;flex-shrink:0"></span>
            <?php endforeach; ?>
            </span>
            <?php
            $rateCls = $nlPct >= 60 ? 'text-success' : ($nlPct >= 30 ? 'text-warning' : 'text-danger');
            ?>
            <span class="fw-bold <?= $rateCls ?>" style="font-size:.85rem"><?= $nlHit ?>/<?= $nlTotal ?> reagiert (<?= $nlPct ?>%)</span>
        </div>
    </div>

    <div class="card-body p-3">
        <?php if ($nlHit > 0): ?>
        <!-- Sends mit Reaktion -->
        <div class="d-flex flex-column gap-2 mb-<?= !empty($nlNoEvs) ? '3' : '0' ?>">
        <?php foreach ($nlWithEvs as $r):
            $daysSince = (int)round((time() - $r['sendTs']) / 86400);
        ?>
        <div class="rounded-3 overflow-hidden" style="border:1.5px solid #a3d9b8">
            <!-- Header: Newsletter-Info -->
            <div class="d-flex align-items-center gap-2 px-3 py-2" style="background:#f6fef9">
                <i class="bi bi-envelope-fill" style="color:#28a745;font-size:.85rem;flex-shrink:0"></i>
                <span class="fw-semibold" style="font-size:.82rem"><?= e($r['nl']['subject'] ?: '(kein Betreff)') ?></span>
                <span class="text-muted ms-auto" style="font-size:.72rem;white-space:nowrap"><?= date('d.m.Y', $r['sendTs']) ?></span>
                <span class="badge" style="background:#c3e6cb;color:#155724;font-size:.65rem"><?= count($r['events']) ?> Reaktion<?= count($r['events']) !== 1 ? 'en' : '' ?></span>
            </div>
            <!-- Reaktions-Events -->
            <div class="d-flex flex-wrap gap-2 px-3 py-2" style="background:#fff">
            <?php foreach ($r['events'] as $ev):
                $evDiff = $ev['ts'] - $r['sendTs'];
                $evDiffStr = $evDiff < 3600 ? '<1h' : ($evDiff < 86400 ? round($evDiff/3600).'h' : round($evDiff/86400).'d');
            ?>
            <div class="d-flex align-items-center gap-1 rounded-2 px-2 py-1"
                 style="background:#f8f9fa;border:1px solid #e9ecef;font-size:.72rem">
                <i class="bi <?= e($ev['icon']) ?>" style="color:<?= $ev['color'] ?>"></i>
                <span class="fw-semibold" style="color:#212529"><?= e($ev['label']) ?></span>
                <span class="text-muted"><?= date('d.m.', $ev['ts']) ?></span>
                <span class="badge" style="background:<?= $ev['color'] ?>;font-size:.6rem;opacity:.85">+<?= $evDiffStr ?></span>
            </div>
            <?php endforeach; ?>
            </div>
        </div>
        <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php if (!empty($nlNoEvs)): ?>
        <!-- Sends ohne Reaktion (collapsed) -->
        <div class="accordion accordion-flush" id="accNlNoReact">
            <div class="accordion-item border rounded-2">
                <h2 class="accordion-header">
                    <button class="accordion-button collapsed py-2 small rounded-2" type="button"
                            data-bs-toggle="collapse" data-bs-target="#colNlNoReact">
                        <i class="bi bi-envelope text-muted me-2"></i>
                        <span class="fw-semibold text-muted">Ohne messbare Reaktion</span>
                        <span class="badge bg-secondary-subtle text-secondary ms-2" style="font-size:.65rem"><?= count($nlNoEvs) ?></span>
                    </button>
                </h2>
                <div id="colNlNoReact" class="accordion-collapse collapse">
                    <div class="accordion-body p-2">
                        <div class="d-flex flex-column gap-1">
                        <?php foreach ($nlNoEvs as $r): ?>
                        <div class="d-flex align-items-center gap-2 px-2 py-1 rounded" style="background:#f8f9fa;font-size:.78rem">
                            <span style="width:8px;height:8px;border-radius:50%;background:#dee2e6;flex-shrink:0"></span>
                            <span class="text-muted" style="flex:0 0 90px;font-size:.72rem"><?= date('d.m.Y', $r['sendTs']) ?></span>
                            <span class="text-muted text-truncate"><?= e($r['nl']['subject'] ?: '(kein Betreff)') ?></span>
                        </div>
                        <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($nlHit === 0): ?>
        <div class="text-muted small py-1">
            <i class="bi bi-info-circle me-1"></i>Bei keiner der <?= $nlTotal ?> analysierten Versendungen war innerhalb von 14 Tagen Aktivität messbar.
        </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<?php if ($showAbgleich): ?>
<!-- ── Kommunikationsabgleich ── -->
<div class="card mb-3 no-print">
    <div class="card-header d-flex align-items-center gap-2 flex-wrap py-2">
        <i class="bi bi-envelope-arrow-up text-primary"></i>
        <span class="fw-bold">Kommunikationsabgleich</span>
        <small class="text-muted">Bestellungen &amp; FRB-Objekte ↔ Mailer</small>
        <div class="ms-auto d-flex gap-1 flex-wrap">
            <?php if ($cntMatched > 0): ?>
            <span class="badge" style="background:#d4edda;color:#155724;font-size:.7rem"><?= $cntMatched ?> zugeordnet</span>
            <?php endif; ?>
            <?php if ($cntNoMail > 0): ?>
            <span class="badge" style="background:#fff3cd;color:#856404;font-size:.7rem"><?= $cntNoMail ?> ohne Mailer</span>
            <?php endif; ?>
            <?php if ($cntNoTrigger > 0): ?>
            <span class="badge" style="background:#cff4fc;color:#055160;font-size:.7rem"><?= $cntNoTrigger ?> ohne Auslöser</span>
            <?php endif; ?>
            <?php if ($cntAdmin > 0): ?>
            <span class="badge bg-secondary-subtle text-secondary" style="font-size:.7rem"><?= $cntAdmin ?> System</span>
            <?php endif; ?>
        </div>
    </div>

    <div class="card-body p-3">

        <?php if (!empty($matchedPairs)): ?>
        <!-- Spalten-Header -->
        <div class="row g-0 mb-2 px-1" style="font-size:.67rem;font-weight:700;color:#adb5bd;text-transform:uppercase;letter-spacing:.07em">
            <div class="col-5 ps-1">Auslöser</div>
            <div class="col-2 text-center">Match</div>
            <div class="col-5 ps-1">Mailer-E-Mail</div>
        </div>

        <div class="d-flex flex-column gap-2 mb-2">
        <?php foreach ($matchedPairs as $pair):
            $ev        = $pair['trigger'];
            $mail      = $pair['mailer'];
            $diff      = $pair['diff'];
            $isMatched = ($mail !== null);
            $typeColor = $ev['type'] === 'frbobject' ? '#17a589' : '#e67e22';
            $typeLbl   = $ev['type'] === 'frbobject' ? 'FRB-Objekt' : 'Bestellung';
            $typeIcon  = $ev['type'] === 'frbobject' ? 'bi-cash-stack' : 'bi-cart-fill';
            $rowBg     = $isMatched ? '#f6fef9' : '#fffbf2';
            $rowBorder = $isMatched ? '#a3d9b8' : '#ffd18c';
        ?>
        <div class="d-flex align-items-stretch gap-0 rounded-3 overflow-hidden"
             style="border:1.5px solid <?= $rowBorder ?>">

            <!-- Auslöser -->
            <div class="flex-fill p-2" style="background:<?= $rowBg ?>;min-width:0">
                <div class="d-flex align-items-center gap-2 mb-1">
                    <span class="badge" style="background:<?= $typeColor ?>;font-size:.62rem;letter-spacing:.02em">
                        <i class="bi <?= $typeIcon ?> me-1"></i><?= $typeLbl ?>
                    </span>
                    <span class="text-muted" style="font-size:.7rem"><?= date('d.m.Y', $ev['ts']) ?></span>
                </div>
                <div style="font-size:.78rem;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e($ev['label']) ?></div>
                <?php if (!empty($ev['detail'])): ?>
                <div class="text-muted" style="font-size:.68rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e(trim($ev['detail'], ' ·')) ?></div>
                <?php endif; ?>
            </div>

            <!-- Verbinder -->
            <div class="d-flex flex-column align-items-center justify-content-center px-2"
                 style="background:#fff;flex:0 0 72px;border-left:1px solid <?= $rowBorder ?>;border-right:1px solid <?= $rowBorder ?>">
                <?php if ($isMatched): ?>
                <i class="bi bi-arrow-right-circle-fill" style="font-size:1.15rem;color:#28a745"></i>
                <span class="mt-1 fw-bold" style="font-size:.62rem;color:#28a745;white-space:nowrap"><?= ddTimeDiff($diff) ?></span>
                <?php else: ?>
                <i class="bi bi-dash-circle text-muted" style="font-size:1.15rem"></i>
                <span class="text-muted mt-1" style="font-size:.6rem">kein Mailer</span>
                <?php endif; ?>
            </div>

            <!-- Mailer -->
            <div class="flex-fill p-2" style="background:<?= $rowBg ?>;min-width:0">
                <?php if ($isMatched): ?>
                <div class="d-flex align-items-center gap-2 mb-1">
                    <i class="bi bi-envelope-fill" style="font-size:.7rem;color:#6c757d"></i>
                    <span class="text-muted" style="font-size:.7rem"><?= date('d.m.Y H:i', strtotime($mail['timestamp'])) ?></span>
                    <?= ddSmtpBadge($mail['smtp_response'] ?? null) ?>
                </div>
                <div style="font-size:.78rem;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e($mail['subject']) ?></div>
                <?php if (!empty($mail['content'])): ?>
                <div class="text-muted" style="font-size:.68rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">
                    <?= e(mb_substr(strip_tags(str_replace(['<br>','<br/>','</p>',"\r","\n"], ' ', $mail['content'])), 0, 120)) ?>
                </div>
                <?php endif; ?>
                <?php else: ?>
                <div class="text-muted fst-italic d-flex align-items-center gap-2 h-100">
                    <i class="bi bi-envelope-x" style="font-size:.85rem"></i>
                    <span style="font-size:.78rem">Kein Mailer gefunden (±7 Tage)</span>
                </div>
                <?php endif; ?>
            </div>

        </div>
        <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- Nicht zugeordnete Benutzer-Mails + System-Benachrichtigungen -->
        <?php if (!empty($unmatchedUserMailer) || !empty($mailerAdmin)): ?>
        <div class="accordion accordion-flush" id="accMailerExtra">

            <?php if (!empty($unmatchedUserMailer)): ?>
            <div class="accordion-item border rounded-2 mb-2">
                <h2 class="accordion-header">
                    <button class="accordion-button collapsed py-2 small rounded-2" type="button"
                            data-bs-toggle="collapse" data-bs-target="#colMailNoTrigger">
                        <i class="bi bi-envelope-exclamation me-2" style="color:#0dcaf0"></i>
                        <span class="fw-semibold">Benutzer-Mails ohne Auslöser</span>
                        <span class="badge ms-2" style="background:#cff4fc;color:#055160;font-size:.65rem"><?= count($unmatchedUserMailer) ?></span>
                    </button>
                </h2>
                <div id="colMailNoTrigger" class="accordion-collapse collapse">
                    <div class="accordion-body p-2">
                        <div class="d-flex flex-column gap-1">
                        <?php foreach ($unmatchedUserMailer as $mail): ?>
                        <div class="d-flex align-items-center gap-2 px-2 py-1 rounded" style="background:#f8f9fa;font-size:.78rem">
                            <span class="text-muted" style="flex:0 0 115px;font-size:.72rem"><?= date('d.m.Y H:i', strtotime($mail['timestamp'])) ?></span>
                            <span class="flex-fill fw-semibold text-truncate"><?= e($mail['subject']) ?></span>
                            <?= ddSmtpBadge($mail['smtp_response'] ?? null) ?>
                        </div>
                        <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <?php if (!empty($mailerAdmin)): ?>
            <div class="accordion-item border rounded-2">
                <h2 class="accordion-header">
                    <button class="accordion-button collapsed py-2 small rounded-2" type="button"
                            data-bs-toggle="collapse" data-bs-target="#colMailAdmin">
                        <i class="bi bi-gear me-2 text-secondary"></i>
                        <span class="fw-semibold">System-Benachrichtigungen</span>
                        <span class="badge bg-secondary-subtle text-secondary ms-2" style="font-size:.65rem"><?= count($mailerAdmin) ?></span>
                    </button>
                </h2>
                <div id="colMailAdmin" class="accordion-collapse collapse">
                    <div class="accordion-body p-2">
                        <div class="d-flex flex-column gap-1">
                        <?php foreach ($mailerAdmin as $mail): ?>
                        <div class="d-flex align-items-center gap-2 px-2 py-1 rounded" style="background:#f8f9fa;font-size:.78rem">
                            <span class="text-muted" style="flex:0 0 115px;font-size:.72rem"><?= date('d.m.Y H:i', strtotime($mail['timestamp'])) ?></span>
                            <span class="flex-fill fw-semibold text-truncate"><?= e($mail['subject']) ?></span>
                            <?= ddSmtpBadge($mail['smtp_response'] ?? null) ?>
                        </div>
                        <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
            <?php endif; ?>

        </div>
        <?php endif; ?>

        <?php if (empty($matchedPairs) && empty($unmatchedUserMailer) && empty($mailerAdmin)): ?>
        <div class="text-muted small py-2 ps-1">
            <i class="bi bi-info-circle me-1"></i>Keine Mailer-Einträge für diese Person gefunden.
        </div>
        <?php endif; ?>

    </div>
</div>
<?php endif; ?>

<?php if (empty($events)&&empty($timeless)): ?>
<div class="alert alert-info"><i class="bi bi-info-circle me-2"></i>Keine Ereignisse gefunden.</div>
<?php else: ?>

<!-- ── Toolbar ── -->
<?php if (!empty($events)): ?>
<div class="card mb-3 no-print">
    <div class="card-body py-2">
        <div class="d-flex flex-wrap align-items-center gap-2 justify-content-between">
            <div class="dd-filters d-flex flex-wrap gap-1" id="ddFilters">
                <!-- "Alle" pill -->
                <button class="btn-filter btn btn-sm" data-type="all" data-color="#6c757d"
                        style="background:#6c757d;color:#fff;border:1.5px solid #6c757d">
                    <i class="bi bi-list-ul me-1"></i>Alle (<?= count($events) ?>)
                </button>
                <?php
                $typeMeta = [
                    'registration'   => ['label'=>'Registrierung',    'icon'=>'bi-person-plus-fill',  'color'=>'#c0392b'],
                    'frb'            => ['label'=>'FRB Transaktion',   'icon'=>'bi-cash-coin',         'color'=>'#27ae60'],
                    'frbobject'      => ['label'=>'FRB Objekt',        'icon'=>'bi-cash-stack',        'color'=>'#17a589'],
                    'order'          => ['label'=>'Bestellung',        'icon'=>'bi-cart-fill',         'color'=>'#e67e22'],
                    'consultation'   => ['label'=>'Sprechstunde',      'icon'=>'bi-chat-dots-fill',    'color'=>'#0984e3'],
                    'newsletter'     => ['label'=>'Newsletter',        'icon'=>'bi-envelope-fill',     'color'=>'#8e44ad'],
                    'useraction'     => ['label'=>'User-Aktion',       'icon'=>'bi-lightning-fill',    'color'=>'#fd7e14'],
                    'passwordhistory'=> ['label'=>'Passwort',          'icon'=>'bi-key-fill',          'color'=>'#6610f2'],
                    'sync_diff'      => ['label'=>'Sync-Diff',         'icon'=>'bi-arrow-left-right',  'color'=>'#20c997'],
                    'sync_dup'       => ['label'=>'Sync-Duplikat',     'icon'=>'bi-people-fill',       'color'=>'#e83e8c'],
                ];
                $typeCounts = array_count_values(array_column($events,'type'));
                foreach ($typeMeta as $tKey => $tMeta):
                    if (empty($typeCounts[$tKey])) continue;
                ?>
                <button class="btn-filter btn btn-sm" data-type="<?= $tKey ?>" data-color="<?= $tMeta['color'] ?>"
                        style="background:<?= $tMeta['color'] ?>;color:#fff;border:1.5px solid <?= $tMeta['color'] ?>">
                    <i class="bi <?= $tMeta['icon'] ?> me-1"></i><?= $tMeta['label'] ?> (<?= $typeCounts[$tKey] ?>)
                </button>
                <?php endforeach; ?>
            </div>
            <div class="d-flex gap-2">
                <button class="btn btn-sm btn-outline-secondary" id="btnSortToggle">
                    <i class="bi bi-sort-down me-1"></i>Neueste zuerst
                </button>
                <button class="btn btn-sm btn-outline-secondary" onclick="window.print()">
                    <i class="bi bi-printer me-1"></i>Drucken
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ── Timeline ── -->
<div id="ddTimelineWrap" class="dd-timeline mb-4">
<?php foreach (array_keys($byDay) as $day):
    $dayTs   = strtotime($day);
    $dayNum  = date('d',$dayTs);
    $dayMon  = date('M',$dayTs);
    $dayYear = date('Y',$dayTs);

    // Group consecutive order events with identical timestamp
    $dayIndices = $byDay[$day];
    $dayEntries = [];
    $di = 0; $diCount = count($dayIndices);
    while ($di < $diCount) {
        $idx = $dayIndices[$di];
        $ev  = $events[$idx];
        if ($ev['type'] === 'order') {
            $groupTs = $ev['ts'];
            $group   = [$idx];
            $dj = $di + 1;
            while ($dj < $diCount
                   && $events[$dayIndices[$dj]]['type'] === 'order'
                   && $events[$dayIndices[$dj]]['ts']   === $groupTs) {
                $group[] = $dayIndices[$dj];
                $dj++;
            }
            if (count($group) >= 2) {
                $dayEntries[] = ['kind' => 'group', 'ts' => $groupTs, 'indices' => $group];
                $di = $dj;
            } else {
                $dayEntries[] = ['kind' => 'single', 'idx' => $idx];
                $di++;
            }
        } else {
            $dayEntries[] = ['kind' => 'single', 'idx' => $idx];
            $di++;
        }
    }
?>
<div class="dd-day-group" data-day="<?= e($day) ?>">
    <div class="dd-day-bubble" title="<?= e(date('l',$dayTs)) ?>">
        <span class="day-num"><?= $dayNum ?></span>
        <span class="day-mon"><?= e($dayMon) ?></span>
        <span class="day-year"><?= $dayYear ?></span>
    </div>
    <div class="dd-events">
    <?php foreach ($dayEntries as $entry):
        if ($entry['kind'] === 'group'):
            $grpIndices = $entry['indices'];
            $grpTs      = $entry['ts'];
            $grpTime    = date('H:i', $grpTs);
            $grpCount   = count($grpIndices);
            $ogId       = 'og_' . md5($day . '_' . $grpTs);
            $grpLabels  = implode(', ', array_map(fn($i) => $events[$i]['label'], $grpIndices));
    ?>
    <div class="dd-order-group" data-type="order">
        <div class="dd-event dd-order-group-header" style="--ev-color:#e67e22"
             data-bs-toggle="collapse" data-bs-target="#<?= $ogId ?>" aria-expanded="false"
             aria-controls="<?= $ogId ?>">
            <span class="dd-event-time"><?= $grpTime ?></span>
            <span class="dd-event-icon"><i class="bi bi-cart-fill"></i></span>
            <span class="dd-event-body">
                <div class="dd-event-label"><?= $grpCount ?> Bestellungen</div>
                <div class="dd-event-detail"><?= e($grpLabels) ?></div>
            </span>
            <span style="padding-top:2px;margin-left:auto"><i class="bi bi-chevron-down dd-og-chevron"></i></span>
        </div>
        <div class="collapse" id="<?= $ogId ?>">
            <div class="d-flex flex-column gap-2 ps-3 pt-1 pb-1">
            <?php foreach ($grpIndices as $idx):
                $ev=$events[$idx]; $color=$ev['color']; $time=date('H:i',$ev['ts']);
                $extra=$ev['extra']??[];
                $popC='<small class="text-muted">Datenbank: <strong>'.e($dbName).'</strong><br>Tabelle: <strong>'.e($ev['table']).'</strong>';
                foreach ($extra as $ek=>$ev2) {
                    if ($ev2===''||$ev2==='—') continue;
                    $valHtml = ($ek==='fb_type_id')
                        ? '<span style="background:#fee2e2;color:#991b1b;border-radius:3px;padding:0 .3rem;font-weight:700">'.e($ev2).'</span>'
                        : '<strong>'.e($ev2).'</strong>';
                    $popC .= '<br>'.e($ek).': '.$valHtml;
                }
                $popC.='</small>';
            ?>
            <div class="dd-event dd-order-sub" style="--ev-color:<?= $color ?>"
                 data-bs-toggle="popover" data-bs-trigger="click" data-bs-html="true"
                 data-bs-content="<?= htmlspecialchars($popC,ENT_QUOTES) ?>"
                 data-bs-title="<i class='bi <?= e($ev['icon']) ?>' style='color:<?= $color ?>'></i>&nbsp;<?= e($ev['label']) ?>"
                 <?= !empty($ev['link'])?'data-link="'.e($ev['link']).'"':'' ?>>
                <span class="dd-event-time"><?= $time ?></span>
                <span class="dd-event-icon"><i class="bi <?= e($ev['icon']) ?>"></i></span>
                <span class="dd-event-body">
                    <div class="dd-event-label"><?= e($ev['label']) ?></div>
                    <?php if (!empty($ev['detail'])): ?>
                    <div class="dd-event-detail"><?= e(trim($ev['detail'],' ·')) ?></div>
                    <?php endif; ?>
                    <?php if (!empty($ev['fbType'])): ?>
                    <div><span class="dd-frb-type"><?= e($ev['fbType']) ?></span></div>
                    <?php endif; ?>
                </span>
                <?php if (!empty($ev['link'])): ?>
                <span class="no-print" style="padding-top:2px">
                    <a href="<?= e($ev['link']) ?>" class="btn btn-outline-secondary btn-sm"
                       onclick="event.stopPropagation()" style="padding:.15rem .4rem;font-size:.7rem">
                        <i class="bi bi-box-arrow-up-right"></i>
                    </a>
                </span>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?php else:
        $idx=$entry['idx'];
        $ev=$events[$idx]; $color=$ev['color']; $time=date('H:i',$ev['ts']);
        $extra=$ev['extra']??[];
        $popC='<small class="text-muted">Datenbank: <strong>'.e($dbName).'</strong><br>Tabelle: <strong>'.e($ev['table']).'</strong>';
        foreach ($extra as $ek=>$ev2) {
            if ($ev2===''||$ev2==='—') continue;
            $valHtml = ($ek==='fb_type_id')
                ? '<span style="background:#fee2e2;color:#991b1b;border-radius:3px;padding:0 .3rem;font-weight:700">'.e($ev2).'</span>'
                : '<strong>'.e($ev2).'</strong>';
            $popC .= '<br>'.e($ek).': '.$valHtml;
        }
        $popC.='</small>';
    ?>
    <div class="dd-event" style="--ev-color:<?= $color ?>" data-type="<?= e($ev['type']) ?>"
         data-bs-toggle="popover" data-bs-trigger="click" data-bs-html="true"
         data-bs-content="<?= htmlspecialchars($popC,ENT_QUOTES) ?>"
         data-bs-title="<i class='bi <?= e($ev['icon']) ?>' style='color:<?= $color ?>'></i>&nbsp;<?= e($ev['label']) ?>"
         <?= !empty($ev['link'])?'data-link="'.e($ev['link']).'"':'' ?>>
        <span class="dd-event-time"><?= $time ?></span>
        <span class="dd-event-icon"><i class="bi <?= e($ev['icon']) ?>"></i></span>
        <span class="dd-event-body">
            <div class="dd-event-label"><?= e($ev['label']) ?></div>
            <?php if (!empty($ev['detail'])): ?>
            <div class="dd-event-detail"><?= e(trim($ev['detail'],' ·')) ?></div>
            <?php endif; ?>
            <?php if (!empty($ev['fbType'])): ?>
            <div><span class="dd-frb-type"><?= e($ev['fbType']) ?></span></div>
            <?php endif; ?>
        </span>
        <?php if (!empty($ev['link'])): ?>
        <span class="no-print" style="padding-top:2px">
            <a href="<?= e($ev['link']) ?>" class="btn btn-outline-secondary btn-sm"
               onclick="event.stopPropagation()" style="padding:.15rem .4rem;font-size:.7rem">
                <i class="bi bi-box-arrow-up-right"></i>
            </a>
        </span>
        <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php endforeach; ?>
    </div>
</div>
<?php endforeach; ?>
</div>
<?php endif; ?>

<!-- ── Zeitlose Datensätze ── -->
<?php if (!empty($timeless)): ?>
<div class="card mb-4">
    <div class="card-header d-flex align-items-center gap-2">
        <i class="bi bi-archive-fill text-secondary"></i>
        <span class="fw-bold">Weitere Daten (ohne Zeitstempel)</span>
        <span class="badge bg-secondary ms-auto"><?= array_sum(array_map(fn($t)=>count($t['rows']),$timeless)) ?> Datensätze</span>
    </div>
    <div class="card-body p-0">
        <div class="accordion accordion-flush" id="accTimeless">
        <?php foreach ($timeless as $ti=>$tl):
            $cid='tl_'.$ti; $cols=!empty($tl['rows'])?array_keys($tl['rows'][0]):[];
        ?>
        <div class="accordion-item">
            <h2 class="accordion-header d-flex align-items-center">
                <button class="accordion-button collapsed py-2 flex-grow-1" type="button"
                        data-bs-toggle="collapse" data-bs-target="#<?= $cid ?>">
                    <i class="bi <?= e($tl['icon']) ?> me-2 text-secondary"></i>
                    <span class="fw-semibold"><?= e($tl['label']) ?></span>
                    <span class="badge bg-secondary ms-2"><?= count($tl['rows']) ?></span>
                    <small class="text-muted ms-2 fw-normal">Tabelle: <code><?= e($tl['table']) ?></code></small>
                </button>
                <?php if ($tl['table'] === 'ap' && $apViewLink): ?>
                <a href="<?= e($apViewLink) ?>" class="btn btn-sm btn-outline-success me-2 no-print flex-shrink-0" style="font-size:.72rem"
                   onclick="event.stopPropagation()">
                    <i class="bi bi-people-fill me-1"></i>Aktionspartner öffnen
                </a>
                <?php elseif ($tl['table'] === 'ba' && $baViewLink): ?>
                <a href="<?= e($baViewLink) ?>" class="btn btn-sm btn-outline-info me-2 no-print flex-shrink-0" style="font-size:.72rem"
                   onclick="event.stopPropagation()">
                    <i class="bi bi-person-badge me-1"></i>Beauftragter öffnen
                </a>
                <?php endif; ?>
            </h2>
            <div id="<?= $cid ?>" class="accordion-collapse collapse">
                <div class="accordion-body p-0">
                <div class="table-responsive">
                <table class="table table-sm table-hover mb-0 align-top dd-timeless-table">
                    <thead class="table-light"><tr>
                        <?php foreach ($cols as $col): ?><th class="ps-3"><?= e($col) ?></th><?php endforeach; ?>
                        <th class="pe-3 no-print"><i class="bi bi-database text-muted"></i></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($tl['rows'] as $row): ?><tr>
                        <?php foreach ($cols as $col): ?><td class="ps-3"><?= e((string)($row[$col]??'')) ?></td><?php endforeach; ?>
                        <td class="pe-3 text-muted no-print" style="font-size:.65rem;white-space:nowrap"><?= e($dbName) ?> · <?= e($tl['table']) ?></td>
                    </tr><?php endforeach; ?>
                    </tbody>
                </table>
                </div>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<?php endif; ?>
<?php endif; ?>

<?php ob_start(); ?>
(function () {
    // ── Popovers ───────────────────────────────────────────────
    document.querySelectorAll('[data-bs-toggle="popover"]').forEach(el =>
        new bootstrap.Popover(el, { placement: 'right', container: 'body' })
    );
    document.addEventListener('click', e => {
        if (!e.target.closest('[data-bs-toggle="popover"]') && !e.target.closest('.popover'))
            document.querySelectorAll('[data-bs-toggle="popover"]').forEach(el =>
                bootstrap.Popover.getInstance(el)?.hide()
            );
    });

    // ── Toggle filters ─────────────────────────────────────────
    const filters = document.getElementById('ddFilters');
    if (filters) {
        const typeBtns  = [...filters.querySelectorAll('.btn-filter[data-type]:not([data-type="all"])')];
        const allBtn    = filters.querySelector('.btn-filter[data-type="all"]');
        const offTypes  = new Set(); // types that are currently hidden

        function pillOn(btn, on) {
            const c = (btn.dataset.color || '#6c757d').trim();
            btn.style.background  = on ? c : 'transparent';
            btn.style.color       = on ? '#fff' : c;
            btn.style.borderColor = c;
            btn.style.opacity     = on ? '1' : '0.5';
        }

        // Init: all pills active
        typeBtns.forEach(b => pillOn(b, true));
        if (allBtn) pillOn(allBtn, true);

        function applyFilter() {
            document.querySelectorAll('.dd-event').forEach(ev =>
                ev.classList.toggle('hidden', offTypes.has(ev.dataset.type))
            );
            document.querySelectorAll('.dd-order-group').forEach(grp =>
                grp.classList.toggle('hidden', offTypes.has('order'))
            );
            document.querySelectorAll('.dd-day-group').forEach(g => {
                const vis = g.querySelectorAll('.dd-event:not(.hidden)').length
                          + g.querySelectorAll('.dd-order-group:not(.hidden)').length;
                g.style.display = vis ? '' : 'none';
            });
            if (allBtn) pillOn(allBtn, offTypes.size === 0);
        }

        filters.addEventListener('click', e => {
            const btn = e.target.closest('.btn-filter');
            if (!btn) return;
            const type = btn.dataset.type;
            if (type === 'all') {
                offTypes.clear();
                typeBtns.forEach(b => pillOn(b, true));
            } else {
                offTypes.has(type) ? offTypes.delete(type) : offTypes.add(type);
                pillOn(btn, !offTypes.has(type));
            }
            applyFilter();
        });
    }

    // ── Sort toggle ────────────────────────────────────────────
    const sortBtn = document.getElementById('btnSortToggle');
    let sortDesc = true;
    if (sortBtn) {
        sortBtn.addEventListener('click', () => {
            sortDesc = !sortDesc;
            sortBtn.innerHTML = sortDesc
                ? '<i class="bi bi-sort-down me-1"></i>Neueste zuerst'
                : '<i class="bi bi-sort-up me-1"></i>Älteste zuerst';
            const wrap = document.getElementById('ddTimelineWrap');
            if (wrap) [...wrap.querySelectorAll('.dd-day-group')].reverse().forEach(g => wrap.appendChild(g));
        });
    }

    // ── AI Analyse ─────────────────────────────────────────────
    const btnAnalyse = document.getElementById('btnAnalyse');
    if (btnAnalyse) {
        function applyScore(text) {
            const scoreBadge = document.getElementById('ddScoreBadge');
            const scoreValue = document.getElementById('ddScoreValue');
            if (!scoreBadge || !scoreValue) return;
            const m = text.match(/POTENTIAL-SCORE:\s*(\d+)\s*\/\s*100/i);
            if (!m) { scoreBadge.classList.add('d-none'); return; }
            const s = parseInt(m[1], 10);
            scoreValue.textContent = s + '/100';
            let bg, fg, icon;
            if (s >= 70)      { bg='#d4edda'; fg='#155724'; icon='bi-star-fill'; }
            else if (s >= 40) { bg='#fff3cd'; fg='#856404'; icon='bi-star-half'; }
            else              { bg='#f8d7da'; fg='#721c24'; icon='bi-star';      }
            scoreBadge.style.background = bg;
            scoreBadge.style.color      = fg;
            scoreBadge.querySelector('i').className = 'bi ' + icon;
            scoreBadge.classList.remove('d-none');
        }

        // Init: score aus vorhandenem Text lesen
        const existingText = document.getElementById('ddAnalysisText');
        if (existingText && existingText.textContent.trim()) applyScore(existingText.textContent);

        btnAnalyse.addEventListener('click', async () => {
            const email   = btnAnalyse.dataset.email;
            const csrf    = btnAnalyse.dataset.csrf;
            const section = document.getElementById('ddAnalysisSection');
            const textEl  = document.getElementById('ddAnalysisText');
            const dateEl  = document.getElementById('ddAnalysisDate');
            const modelEl = document.getElementById('ddAnalysisModel');
            const spinner = document.getElementById('ddAnalysisSpinner');
            const errorEl = document.getElementById('ddAnalysisError');

            section.classList.remove('d-none');
            textEl.textContent = '';
            errorEl.classList.add('d-none');
            spinner.classList.remove('d-none');
            btnAnalyse.disabled = true;

            try {
                const fd = new FormData();
                fd.append('csrf_token', csrf);
                fd.append('email', email);
                const res = await fetch('history.php?action=analyse', { method: 'POST', body: fd });
                const raw = await res.text();
                spinner.classList.add('d-none');
                let data;
                try { data = JSON.parse(raw); }
                catch(e) {
                    errorEl.textContent = 'Ungültige Antwort: ' + raw.substring(0, 300);
                    errorEl.classList.remove('d-none');
                    return;
                }
                if (data.error) {
                    errorEl.textContent = 'Fehler: ' + data.error;
                    errorEl.classList.remove('d-none');
                } else {
                    textEl.textContent  = data.analysis;
                    dateEl.textContent  = data.created_at;
                    modelEl.textContent = ' · ' + (data.model || '');
                    applyScore(data.analysis);
                    btnAnalyse.innerHTML = '<i class="bi bi-arrow-clockwise me-1"></i>Re-Analysiere Person';
                    btnAnalyse.classList.replace('btn-outline-success', 'btn-outline-secondary');
                }
            } catch (err) {
                spinner.classList.add('d-none');
                errorEl.textContent = 'Netzwerkfehler: ' + err.message;
                errorEl.classList.remove('d-none');
            } finally {
                btnAnalyse.disabled = false;
            }
        });
    }
})();
<?php $ddJs = ob_get_clean(); layoutEnd($ddJs); ?>
