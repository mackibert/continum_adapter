<?php
declare(strict_types=1);

function baDocGraph(array $report): string
{
    $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $nodes = [
        'ba' => [24, 82, 'Beauftragter', 'ba.memberid', 'direct'],
        'user' => [312, 82, 'Mitglied', 'user.id / uid', 'direct'],
        'ap' => [600, 82, 'Aktionspartner', 'memberid / kdnr', 'direct'],
        'baaddress' => [888, 82, 'Checkout-Adressen', 'memberid / ba_memberid', 'candidate'],
        'baorder' => [24, 246, 'Eigene Bestellungen', 'baorder.kdnr', 'direct'],
        'bamaterial' => [312, 246, 'Eigenes Material', 'bamaterial.kdnr', 'direct'],
        'baaction' => [600, 246, 'Eigene Aktionen', 'baaction.memberid', 'direct'],
        'event' => [888, 246, 'Veranstaltungen', 'event.memberid', 'direct'],
        'landkreise' => [312, 466, 'Kreiszuordnung', 'B_NR / BLKR', 'regional'],
        'lksk' => [24, 642, 'LK/SK-Abgleich', 'b_nr / memberid', 'candidate'],
        'regional_ap' => [600, 466, 'Regionale Aktionspartner', 'ap.blkr / memberid', 'regional'],
        'regional_baorder' => [24, 818, 'AP-Bestellungen', 'baorder.kdnr', 'regional'],
        'regional_bamaterial' => [408, 818, 'AP-Material', 'bamaterial.kdnr', 'regional'],
        'regional_baaction' => [792, 818, 'AP-Aktionen', 'baaction.memberid', 'regional'],
    ];
    $svg = '<svg class="ba-doc-graph" viewBox="0 0 1176 942" xmlns="http://www.w3.org/2000/svg" role="img" aria-labelledby="ba-graph-title ba-graph-desc">'
        . '<title id="ba-graph-title">Datenbeziehungen zur Mitgliedsnummer ' . $escape($report['member_number']) . '</title>'
        . '<desc id="ba-graph-desc">Oben direkte Nummernabgleiche, unten regionale Zustaendigkeit ueber ba.baid, landkreise.B_NR, BLKR und ap.blkr. Gestrichelte Linien markieren alternative Nummernabgleiche. Jeder Datenknoten verlinkt auf seine Datensaetze.</desc>'
        . '<defs><marker id="ba-arrow-direct" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="6" markerHeight="6" orient="auto"><path d="M0 0 L10 5 L0 10 Z" fill="#27735d"/></marker>'
        . '<marker id="ba-arrow-regional" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="6" markerHeight="6" orient="auto"><path d="M0 0 L10 5 L0 10 Z" fill="#a44343"/></marker></defs>'
        . '<rect width="1176" height="394" fill="#f4f8f6"/><rect y="410" width="1176" height="532" fill="#faf5f5"/>'
        . '<text x="24" y="32" font-size="17" font-weight="600" fill="#235b4c">Direkter Nummernabgleich: ' . $escape($report['member_number']) . '</text>'
        . '<text x="24" y="62" font-size="13" fill="#52645c">Gemeinsamer Suchwert, kein automatisch erzwungener Fremdschluessel</text>'
        . '<path d="M156 178 V198 H1020 V178 M444 178 V198 M732 178 V198" fill="none" stroke="#27735d" stroke-width="2"/>'
        . '<path d="M156 198 V246 M444 198 V246 M732 198 V246 M1020 198 V246" fill="none" stroke="#27735d" stroke-width="2" marker-end="url(#ba-arrow-direct)"/>'
        . '<text x="24" y="436" font-size="17" font-weight="600" fill="#843b3b">Regionale Zustaendigkeit: Daten der Aktionspartner im Gebiet</text>'
        . '<rect x="24" y="466" width="264" height="96" rx="6" fill="#fff" stroke="#c8a8a8"/>'
        . '<text x="40" y="490" font-size="15" font-weight="600" fill="#333">BAID des Beauftragten</text>'
        . '<text x="40" y="516" font-size="13" fill="#555">ba.baid</text>'
        . '<text x="40" y="542" font-size="13" fill="#555">' . count($report['baids']) . ' Kennungen gefunden</text>'
        . '<path d="M288 514 H312 M576 514 H600" fill="none" stroke="#a44343" stroke-width="2" marker-end="url(#ba-arrow-regional)"/>'
        . '<text x="312" y="452" font-size="12" fill="#843b3b">baid = B_NR</text><text x="600" y="452" font-size="12" fill="#843b3b">BLKR = ap.blkr</text>'
        . '<path d="M156 562 V642" fill="none" stroke="#a44343" stroke-width="2" stroke-dasharray="6 5" marker-end="url(#ba-arrow-regional)"/>'
        . '<text x="172" y="604" font-size="12" fill="#843b3b">BAID oder Mitgliedsnummer</text>'
        . '<path d="M732 562 V780 H156 V818 M732 780 H540 V818 M732 780 H924 V818" fill="none" stroke="#a44343" stroke-width="2" marker-end="url(#ba-arrow-regional)"/>'
        . '<text x="760" y="730" font-size="13" fill="#843b3b">AP-Mitgliedsnummer = kdnr / memberid</text>';
    foreach ($nodes as $key => [$x, $y, $label, $field, $kind]) {
        $section = $report['sections'][$key] ?? ['status' => 'unavailable', 'total' => 0, 'truncated' => false, 'relation' => 'Quelle nicht verfuegbar.'];
        $available = $section['status'] === 'ok';
        $color = $kind === 'direct' ? '#27735d' : ($kind === 'regional' ? '#a44343' : '#82662d');
        $status = $available ? $section['total'] . ' Treffer' . ($section['truncated'] ? ' (begrenzt)' : '')
            : ($section['status'] === 'not_linked' ? 'Kein Suchschluessel' : 'Nicht verfuegbar');
        $svg .= '<a href="#ba-doc-' . $key . '" aria-label="' . $escape($label . ': ' . $status) . '"><title>' . $escape($section['relation']) . '</title>'
            . '<rect x="' . $x . '" y="' . $y . '" width="264" height="96" rx="6" fill="#fff" stroke="' . $color . '" stroke-width="1.5"'
            . (!$available || $kind === 'candidate' ? ' stroke-dasharray="5 4"' : '') . '/>'
            . '<text x="' . ($x + 16) . '" y="' . ($y + 24) . '" font-size="15" font-weight="600" fill="#333">' . $escape($label) . '</text>'
            . '<text x="' . ($x + 16) . '" y="' . ($y + 50) . '" font-size="13" fill="#555">' . $escape($field) . '</text>'
            . '<text x="' . ($x + 16) . '" y="' . ($y + 76) . '" font-size="13" font-weight="600" fill="' . $color . '">' . $escape($status) . '</text></a>';
    }
    return $svg . '</svg>';
}