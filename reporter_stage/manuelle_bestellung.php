<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/order_number_allocator.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/lib/address_directory.php';
require_once __DIR__ . '/bc_member_lookup.php';
requireLogin();
$manualOrderAdmin = defined('MANUAL_ORDER_ADMIN') && MANUAL_ORDER_ADMIN;
if ($manualOrderAdmin && !isAdmin()) {
    http_response_code(403);
    if (isset($_GET['action'])) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Kein Zugriff. Diese Bestelleingabe ist nur für Admins verfügbar.']);
        exit;
    }
    exit('Kein Zugriff. Diese Bestelleingabe ist nur für Admins verfügbar.');
}
$manualOrderEndpoint = $manualOrderAdmin ? 'manuelle_bestellung_admin.php' : 'manuelle_bestellung.php';
$manualOrderTitle = $manualOrderAdmin ? 'Manuelle Bestellung (Admin)' : 'Manuelle Bestellung';
if (($_GET['action'] ?? '') === 'validate_address_intern') {
    http_response_code(410);
    header('Content-Type: application/json; charset=utf-8');
    echo addrJsonEncode(['ok'=>false,'error'=>'Die separate interne Adressprüfung wurde entfernt. Bitte die Adressdatenbank-Prüfung verwenden.']);
    exit;
}
if ($manualOrderAdmin && in_array($_GET['action'] ?? '', ['download_template', 'import_csv_rows'], true)) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'Diese Admin-Eingabe unterstützt nur einzelne Bestellungen mit verpflichtender Identifikation.']);
    exit;
}
// Zugang: Admins, Inhaber des Moduls "bestellungen" und die Sonderrolle "besteller".
// Besteller werden bewusst OHNE Module gespeichert (ihre einzige Seite ist diese hier),
// daher muss die Rolle hier explizit erlaubt sein — sonst Redirect-Schleife beim Login.
if (!isAdmin() && !isBesteller() && !hasModule('bestellungen')) {
    setFlash('danger', 'Kein Zugriff.');
    header('Location: index.php?action=home');
    exit;
}

function manualOrderEnsureFavoritesColumn(PDO $db): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;

    try {
        $col = $db->query("SHOW COLUMNS FROM backend_user LIKE 'manual_order_favorites'")->fetch();
        if (!$col) {
            $db->exec("ALTER TABLE backend_user ADD COLUMN manual_order_favorites TEXT NULL AFTER show_all_attributes");
        }
    } catch (Throwable) {
        // Spalte kann in einigen Umgebungen bereits existieren oder nicht migrierbar sein.
    }
}

function manualOrderCurrentUserId(PDO $db): int {
    $adminId = (int)($_SESSION['admin_id'] ?? 0);
    if ($adminId > 0) return $adminId;

    $username = trim((string)($_SESSION['admin_user'] ?? ''));
    if ($username === '') return 0;

    try {
        $st = $db->prepare("SELECT id FROM backend_user WHERE username = :u LIMIT 1");
        $st->execute([':u' => $username]);
        return (int)($st->fetchColumn() ?: 0);
    } catch (Throwable) {
        return 0;
    }
}

// ── AJAX: Favoriten laden/speichern (pro Backend-Benutzer) ───────────────────
if (($_GET['action'] ?? '') === 'get_favorites') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $db = getDb();
        manualOrderEnsureFavoritesColumn($db);
        $uid = manualOrderCurrentUserId($db);
        if ($uid <= 0) {
            echo json_encode(['ok' => true, 'favorites' => []]);
            exit;
        }

        $st = $db->prepare("SELECT manual_order_favorites FROM backend_user WHERE id = :id LIMIT 1");
        $st->execute([':id' => $uid]);
        $raw = (string)($st->fetchColumn() ?: '[]');
        $arr = json_decode($raw, true);
        if (!is_array($arr)) $arr = [];

        $favorites = [];
        foreach ($arr as $k) {
            $key = trim((string)$k);
            if ($key !== '' && preg_match('/^\d+$/', $key)) {
                $favorites[] = $key;
            }
        }
        echo json_encode(['ok' => true, 'favorites' => array_values(array_unique($favorites))]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage(), 'favorites' => []]);
    }
    exit;
}

if (($_GET['action'] ?? '') === 'save_favorites' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    if (!verifyCsrf()) {
        echo json_encode(['ok' => false, 'error' => 'Ungültiges CSRF-Token.']);
        exit;
    }

    try {
        $db = getDb();
        manualOrderEnsureFavoritesColumn($db);
        $uid = manualOrderCurrentUserId($db);
        if ($uid <= 0) {
            echo json_encode(['ok' => false, 'error' => 'Benutzer nicht gefunden.']);
            exit;
        }

        $arr = json_decode((string)($_POST['favorites'] ?? '[]'), true);
        if (!is_array($arr)) $arr = [];

        $favorites = [];
        foreach ($arr as $k) {
            $key = trim((string)$k);
            if ($key !== '' && preg_match('/^\d+$/', $key)) {
                $favorites[] = $key;
            }
            if (count($favorites) >= 500) break;
        }
        $favorites = array_values(array_unique($favorites));

        $st = $db->prepare("UPDATE backend_user SET manual_order_favorites = :f WHERE id = :id");
        $st->execute([':f' => json_encode($favorites), ':id' => $uid]);

        echo json_encode(['ok' => true, 'saved' => count($favorites)]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// ── AJAX: Mitglied per MNR nachschlagen ───────────────────────────────────────
if (($_GET['action'] ?? '') === 'lookup_member') {
    header('Content-Type: application/json; charset=utf-8');
    $mnr = trim($_GET['mnr'] ?? '');
    if ($mnr === '') { echo json_encode(['ok' => false, 'msg' => 'Keine MNR angegeben']); exit; }

    // BC ist die MASTER-Quelle für Contacts: MNR = BC-Contact-Nummer ('no'). So sind
    // ALLE in BC vorhandenen Contacts im Formular verfügbar — auch solche, die (noch)
    // nicht in der lokalen user-Tabelle liegen. Lokale DB nur als Fallback, falls BC
    // den Kontakt nicht kennt oder nicht erreichbar ist.
    $bc = bcmlLookup(null, $mnr);

    if (!empty($bc['found']) && is_array($bc['contact'] ?? null)) {
        $c = $bc['contact'];
        $m = bcMapContactToUser($c);   // Name-Split, Anrede (gogGender), Land, PLZ, Ort
        $street = trim((string)($c['address'] ?? ''));
        if ($street === '') $street = trim((string)($c['address2'] ?? ''));
        $user = [
            'id'         => (string)($m['id'] ?? $mnr),
            'firstname'  => (string)($m['firstname'] ?? ''),
            'lastname'   => (string)($m['lastname'] ?? ''),
            'salutation' => (string)($m['salutation'] ?? ''),
            'title'      => '',
            'street'     => $street,
            'streetno'   => '',
            'zipcode'    => (string)($m['zipcode'] ?? ''),
            'city'       => (string)($m['city'] ?? ''),
            'country'    => (string)($m['country'] ?? 'DE'),
            'email'      => (string)($m['email'] ?? ''),
        ];
        echo json_encode(['ok' => true, 'user' => $user, 'source' => 'bc', 'bc' => $bc]);
        exit;
    }

    // BC kein Treffer / nicht erreichbar → lokaler Fallback.
    try {
        $st = getDb()->prepare(
            "SELECT id, firstname, lastname, salutation, title,
                    street, streetno, zipcode, city, country, email
             FROM user WHERE id = ? LIMIT 1"
        );
        $st->execute([$mnr]);
        $row = $st->fetch();
        if ($row) {
            echo json_encode(['ok' => true, 'user' => $row, 'source' => 'local', 'bc' => $bc]);
            exit;
        }
        echo json_encode(['ok' => false, 'msg' => "Kontakt \u{201E}{$mnr}\u{201C} nicht gefunden", 'bc' => $bc]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'msg' => $e->getMessage(), 'bc' => $bc]);
    }
    exit;
}

// ── AJAX: Bestellung in z2 schreiben ─────────────────────────────────────────
if (($_GET['action'] ?? '') === 'validate_address' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    if (!verifyCsrf()) {
        echo addrJsonEncode(['ok' => false, 'error' => 'Ungueltiges CSRF-Token.']);
        exit;
    }
    try {
        $in = [
            'address'    => trim((string)($_POST['address'] ?? '')),
            'address2'   => trim((string)($_POST['address2'] ?? '')),
            'postCode'   => trim((string)($_POST['postCode'] ?? '')),
            'city'       => trim((string)($_POST['city'] ?? '')),
            'regionCode' => trim((string)($_POST['regionCode'] ?? 'DE')),
            'houseNumber' => trim((string)($_POST['houseNumber'] ?? '')),
            '_member_id' => trim((string)($_POST['member_id'] ?? '')),
        ];

        if ($in['address'] === '' && $in['postCode'] === '' && $in['city'] === '') {
            throw new RuntimeException('Keine Adressdaten fuer die Pruefung vorhanden.');
        }

        if (($_POST['format'] ?? '') === 'inline') {
            echo addrJsonEncode(addrDirectoryValidateIntern(getDb(), $in));
        } else {
            echo addrJsonEncode(addrDirectoryValidate(getDb(), $in));
        }
    } catch (Throwable $e) {
        echo addrJsonEncode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

if (($_GET['action'] ?? '') === 'address_lookup') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $db = getDb();
        $q = trim((string)($_GET['q'] ?? ''));
        $country = trim((string)($_GET['country'] ?? 'DE'));
        $context = ['_member_id' => trim((string)($_GET['member_id'] ?? ''))];
        $payload = match ($_GET['mode'] ?? '') {
            'city' => ['cities'=>addrDirectoryCities($db, $q, $country, $context)],
            'streets' => ['streets'=>addrDirectoryStreets($db, $q, trim((string)($_GET['city'] ?? '')), $country, $context)],
            'plz' => ['plz'=>addrDirectoryPostalCodes($db, $q, $country, $context)],
            default => throw new RuntimeException('Unbekannter Adress-Lookup.'),
        };
        echo addrJsonEncode(['ok'=>true] + $payload);
    } catch (Throwable $e) {
        echo addrJsonEncode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

if (($_GET['action'] ?? '') === 'submit_order' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    if (!verifyCsrf()) { echo json_encode(['ok' => false, 'error' => 'Ungültiges CSRF-Token.']); exit; }
    try {
        if (isset($_POST['identifikation']) && !is_string($_POST['identifikation'])) {
            throw new RuntimeException('Ungültige Identifikation.');
        }
        $requestedIdent = $manualOrderAdmin ? trim($_POST['identifikation'] ?? '') : null;
        if (!$manualOrderAdmin && trim($_POST['identifikation'] ?? '') !== '') {
            throw new RuntimeException('Eigene Identifikationen sind nur in der separaten Admin-Bestelleingabe erlaubt.');
        }
        if ($manualOrderAdmin) OrderNumberAllocator::validateManualIdentifier($requestedIdent);
        $cart = json_decode($_POST['cart'] ?? '[]', true);
        if (!is_array($cart) || !$cart) throw new RuntimeException('Warenkorb ist leer.');
        foreach ($cart as $entry) if (!is_array($entry)) throw new RuntimeException('Ungültige Warenkorbposition.');

        $db  = getDb();
        $zm  = strtoupper(trim($_POST['zahlungsmethode'] ?? 'VORKASSE'));
        if ($zm === 'LAST') $zm = 'LASTDEB';
        if (!$manualOrderAdmin && $zm === 'KOSTENFREI') throw new RuntimeException('Die Zahlungsart kostenfrei wird nicht mehr unterstützt.');
        if (!in_array($zm, ['VORKASSE', 'LASTDEB', 'KOSTENFREI'], true)) $zm = 'VORKASSE';
        if (!$manualOrderAdmin && !array_filter($cart, static fn(array $entry): bool => (float)($entry['price'] ?? 0) > 0)) $zm = '';

        if ($zm === 'KOSTENFREI') $zm = 'kostenfrei';
        $isDebit = $zm === 'LASTDEB';
        $requestToken=(string)($_POST['order_request_key']??'');
        if (!preg_match('/^[a-f0-9]{32}$/D',$requestToken)) throw new RuntimeException('Auftragsschlüssel fehlt. Bitte Seite aktualisieren.');
        $actor=(string)($_SESSION['admin_user']??'admin');
        $requestKey=hash('sha256',$actor.($manualOrderAdmin?':admin-ident:':':').$requestToken);
        $allocator=new OrderNumberAllocator($db);

        $sql = "INSERT INTO z2
                    (timestamp, identifikation, medium, mediumcodierung,
                     anrede, titel, vorname, nachname, adresszusatz,
                     strasse, plz, ort, land,
                     street_alt, plz_alt, ort_alt, land_alt,
                     email, zahlungsmethode, konto, kontoinhaber, bank, blz,
                     mnr, betrag, anzahlprivate, firmaprivat,
                     weitere_bestellungen, bearbeitet, institution)
                VALUES
                    (NOW(), ?, ?, ?,
                     ?, ?, ?, ?, ?,
                     ?, ?, ?, ?,
                     '', '', '', '',
                     ?, ?, ?, ?, ?, ?,
                     ?, ?, ?, '',
                     '', '', '')";
        $stmt = $db->prepare($sql);

        $p = [
            'anrede'       => trim($_POST['anrede']       ?? ''),
            'titel'        => trim($_POST['titel']        ?? ''),
            'vorname'      => trim($_POST['vorname']      ?? ''),
            'nachname'     => trim($_POST['nachname']     ?? ''),
            'adresszusatz' => trim($_POST['adresszusatz'] ?? ''),
            'strasse'      => trim($_POST['strasse']      ?? ''),
            'plz'          => trim($_POST['plz']          ?? ''),
            'ort'          => trim($_POST['ort']          ?? ''),
            'land'         => trim($_POST['land']         ?? 'DE') ?: 'DE',
            'email'        => trim($_POST['email']        ?? ''),
            'iban'         => $isDebit ? trim($_POST['iban']         ?? '') : '',
            'ki'           => $isDebit ? trim($_POST['kontoinhaber'] ?? '') : '',
            'bank'         => $isDebit ? trim($_POST['bank']         ?? '') : '',
            'bic'          => $isDebit ? trim($_POST['bic']          ?? '') : '',
            'mnr'          => trim($_POST['mnr'] ?? ''),
        ];

        $sendConfirmation=$manualOrderAdmin && !empty($_POST['send_confirmation']);
        $hashData=[$p,$zm,$cart,$sendConfirmation];
        if ($manualOrderAdmin) $hashData[]=$requestedIdent;
        $hash=hash('sha256',json_encode($hashData,JSON_THROW_ON_ERROR));
        $reservation=$allocator->reserveManual($requestKey,$hash,$actor,$requestedIdent);
        $ident=$reservation['identifikation'];
        $saved=$allocator->materialize($requestKey,function(string $ident) use ($stmt,$cart,$p,$zm): int {
            $inserted = 0;
            foreach ($cart as $entry) {
                $qty    = max(1, (int)($entry['qty']   ?? 1));
                $price  = (float)($entry['price'] ?? 0);
                $stmt->execute([
                    $ident,
                    trim($entry['name']    ?? ''),
                    trim($entry['item_id'] ?? ''),
                    $p['anrede'], $p['titel'], $p['vorname'], $p['nachname'], $p['adresszusatz'],
                    $p['strasse'], $p['plz'], $p['ort'], $p['land'],
                    $p['email'], $zm, $p['iban'], $p['ki'], $p['bank'], $p['bic'],
                    $p['mnr'],
                    round($price * $qty, 2),
                    $qty,
                ]);
                $inserted++;
            }

            return $inserted;
        });
        $inserted=$saved['inserted'];

        $mailStatus = [
            'requested' => $sendConfirmation,
            'sent' => false,
            'error' => null,
            'recipient' => $p['email'],
        ];

        if ($mailStatus['requested'] && !$saved['replayed']) {
            if ($p['email'] === '' || !filter_var($p['email'], FILTER_VALIDATE_EMAIL)) {
                $mailStatus['error'] = 'Bestellbestaetigung angefordert, aber keine gueltige E-Mail-Adresse vorhanden.';
            } else {
                try {
                    $fullName = trim(($p['vorname'] !== '' ? $p['vorname'] . ' ' : '') . $p['nachname']);
                    if ($fullName === '') {
                        $fullName = $p['email'];
                    }

                    $lineItems = [];
                    $sum = 0.0;
                    foreach ($cart as $entry) {
                        $qty = max(1, (int)($entry['qty'] ?? 1));
                        $name = trim((string)($entry['name'] ?? 'Artikel'));
                        $itemId = trim((string)($entry['item_id'] ?? ''));
                        $unit = (float)($entry['price'] ?? 0);
                        $line = round($unit * $qty, 2);
                        $sum += $line;
                        $lineItems[] = [
                            'name' => $name,
                            'item_id' => $itemId,
                            'qty' => $qty,
                            'line' => $line,
                        ];
                    }

                    $nameParts = array_filter([
                        trim((string)$p['anrede']),
                        trim((string)$p['titel']),
                        trim((string)$p['vorname']),
                        trim((string)$p['nachname']),
                    ], static fn($v) => $v !== '');
                    $nameLine = implode(' ', $nameParts);
                    if ($nameLine === '') {
                        $nameLine = $fullName;
                    }

                    $addrParts = [];
                    if ($nameLine !== '') $addrParts[] = e($nameLine);
                    if (trim((string)$p['strasse']) !== '') $addrParts[] = e(trim((string)$p['strasse']));
                    $cityLine = trim((string)$p['plz'] . ' ' . (string)$p['ort']);
                    if ($cityLine !== '') $addrParts[] = e($cityLine);
                    if (trim((string)$p['land']) !== '') $addrParts[] = e(trim((string)$p['land']));
                    if (trim((string)$p['email']) !== '') $addrParts[] = e(trim((string)$p['email']));
                    $userBlock = implode('<br />', $addrParts);

                    $subject = 'Bestellbestaetigung ' . $ident;
                    $html = buildOrderConfirmationHtml($fullName, $ident, $lineItems, $sum, [
                        'salutation' => $nameLine,
                        'title' => 'Lieferadresse',
                        'user' => $userBlock,
                        'payment_method' => $zm,
                        ...($zm === 'kostenfrei' ? ['vorkasse' => 'Zahlungsart: kostenfrei<br />', 'lastschrift' => ''] : []),
                    ]);

                    $mailer = new SmtpMailer();
                    $source = 'manuelle_bestellung | ' . ($_SESSION['admin_user'] ?? 'admin');
                    $mailOk = $mailer->sendAndLog($db, $p['email'], $subject, $html, $source);
                    $mailStatus['sent'] = $mailOk;
                    if (!$mailOk) {
                        $errs = $mailer->getErrors();
                        $mailStatus['error'] = !empty($errs) ? implode('; ', $errs) : 'SMTP-Versand fehlgeschlagen.';
                    }
                } catch (Throwable $mailEx) {
                    $mailStatus['error'] = $mailEx->getMessage();
                }
            }
        }

        echo json_encode([
            'ok' => true,
            'inserted' => $inserted,
            'identifikation' => $ident,
            'mail' => $mailStatus,
            'replayed' => $saved['replayed'],
        ]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// ── CSV-Vorlage herunterladen ─────────────────────────────────────────────────
if (($_GET['action'] ?? '') === 'download_template') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="bestellung_vorlage.csv"');
    echo "\xEF\xBB\xBF"; // BOM für Excel
    echo "mnr,anrede,titel,vorname,nachname,strasse,plz,ort,land,email,zahlungsmethode,iban,bic,kontoinhaber,bank,artikel_id,menge\r\n";
    echo "1234567,Herr,,Max,Mustermann,\"Musterstraße 1\",12345,Musterstadt,DE,max@example.de,VORKASSE,,,,,ABC123,2\r\n";
    echo ",Frau,Dr.,Maria,Muster,\"Hauptstr. 5\",54321,Beispielort,DE,maria@example.de,LASTDEB,DE89370400440532013000,COBADEFFXXX,Maria Muster,Commerzbank,DEF456,1\r\n";
    exit;
}

// ── CSV-Zeilen in z2 importieren ──────────────────────────────────────────────
if (($_GET['action'] ?? '') === 'import_csv_rows' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    if (!verifyCsrf()) { echo json_encode(['ok' => false, 'error' => 'Ungültiges CSRF-Token.']); exit; }
    try {
        $rows = json_decode($_POST['rows'] ?? '[]', true);
        if (empty($rows)) throw new RuntimeException('Keine Zeilen zum Importieren.');
        foreach ($rows as $row) {
            if (strtoupper(trim($row['zahlungsmethode'] ?? 'VORKASSE')) === 'KOSTENFREI') {
                throw new RuntimeException('Die Zahlungsart kostenfrei wird nicht mehr unterstützt.');
            }
        }

        $db  = getDb();
        $sql = "INSERT INTO z2
                    (timestamp, identifikation, medium, mediumcodierung,
                     anrede, titel, vorname, nachname, adresszusatz,
                     strasse, plz, ort, land,
                     street_alt, plz_alt, ort_alt, land_alt,
                     email, zahlungsmethode, konto, kontoinhaber, bank, blz,
                     mnr, betrag, anzahlprivate, firmaprivat,
                     weitere_bestellungen, bearbeitet, institution)
                VALUES
                    (NOW(), ?, ?, ?,
                     ?, ?, ?, ?, '',
                     ?, ?, ?, ?,
                     '', '', '', '',
                     ?, ?, ?, ?, ?, ?,
                     ?, ?, ?, '',
                     '', '', '')";
        $stmt    = $db->prepare($sql);
        $prefix  = 'CSV-' . date('Ymd-His');
        $counter = 0;
        $errors  = [];

        foreach ($rows as $i => $row) {
            $zm = strtoupper(trim($row['zahlungsmethode'] ?? 'VORKASSE'));
            if ($zm === 'LAST') $zm = 'LASTDEB';
            if (!in_array($zm, ['VORKASSE', 'LASTDEB'], true)) $zm = 'VORKASSE';
            if ((float)($row['price'] ?? 0) <= 0) $zm = '';
            $isDebit = $zm === 'LASTDEB';
            $ident   = $prefix . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
            $qty     = max(1, (int)($row['menge'] ?? 1));
            $price   = (float)($row['price'] ?? 0);
            try {
                $stmt->execute([
                    $ident,
                    $row['item_name'] ?? '',
                    $row['artikel_id'] ?? '',
                    $row['anrede']    ?? '',
                    $row['titel']     ?? '',
                    $row['vorname']   ?? '',
                    $row['nachname']  ?? '',
                    $row['strasse']   ?? '',
                    $row['plz']       ?? '',
                    $row['ort']       ?? '',
                    $row['land']      ?? 'DE',
                    $row['email']     ?? '',
                    $zm,
                    $isDebit ? ($row['iban']         ?? '') : '',
                    $isDebit ? ($row['kontoinhaber'] ?? '') : '',
                    $isDebit ? ($row['bank']         ?? '') : '',
                    $isDebit ? ($row['bic']          ?? '') : '',
                    $row['mnr'] ?? '',
                    round($price * $qty, 2),
                    $qty,
                ]);
                $counter++;
            } catch (Throwable $e) {
                $errors[] = 'Zeile ' . ($i + 2) . ': ' . $e->getMessage();
            }
        }
        echo json_encode(['ok' => true, 'inserted' => $counter, 'errors' => $errors]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

require_once __DIR__ . '/layout.php';

// Artikel laden
$itemsByCategory = [];
$itemsError = null;
try {
    $rows = getDb()->query(
        "SELECT uid, name, item_id, id AS item_code, category,
                description, price, stand, imagename, is_bestellbar
         FROM item
         ORDER BY category, sorting, name"
    )->fetchAll();
    $cartSeq = 1;
    foreach ($rows as $r) {
        $r['cart_key'] = (string)$cartSeq;
        $cartSeq++;
        $cat = trim($r['category'] ?: 'Sonstige');
        $itemsByCategory[$cat][] = $r;
    }
} catch (Throwable $e) {
    $itemsError = $e->getMessage();
}

$itemsFlat = array_merge(...(array_values($itemsByCategory) ?: [[]]));
$itemsJson = json_encode($itemsFlat, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);

layoutStart($manualOrderTitle, $manualOrderAdmin ? 'manuelle_bestellung_admin' : 'manuelle_bestellung', 'bestellungen');
?>
<style>
.mb-page { display:grid; grid-template-rows:auto 1fr; gap:1.25rem; }
.mb-split { display:grid; grid-template-columns:1fr 340px; gap:1.25rem; align-items:start; }
@media(max-width:900px){ .mb-split{ grid-template-columns:1fr; } }

.mb-section { background:#fff; border:1px solid #dee2e6; border-radius:10px; padding:1.25rem 1.5rem; }
.mb-section-title { font-size:.72rem; font-weight:700; text-transform:uppercase;
    letter-spacing:.06em; color:#6c757d; margin-bottom:1rem;
    display:flex; align-items:center; gap:.5rem; }
.mb-section-title::after { content:''; flex:1; height:1px; background:#dee2e6; }

/* Item-Katalog */
.item-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(200px,1fr)); gap:.6rem; }
.item-card { border:1px solid #e9ecef; border-radius:8px; padding:.65rem .75rem;
    display:flex; flex-direction:column; gap:.35rem; transition:border-color .15s; position:relative; }
.item-card:hover { border-color:#adb5bd; }
.item-card.is-favorite { border-color:#f1c40f; box-shadow:0 0 0 1px rgba(241,196,15,.25) inset; }
.item-card .ic-name { font-size:.82rem; font-weight:600; line-height:1.3; }
.item-card .ic-desc { font-size:.72rem; color:#6c757d; line-height:1.3; flex:1; }
.item-card .ic-meta { display:flex; align-items:center; justify-content:space-between;
    margin-top:.2rem; gap:.4rem; }
.item-card .ic-price { font-size:.75rem; color:#495057; }
.item-card .ic-add { display:flex; align-items:center; gap:.25rem; }
.ic-fav-btn {
    position:absolute; top:6px; right:6px; width:24px; height:24px;
    border:1px solid #dee2e6; border-radius:999px; background:#fff; color:#adb5bd;
    font-size:.9rem; line-height:1; padding:0; cursor:pointer;
}
.ic-fav-btn:hover { border-color:#f1c40f; color:#f1c40f; }
.ic-fav-btn.is-active { border-color:#f1c40f; color:#f1c40f; }
.ic-qty { width:48px; padding:2px 6px; border:1px solid #ced4da; border-radius:5px;
    font-size:.8rem; text-align:center; }
.ic-btn { padding:3px 9px; font-size:.75rem; white-space:nowrap; }

.cat-label { font-size:.7rem; font-weight:700; text-transform:uppercase;
    letter-spacing:.05em; color:#6c757d; margin:.9rem 0 .45rem;
    display:flex; align-items:center; gap:.5rem; }
.cat-label::after { content:''; flex:1; height:1px; background:#e9ecef; }

/* Warenkorb */
.cart-wrap { position:sticky; top:80px; }
.cart-items { max-height:340px; overflow-y:auto; }
.cart-row { display:flex; align-items:center; gap:.5rem; padding:.4rem 0;
    border-bottom:1px solid #f1f5f9; font-size:.82rem; }
.cart-row .cr-name { flex:1; line-height:1.3; }
.cr-qty { display:flex; align-items:center; gap:.15rem; }
.cr-qty button { width:22px; height:22px; padding:0; font-size:.85rem; border-radius:4px;
    border:1px solid #ced4da; background:#fff; cursor:pointer; line-height:1; }
.cr-qty button:hover { background:#f8f9fa; }
.cr-qty span { min-width:22px; text-align:center; font-weight:600; }
.cart-empty { font-size:.82rem; color:#adb5bd; text-align:center; padding:1.5rem; }

/* Lookup */
.mnr-wrap { display:flex; gap:.4rem; align-items:flex-end; }
.mnr-wrap input { max-width:160px; }

.mb-section.addr-alert {
    border:1px solid #dc3545;
    box-shadow:0 0 0 .2rem rgba(220,53,69,.12);
}

.addr-inline-status { min-height:1.25rem; }
.addr-suggestion-links a { text-decoration:none; }
.addr-suggestion-links a:hover { text-decoration:underline; }

.addr-input-ok {
    border-color:#198754;
    box-shadow:0 0 0 .2rem rgba(25,135,84,.12);
}

.addr-input-problem {
    border-color:#dc3545;
    box-shadow:0 0 0 .2rem rgba(220,53,69,.12);
}

.addr-preview {
    width:min(100%, 420px);
    margin-top:.35rem;
    border:1px solid #dee2e6;
    border-radius:10px;
    background:#fbfcfd;
    padding:.75rem .85rem;
}

.addr-preview.is-problem {
    border-color:#dc3545;
    background:#fff5f5;
}

.addr-preview.is-ok {
    border-color:#198754;
    background:#f4fbf6;
}

.addr-preview .addr-preview-label {
    font-size:.72rem;
    font-weight:700;
    letter-spacing:.03em;
    text-transform:uppercase;
    color:#6c757d;
    margin-bottom:.35rem;
}

.addr-preview .addr-preview-body {
    font-size:.82rem;
    line-height:1.35;
}

.addr-preview .addr-preview-notes {
    margin:.45rem 0 0;
    padding-left:1rem;
}

.addr-preview .addr-preview-notes li + li {
    margin-top:.15rem;
}
</style>

<div class="container-fluid py-3" style="max-width:1320px">

<div class="d-flex align-items-center gap-3 mb-3 flex-wrap">
    <h5 class="mb-0 fw-bold">
        <i class="bi bi-cart-plus-fill me-2 text-primary"></i><?= e($manualOrderTitle) ?>
    </h5>
    <span class="text-muted small">Bestellung manuell erfassen und an die GOB-Schnittstelle übergeben</span>
    <button type="button" class="btn btn-sm btn-outline-secondary ms-auto" onclick="newOrderReset()">
        <i class="bi bi-plus-circle me-1"></i>Neue Bestellung
    </button>
</div>

<?php if ($itemsError): ?>
<div class="alert alert-warning py-2 mb-3">
    <i class="bi bi-exclamation-triangle me-1"></i>Artikel konnten nicht geladen werden: <?= e($itemsError) ?>
</div>
<?php endif; ?>

<!-- Tabs -->
<ul class="nav nav-tabs mb-3" id="mbTabs">
    <li class="nav-item">
        <button class="nav-link active" data-bs-toggle="tab" data-bs-target="#mb-formular">
            <i class="bi bi-pencil-fill me-1"></i>Formular
        </button>
    </li>
    <?php if (!$manualOrderAdmin): ?><li class="nav-item">
        <button class="nav-link" data-bs-toggle="tab" data-bs-target="#mb-csv">
            <i class="bi bi-filetype-csv me-1"></i>CSV-Import
        </button>
    </li><?php endif; ?>
</ul>

<div class="tab-content">
<div class="tab-pane fade show active" id="mb-formular">
<div class="mb-page">

<!-- ── Besteller-Daten ────────────────────────────────────────────────────── -->
<div class="mb-section" id="besteller-section">
    <div class="mb-section-title"><i class="bi bi-person-fill"></i>Besteller-Daten</div>
    <div class="row g-2">
        <?php if ($manualOrderAdmin): ?>
        <div class="col-12">
            <label for="f-identifikation" class="form-label form-label-sm mb-1">Identifikation (Pflichtfeld)</label>
            <input type="text" id="f-identifikation" class="form-control form-control-sm" required
                   maxlength="255" pattern="[A-Z]+2020-[0-9]+" placeholder="z. B. B2020-379716">
            <div class="form-text">Bestehendes Format mit Großbuchstaben-Präfix. Bereits verwendete oder reservierte Nummern werden abgewiesen; vorhandene Bestellungen bleiben unverändert.</div>
        </div>
        <?php endif; ?>

        <!-- MNR-Lookup -->
        <div class="col-12">
            <div class="mnr-wrap">
                <div>
                    <label class="form-label form-label-sm mb-1">Mitgliedsnummer</label>
                    <input type="text" id="mnr-input" class="form-control form-control-sm"
                           placeholder="z.B. 1053183" style="max-width:160px">
                </div>
                <button type="button" class="btn btn-sm btn-outline-primary" onclick="lookupMember()">
                    <i class="bi bi-search me-1"></i>Suchen
                </button>
                <span id="mnr-status" class="text-muted small"></span>
            </div>
        </div>

        <!-- Persönliche Daten -->
        <div class="col-6 col-md-2">
            <label class="form-label form-label-sm mb-1">Anrede</label>
            <select id="f-anrede" class="form-select form-select-sm">
                <option value=""></option>
                <option>Herr</option>
                <option>Frau</option>
                <option>Divers</option>
            </select>
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label form-label-sm mb-1">Titel</label>
            <input type="text" id="f-titel" class="form-control form-control-sm" placeholder="Dr., Prof.">
        </div>
        <div class="col-6 col-md-3">
            <label class="form-label form-label-sm mb-1">Vorname</label>
            <input type="text" id="f-vorname" class="form-control form-control-sm">
        </div>
        <div class="col-6 col-md-3">
            <label class="form-label form-label-sm mb-1">Nachname *</label>
            <input type="text" id="f-nachname" class="form-control form-control-sm" required>
        </div>
        <!-- Adresse -->
        <div class="col-4 col-md-2">
            <label class="form-label form-label-sm mb-1">PLZ</label>
            <input type="text" id="f-plz" class="form-control form-control-sm">
            <div id="plz-lookup-status" class="small text-muted mt-1"></div>
        </div>
        <div class="col-8 col-md-3">
            <label class="form-label form-label-sm mb-1">Ort</label>
            <input type="text" id="f-ort" class="form-control form-control-sm" list="city-suggestions">
            <datalist id="city-suggestions"></datalist>
        </div>
        <div class="col-8 col-md-4">
            <label class="form-label form-label-sm mb-1">Straße</label>
            <input type="text" id="f-strasse" class="form-control form-control-sm" list="street-suggestions">
            <datalist id="street-suggestions"></datalist>
        </div>
        <div class="col-4 col-md-1">
            <label class="form-label form-label-sm mb-1">Nr.</label>
            <input type="text" id="f-streetno" class="form-control form-control-sm">
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label form-label-sm mb-1">Land</label>
            <input type="text" id="f-land" class="form-control form-control-sm" value="DE">
        </div>
        <div class="col-12 col-md-4">
            <label class="form-label form-label-sm mb-1">E-Mail</label>
            <input type="email" id="f-email" class="form-control form-control-sm">
        </div>

        <div class="col-12 col-md-4 offset-md-5">
            <div id="addr-suggestions" class="small addr-inline-status addr-suggestion-links mt-1 text-muted"></div>
        </div>

        <div class="col-12 d-flex justify-content-md-end">
            <div id="addr-preview" class="addr-preview d-none">
                <div class="addr-preview-label">Adress-Preview</div>
                <div id="addr-preview-body" class="addr-preview-body"></div>
            </div>
        </div>

        <!-- Zahlungsmethode -->
        <div class="col-12" id="payment-methods" <?= !$manualOrderAdmin ? 'hidden' : '' ?>>
            <label class="form-label form-label-sm mb-1">Zahlungsmethode</label>
            <div class="d-flex gap-3">
                <div class="form-check">
                    <input class="form-check-input" type="radio" name="zahlungsmethode"
                           id="zm-vorkasse" value="VORKASSE" checked onchange="toggleBankFields()">
                    <label class="form-check-label small" for="zm-vorkasse">Vorkasse</label>
                </div>
                <div class="form-check">
                    <input class="form-check-input" type="radio" name="zahlungsmethode"
                           id="zm-last" value="LASTDEB" onchange="toggleBankFields()">
                    <label class="form-check-label small" for="zm-last">Lastschrift</label>
                </div>
                <?php if ($manualOrderAdmin): ?><div class="form-check">
                    <input class="form-check-input" type="radio" name="zahlungsmethode"
                           id="zm-kostenfrei" value="kostenfrei" onchange="toggleBankFields()">
                    <label class="form-check-label small" for="zm-kostenfrei">kostenfrei</label>
                </div><?php endif; ?>
            </div>
        </div>

        <!-- Bankdaten (nur Lastschrift) -->
        <div id="bank-fields" class="col-12" style="display:none">
            <div class="row g-2">
                <div class="col-md-4">
                    <label class="form-label form-label-sm mb-1">IBAN</label>
                    <input type="text" id="f-iban" class="form-control form-control-sm"
                           placeholder="DE00 0000 0000 0000 0000 00">
                </div>
                <div class="col-md-2">
                    <label class="form-label form-label-sm mb-1">BIC</label>
                    <input type="text" id="f-bic" class="form-control form-control-sm">
                </div>
                <div class="col-md-3">
                    <label class="form-label form-label-sm mb-1">Kontoinhaber</label>
                    <input type="text" id="f-kontoinhaber" class="form-control form-control-sm">
                </div>
                <div class="col-md-3">
                    <label class="form-label form-label-sm mb-1">Bank</label>
                    <input type="text" id="f-bank" class="form-control form-control-sm">
                </div>
            </div>
        </div>

    </div>
</div>

<!-- ── Artikel + Warenkorb ────────────────────────────────────────────────── -->
<div class="mb-split">

    <!-- Artikelkatalog -->
    <div class="mb-section">
        <div class="mb-section-title"><i class="bi bi-grid-fill"></i>Artikelkatalog</div>

        <input type="search" id="item-search" class="form-control form-control-sm mb-3"
               placeholder="Artikel suchen…" oninput="filterItems()">
        <div class="small text-muted mb-2">
            <i class="bi bi-star me-1"></i>Favoriten ueber den Stern markieren. Favoriten stehen oben in der Liste.
        </div>

        <div id="catalog">
        <div id="favorites-section" style="display:none">
            <div class="cat-label" data-cat="__fav">Favoriten</div>
            <div class="item-grid" data-cat="__fav" id="favorites-grid"></div>
        </div>
        <?php if (empty($itemsByCategory)): ?>
            <div class="text-muted small">Keine bestellbaren Artikel gefunden.</div>
        <?php else: ?>
        <?php foreach ($itemsByCategory as $cat => $items): ?>
            <div class="cat-label" data-cat="<?= e($cat) ?>"><?= e($cat) ?></div>
            <div class="item-grid" data-cat="<?= e($cat) ?>">
            <?php foreach ($items as $item):
                $price = $item['price'] !== null ? number_format((float)$item['price'], 2, ',', '.') . ' €' : 'kostenlos';
            ?>
              <div class="item-card" data-uid="<?= (int)$item['uid'] ?>"
                 data-cart-key="<?= e($item['cart_key']) ?>"
                 data-search="<?= e(strtolower($item['name'] . ' ' . $item['description'] . ' ' . $cat)) ?>">
                <button type="button" class="ic-fav-btn"
                        onclick="toggleFavorite('<?= e($item['cart_key']) ?>')"
                        title="Als Favorit markieren" aria-label="Als Favorit markieren">☆</button>
                <div class="ic-name"><?= e($item['name']) ?></div>
                <?php if ($item['description']): ?>
                <div class="ic-desc"><?= e($item['description']) ?></div>
                <?php endif; ?>
                <?php if ($item['stand']): ?>
                <div style="font-size:.68rem;color:#adb5bd">Stand: <?= e($item['stand']) ?></div>
                <?php endif; ?>
                <div class="ic-meta">
                    <span class="ic-price"><?= $price ?></span>
                    <div class="ic-add">
                           <input type="number" class="ic-qty" value="1" min="1"
                               id="qty-<?= e($item['cart_key']) ?>">
                        <button type="button" class="btn btn-sm btn-primary ic-btn"
                                onclick="addToCart('<?= e($item['cart_key']) ?>')">
                            <i class="bi bi-plus-lg"></i>
                        </button>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
        <?php endif; ?>
        </div>
    </div>

    <!-- Warenkorb -->
    <div class="cart-wrap">
        <div class="mb-section">
            <div class="mb-section-title"><i class="bi bi-cart3"></i>Warenkorb</div>

            <div id="cart-items" class="cart-items">
                <div class="cart-empty" id="cart-empty">Noch keine Artikel</div>
            </div>

            <div id="cart-summary" style="display:none">
                <div class="d-flex justify-content-between align-items-center mt-2 pt-2"
                     style="border-top:1px solid #dee2e6;font-size:.82rem">
                    <span class="text-muted">Positionen:</span>
                    <span id="cart-count" class="fw-bold">0</span>
                </div>
            </div>

            <div class="mt-3">
                <?php if ($manualOrderAdmin): ?><div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" value="1" id="send-confirmation">
                    <label class="form-check-label small" for="send-confirmation">
                        Bestellbestaetigung per Mail senden
                    </label>
                </div><?php endif; ?>
                <button type="button" class="btn btn-success w-100" id="btn-submit" disabled
                        onclick="submitOrder()">
                    <i class="bi bi-send-fill me-2"></i>Bestellung absenden
                </button>
                <div id="submit-status" class="mt-2" style="font-size:.8rem"></div>
            </div>
        </div>
    </div>

</div><!-- /mb-split -->
</div><!-- /mb-page -->
</div><!-- /mb-page -->
</div><!-- /tab-pane formular -->

<!-- ── CSV-Import Tab ─────────────────────────────────────────────────────── -->
<?php if (!$manualOrderAdmin): ?>
<div class="tab-pane fade" id="mb-csv">

<!-- Vorlage -->
<div class="mb-section mb-3">
    <div class="mb-section-title"><i class="bi bi-file-earmark-spreadsheet-fill"></i>CSV-Vorlage</div>

    <div class="row g-3 align-items-start">
        <div class="col-lg-8">
            <p class="text-muted small mb-2">
                Die CSV-Datei muss eine Kopfzeile mit exakt diesen Spaltennamen enthalten (Reihenfolge beliebig).
                Trennzeichen: <code>,</code> &nbsp;|&nbsp; Encoding: UTF-8 &nbsp;|&nbsp; Pflichtfelder: <strong>nachname</strong> und <strong>artikel_id</strong>.
            </p>
            <div class="table-responsive" style="font-size:.78rem">
                <table class="table table-sm table-bordered mb-0">
                    <thead class="table-light">
                        <tr><th>Spalte</th><th>Pflicht</th><th>Beschreibung</th><th>Beispiel</th></tr>
                    </thead>
                    <tbody>
                        <tr><td><code>mnr</code></td><td></td><td>Mitgliedsnummer (optional — füllt Adresse nicht vor)</td><td>1234567</td></tr>
                        <tr><td><code>anrede</code></td><td></td><td>Herr / Frau / Divers</td><td>Herr</td></tr>
                        <tr><td><code>titel</code></td><td></td><td>Akademischer Titel</td><td>Dr.</td></tr>
                        <tr><td><code>vorname</code></td><td></td><td>Vorname</td><td>Max</td></tr>
                        <tr class="table-warning"><td><code>nachname</code></td><td><i class="bi bi-asterisk text-danger" style="font-size:.6rem"></i></td><td>Nachname</td><td>Mustermann</td></tr>
                        <tr><td><code>strasse</code></td><td></td><td>Straße inkl. Hausnummer</td><td>Musterstraße 1</td></tr>
                        <tr><td><code>plz</code></td><td></td><td>Postleitzahl</td><td>12345</td></tr>
                        <tr><td><code>ort</code></td><td></td><td>Ort</td><td>Musterstadt</td></tr>
                        <tr><td><code>land</code></td><td></td><td>Länderkürzel (Standard: DE)</td><td>DE</td></tr>
                        <tr><td><code>email</code></td><td></td><td>E-Mail-Adresse</td><td>max@example.de</td></tr>
                        <tr><td><code>zahlungsmethode</code></td><td></td><td>VORKASSE (Standard) oder LASTDEB</td><td>VORKASSE</td></tr>
                        <tr><td><code>iban</code></td><td></td><td>IBAN (nur bei LASTDEB)</td><td>DE89…</td></tr>
                        <tr><td><code>bic</code></td><td></td><td>BIC (nur bei LASTDEB)</td><td>COBADEFFXXX</td></tr>
                        <tr><td><code>kontoinhaber</code></td><td></td><td>Kontoinhaber (nur bei LASTDEB)</td><td>Max Mustermann</td></tr>
                        <tr><td><code>bank</code></td><td></td><td>Bankname (nur bei LASTDEB)</td><td>Commerzbank</td></tr>
                        <tr class="table-warning"><td><code>artikel_id</code></td><td><i class="bi bi-asterisk text-danger" style="font-size:.6rem"></i></td><td>item_id aus der Artikeltabelle</td><td>HRZ001</td></tr>
                        <tr><td><code>menge</code></td><td></td><td>Bestellmenge (Standard: 1)</td><td>2</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
        <div class="col-lg-4">
            <div class="card border-0" style="background:#f8f9fa">
                <div class="card-body">
                    <div class="fw-semibold small mb-2"><i class="bi bi-download me-1"></i>Vorlage herunterladen</div>
                    <p class="text-muted small mb-3">CSV mit Kopfzeile und zwei Beispielzeilen (Vorkasse + Lastschrift).</p>
                    <a href="manuelle_bestellung.php?action=download_template"
                       class="btn btn-outline-primary btn-sm w-100">
                        <i class="bi bi-filetype-csv me-1"></i>bestellung_vorlage.csv
                    </a>
                    <div class="mt-3">
                        <div class="fw-semibold small mb-1">Verfügbare Artikel-IDs</div>
                        <div style="max-height:160px;overflow-y:auto;background:#fff;border:1px solid #dee2e6;border-radius:6px;padding:.5rem">
                        <?php foreach ($itemsFlat as $it): ?>
                            <div style="font-size:.72rem;padding:1px 0">
                                <code><?= e($it['item_id']) ?></code>
                                <span class="text-muted"> — <?= e($it['name']) ?></span>
                            </div>
                        <?php endforeach; ?>
                        <?php if (empty($itemsFlat)): ?>
                            <span class="text-muted small">Keine Artikel</span>
                        <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Upload -->
<div class="mb-section">
    <div class="mb-section-title"><i class="bi bi-cloud-upload-fill"></i>CSV hochladen</div>

    <div id="csv-dropzone"
         style="border:2px dashed #ced4da;border-radius:10px;padding:2rem;text-align:center;
                cursor:pointer;transition:border-color .15s;background:#fafafa"
         onclick="document.getElementById('csv-file').click()"
         ondragover="event.preventDefault();this.style.borderColor='#0d6efd'"
         ondragleave="this.style.borderColor='#ced4da'"
         ondrop="handleCsvDrop(event)">
        <i class="bi bi-filetype-csv" style="font-size:2rem;color:#6c757d"></i>
        <div class="mt-2 text-muted small">CSV hierher ziehen oder klicken zum Auswählen</div>
        <input type="file" id="csv-file" accept=".csv,text/csv" class="d-none"
               onchange="handleCsvFile(this.files[0])">
    </div>

    <div id="csv-preview" class="mt-3" style="display:none">
        <div class="d-flex align-items-center gap-3 mb-2 flex-wrap">
            <span class="fw-semibold small" id="csv-summary"></span>
            <span id="csv-error-count" class="badge bg-danger" style="display:none"></span>
            <button class="btn btn-sm btn-outline-secondary ms-auto" onclick="clearCsv()">
                <i class="bi bi-x-lg me-1"></i>Zurücksetzen
            </button>
            <button class="btn btn-sm btn-success" id="csv-import-btn" onclick="importCsvRows()">
                <i class="bi bi-send-fill me-1"></i>Importieren
            </button>
        </div>
        <div class="table-responsive" style="max-height:420px;overflow-y:auto">
            <table class="table table-sm table-hover mb-0" style="font-size:.78rem" id="csv-table">
                <thead class="table-light" style="position:sticky;top:0;z-index:1">
                    <tr>
                        <th></th><th>Name</th><th>Artikel</th><th>Menge</th>
                        <th>PLZ/Ort</th><th>E-Mail</th><th>Zahlung</th><th>Fehler</th>
                    </tr>
                </thead>
                <tbody id="csv-tbody"></tbody>
            </table>
        </div>
        <div id="csv-import-result" class="mt-2"></div>
    </div>
</div>

</div><!-- /tab-pane csv -->
<?php endif; ?>
</div><!-- /tab-content -->

<!-- Adressauswahl-Dialog -->
<div class="modal fade" id="address-choice-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-geo-alt-fill me-2 text-warning"></i>Adresspruefung</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Schliessen"></button>
            </div>
            <div class="modal-body">
                <p class="mb-2">Die <strong>Adressdatenbank</strong> liefert einen Vorschlag. Bitte waehlen, welche Adresse uebergeben werden soll. Hausnummern werden nicht auf Existenz geprüft.</p>
                <div id="address-choice-formatted" class="small text-muted mb-2" style="display:none"></div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th style="width:22%"></th>
                                <th style="width:39%">Eingegeben</th>
                                <th style="width:39%">BC (Referenz)</th>
                            </tr>
                        </thead>
                        <tbody id="address-choice-body"></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" id="btn-address-use-original">Eingegebene Adresse verwenden</button>
                <button type="button" class="btn btn-primary" id="btn-address-use-corrected">Verzeichnisvorschlag verwenden</button>
            </div>
        </div>
    </div>
</div>

</div><!-- /container -->

<script>
const CSRF  = '<?= e(csrfToken()) ?>';
const MANUAL_ORDER_ADMIN = <?= json_encode($manualOrderAdmin) ?>;
const MANUAL_ORDER_ENDPOINT = <?= json_encode($manualOrderEndpoint) ?>;
const MANUAL_ORDER_REQUEST_STORAGE = <?= json_encode($manualOrderAdmin ? 'dhs-admin-manual-order-request' : 'dhs-manual-order-request') ?>;
const ITEMS = <?= $itemsJson ?>;
const itemMap = {};
ITEMS.forEach(it => { itemMap[String(it.cart_key)] = it; });
const favoriteKeys = new Set();
const addressLookupCache = new Map();
const addressLookupDebounce = { city: null, streets: null };
const addrLiveState = { timer: null, requestId: 0, lastFingerprint: '', data: null };

const cart = {}; // cart_key → { item, qty }

initFavorites();
initAddressSuggestions();
initLiveAddressCheck();

// ── Member Lookup ─────────────────────────────────────────────────────────────
document.getElementById('mnr-input').addEventListener('keydown', function (e) {
    if (e.key === 'Enter') lookupMember();
});

async function lookupMember() {
    const mnr = document.getElementById('mnr-input').value.trim();
    if (!mnr) return;
    const st = document.getElementById('mnr-status');
    st.textContent = '…';
    st.className = 'text-muted small';
    try {
        const r = await fetch(MANUAL_ORDER_ENDPOINT + '?action=lookup_member&mnr=' + encodeURIComponent(mnr));
        const d = await r.json();
        if (!d.ok) {
            st.textContent = d.msg || 'Nicht gefunden';
            st.className = 'text-danger small';
            return;
        }
        const u = d.user;
        setField('f-anrede',    u.salutation || '');
        setField('f-titel',     u.title      || '');
        setField('f-vorname',   u.firstname  || '');
        setField('f-nachname',  u.lastname   || '');
        setField('f-email',     u.email      || '');
        setField('f-strasse',   ((u.street || '') + ' ' + (u.streetno || '')).trim());
        setField('f-plz',       u.zipcode    || '');
        setField('f-ort',       u.city       || '');
        setField('f-land',      u.country    || 'DE');
        queueLiveAddressCheck(true);
        const src = d.source === 'bc' ? ' · BC' : (d.source === 'local' ? ' · lokal' : '');
        st.textContent = '✓ ' + (u.firstname || '') + ' ' + (u.lastname || '') + src;
        st.className = 'text-success small fw-semibold';
    } catch (e) {
        st.textContent = 'Fehler: ' + e.message;
        st.className = 'text-danger small';
    }
}

function setField(id, val) {
    const el = document.getElementById(id);
    if (!el) return;
    if (el.tagName === 'SELECT') {
        for (const opt of el.options) {
            if (opt.value === val || opt.text === val) { el.value = opt.value; return; }
        }
    } else {
        el.value = val;
    }
}

function addrFieldValue(id) {
    return (document.getElementById(id)?.value || '').trim();
}

function addrLiveInput() {
    return {
        vorname: addrFieldValue('f-vorname'),
        nachname: addrFieldValue('f-nachname'),
        address: addrFieldValue('f-strasse'),
        houseNumber: addrFieldValue('f-streetno'),
        postCode: addrFieldValue('f-plz'),
        city: addrFieldValue('f-ort'),
        country: addrFieldValue('f-land') || 'DE',
    };
}

function addrLiveReady(input) {
    return input.address !== '' && (input.postCode !== '' || input.city !== '');
}

function addrFingerprint(input) {
    return [input.address, input.houseNumber, input.postCode, input.city, input.country].join('|').toLowerCase();
}

function setBestellerAlert(active) {
    document.getElementById('besteller-section')?.classList.toggle('addr-alert', !!active);
}

function addrNormalizeAvText(value) {
    return String(value || '').replace(/\bStr\./g, 'str.');
}

function setAddressFieldState(state) {
    ['f-strasse', 'f-streetno', 'f-plz', 'f-ort'].forEach(function (id) {
        const el = document.getElementById(id);
        if (!el) return;
        el.classList.remove('addr-input-ok', 'addr-input-problem');
        if (state === 'ok') el.classList.add('addr-input-ok');
        if (state === 'problem') el.classList.add('addr-input-problem');
    });
}

function addrSuggestionText(data) {
    const c = data?.corrected || {};
    return [c.street, c.houseNumber, c.plz, c.ort]
    .map(v => addrNormalizeAvText(v).trim())
        .filter(Boolean)
        .join(' ')
        .replace(/\s{2,}/g, ' ')
        .trim();
}

function addrHasCorrectedChange(input, data) {
    const c = data?.corrected || {};
    const pairs = [
        [input.address, c.street],
        [input.houseNumber, c.houseNumber],
        [input.postCode, c.plz],
        [input.city, c.ort],
    ];
    return pairs.some(function (pair) {
        const left = String(pair[0] || '').trim().toLowerCase();
        const right = String(pair[1] || '').trim().toLowerCase();
        return right !== '' && left !== right;
    });
}

function renderAddrPreview(input, data, loading, errorMessage) {
    const wrap = document.getElementById('addr-preview');
    const body = document.getElementById('addr-preview-body');
    if (!wrap || !body) return;

    wrap.classList.remove('d-none', 'is-ok', 'is-problem');

    if (loading) {
        body.innerHTML = '<span class="text-muted"><i class="bi bi-arrow-repeat me-1"></i>Adresspruefung laeuft…</span>';
        return;
    }

    if (errorMessage) {
        wrap.classList.add('is-problem');
        body.innerHTML = '<div class="text-danger"><i class="bi bi-exclamation-triangle me-1"></i>' + escHtml(errorMessage) + '</div>';
        return;
    }

    if (!addrLiveReady(input)) {
        wrap.classList.add('d-none');
        body.innerHTML = '';
        return;
    }

    if (!data) {
        body.innerHTML = '';
        return;
    }

    const proto = Array.isArray(data.protocol) ? data.protocol : [];
    const hasFinding = (data.status || 'ok') !== 'ok' || proto.some(p => String(p?.level || '').toLowerCase() !== 'info');
    const c = data.corrected || {};
    const previewLines = [];
    const line1 = [addrNormalizeAvText(c.street), c.houseNumber].map(v => String(v || '').trim()).filter(Boolean).join(' ');
    const line2 = [c.plz, c.ort].map(v => String(v || '').trim()).filter(Boolean).join(' ');
    const formatted = addrNormalizeAvText(c.formatted || '').trim();
    if (formatted !== '') {
        previewLines.push(...formatted.split(/\r?\n/).map(v => v.trim()).filter(Boolean));
    } else {
        if (line1) previewLines.push(line1);
        if (line2) previewLines.push(line2);
        if (String(c.land || '').trim()) previewLines.push(String(c.land || '').trim());
    }

    const notes = proto
        .filter(p => String(p?.message || p?.code || '').trim() !== '')
        .map(function (p) {
            const level = String(p?.level || 'info').toLowerCase();
            const cls = level === 'error' ? 'text-danger' : (level === 'warning' ? 'text-warning' : 'text-muted');
            return '<li class="' + cls + '">' + escHtml(addrNormalizeAvText(p.message || p.code || '')) + '</li>';
        })
        .join('');

    if (hasFinding) wrap.classList.add('is-problem');
    else wrap.classList.add('is-ok');

    body.innerHTML = (previewLines.length
        ? '<div>' + previewLines.map(function (line) { return '<div>' + escHtml(line) + '</div>'; }).join('') + '</div>'
        : '<div class="text-muted">Keine formatierte Rueckgabe vorhanden.</div>')
        + (notes ? '<ul class="addr-preview-notes">' + notes + '</ul>' : '');
}

function renderAddrSuggestions(input, data, loading, errorMessage) {
    const box = document.getElementById('addr-suggestions');
    if (!box) return;

    if (loading) {
        setAddressFieldState('');
        renderAddrPreview(input, null, true, '');
        box.className = 'small addr-inline-status addr-suggestion-links mb-1 text-muted';
        box.innerHTML = '<i class="bi bi-arrow-repeat me-1"></i>Adresspruefung laeuft…';
        return;
    }

    if (errorMessage) {
        setAddressFieldState('problem');
        renderAddrPreview(input, null, false, errorMessage);
        box.className = 'small addr-inline-status addr-suggestion-links mb-1 text-danger';
        box.textContent = errorMessage;
        return;
    }

    if (!addrLiveReady(input)) {
        setAddressFieldState('');
        renderAddrPreview(input, null, false, '');
        box.className = 'small addr-inline-status addr-suggestion-links mb-1 text-muted';
        box.textContent = '';
        return;
    }

    if (!data) {
        setAddressFieldState('');
        renderAddrPreview(input, null, false, '');
        box.className = 'small addr-inline-status addr-suggestion-links mb-1 text-muted';
        box.textContent = '';
        return;
    }

    const suggestion = addrSuggestionText(data);
    const changed = addrHasCorrectedChange(input, data);
    const proto = Array.isArray(data.protocol) ? data.protocol : [];
    const hasFinding = (data.status || 'ok') !== 'ok' || proto.some(p => String(p?.level || '').toLowerCase() !== 'info');
    const findingText = proto
        .filter(p => String(p?.level || '').toLowerCase() !== 'info')
        .map(p => escHtml(p.message || p.code || ''))
        .join(' · ');

    setAddressFieldState(hasFinding ? 'problem' : 'ok');
    renderAddrPreview(input, data, false, '');
    box.className = 'small addr-inline-status addr-suggestion-links mb-1 ' + (hasFinding ? 'text-danger' : 'text-success');
    if (changed && suggestion !== '') {
        box.innerHTML = 'Vorschlag: <a href="#" id="addr-apply-suggestion">' + escHtml(suggestion) + '</a>'
            + (findingText ? ' <span class="text-danger">(' + findingText + ')</span>' : '');
        const link = document.getElementById('addr-apply-suggestion');
        if (link) {
            link.addEventListener('click', function (event) {
                event.preventDefault();
                applyAddrSuggestion(data);
            });
        }
        return;
    }

    if (hasFinding && findingText) {
        box.innerHTML = '<span>' + findingText + '</span>';
        return;
    }

    box.innerHTML = '';
}

function applyAddrSuggestion(data) {
    const c = data?.corrected || {};
    if (String(c.street || '').trim() !== '') setField('f-strasse', addrNormalizeAvText(c.street));
    if (String(c.houseNumber || '').trim() !== '') setField('f-streetno', c.houseNumber);
    if (String(c.plz || '').trim() !== '') setField('f-plz', c.plz);
    if (String(c.ort || '').trim() !== '') setField('f-ort', c.ort);
    if (String(c.land || '').trim() !== '') setField('f-land', c.land);
    queueLiveAddressCheck(true);
}

async function runLiveAddressCheck(force) {
    const input = addrLiveInput();
    if (!addrLiveReady(input)) {
        addrLiveState.lastFingerprint = '';
        addrLiveState.data = null;
        setBestellerAlert(false);
        renderAddrSuggestions(input, null, false, '');
        return;
    }

    const fingerprint = addrFingerprint(input);
    if (!force && fingerprint === addrLiveState.lastFingerprint) {
        return;
    }
    addrLiveState.lastFingerprint = fingerprint;
    const requestId = ++addrLiveState.requestId;
    renderAddrSuggestions(input, null, true, '');

    const body = new URLSearchParams();
    body.set('csrf_token', CSRF);
    body.set('vorname', input.vorname);
    body.set('nachname', input.nachname);
    body.set('address', input.address);
    body.set('houseNumber', input.houseNumber);
    body.set('postCode', input.postCode);
    body.set('city', input.city);
    body.set('regionCode', input.country || 'DE');
    body.set('format', 'inline');
    body.set('member_id', document.getElementById('mnr-input')?.value.trim() || '');

    try {
        const response = await fetch(MANUAL_ORDER_ENDPOINT + '?action=validate_address', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
            body,
            credentials: 'same-origin',
        });
        const text = await response.text();
        const data = JSON.parse(text);
        if (requestId !== addrLiveState.requestId) return;
        if (!data?.ok) throw new Error(data?.error || 'Adresspruefung fehlgeschlagen.');
        addrLiveState.data = data;
        const proto = Array.isArray(data.protocol) ? data.protocol : [];
        const hasFinding = (data.status || 'ok') !== 'ok' || proto.some(p => String(p?.level || '').toLowerCase() !== 'info');
        setBestellerAlert(hasFinding);
        renderAddrSuggestions(input, data, false, '');
    } catch (err) {
        if (requestId !== addrLiveState.requestId) return;
        addrLiveState.data = null;
        setBestellerAlert(false);
        renderAddrSuggestions(input, null, false, String(err?.message || err || 'Adresspruefung fehlgeschlagen.'));
    }
}

function queueLiveAddressCheck(force) {
    if (addrLiveState.timer) window.clearTimeout(addrLiveState.timer);
    addrLiveState.timer = window.setTimeout(function () {
        runLiveAddressCheck(!!force);
    }, force ? 30 : 450);
}

function initLiveAddressCheck() {
    ['f-vorname', 'f-nachname', 'f-strasse', 'f-streetno', 'f-plz', 'f-ort', 'f-land'].forEach(function (id) {
        const el = document.getElementById(id);
        if (!el) return;
        el.addEventListener('input', function () { queueLiveAddressCheck(false); });
        el.addEventListener('change', function () { queueLiveAddressCheck(true); });
    });
    renderAddrSuggestions(addrLiveInput(), null, false, '');
}

async function addressDirectoryLookup(mode, q) {
    const query = String(q || '').trim();
    if (!query) return [];
    const country = (document.getElementById('f-land')?.value || 'DE').trim();
    const city = mode === 'streets' ? (document.getElementById('f-ort')?.value || '').trim() : '';
    const memberId = document.getElementById('mnr-input')?.value.trim() || '';
    const cacheKey = JSON.stringify([mode, query.toLowerCase(), country.toLowerCase(), city.toLowerCase(), memberId]);
    if (addressLookupCache.has(cacheKey)) return addressLookupCache.get(cacheKey);

    try {
        const res = await fetch(MANUAL_ORDER_ENDPOINT + '?action=address_lookup&mode=' + encodeURIComponent(mode) + '&q=' + encodeURIComponent(query)
            + '&country=' + encodeURIComponent(country) + '&city=' + encodeURIComponent(city)
            + '&member_id=' + encodeURIComponent(memberId), {
            credentials: 'same-origin',
        });
        const text = await res.text();
        const data = JSON.parse(text);
        if (!res.ok || !data?.ok) throw new Error(data?.error || 'Adressvorschläge konnten nicht geladen werden.');
        const arr = mode === 'city' ? data.cities : (mode === 'streets' ? data.streets : data.plz);
        const out = Array.isArray(arr) ? arr.filter(Boolean).map(v => String(v).trim()).filter(Boolean) : [];
        addressLookupCache.set(cacheKey, out);
        return out;
    } catch (error) {
        const status = document.getElementById('plz-lookup-status');
        if (status) status.textContent = 'Fehler: ' + String(error.message || error);
        throw error;
    }
}

function renderDatalistOptions(listId, items) {
    const list = document.getElementById(listId);
    if (!list) return;
    list.innerHTML = items.slice(0, 80).map(function (v) {
        return '<option value="' + escHtml(v) + '"></option>';
    }).join('');
}

function initAddressSuggestions() {
    const plzEl = document.getElementById('f-plz');
    const cityEl = document.getElementById('f-ort');
    const streetEl = document.getElementById('f-strasse');
    const statusEl = document.getElementById('plz-lookup-status');
    if (!plzEl || !cityEl || !streetEl) return;

    const updateCitySuggestions = async function () {
        const plz = (plzEl.value || '').trim();
        renderDatalistOptions('city-suggestions', []);
        if (plz.length < 4) {
            renderDatalistOptions('city-suggestions', []);
            if (statusEl) statusEl.textContent = '';
            return;
        }
        const country = document.getElementById('f-land')?.value;
        const cities = await addressDirectoryLookup('city', plz);
        if (plz !== plzEl.value.trim() || country !== document.getElementById('f-land')?.value) return;
        renderDatalistOptions('city-suggestions', cities);
        if (!cities.length) {
            if (statusEl) statusEl.textContent = 'Keine Stadt aus Verzeichnis gefunden.';
            return;
        }
        if (statusEl) statusEl.textContent = 'Vorschlaege: ' + cities.slice(0, 3).join(', ');

        const current = (cityEl.value || '').trim();
        if (!current && cities.length === 1) {
            cityEl.value = cities[0];
            if (statusEl) statusEl.textContent = 'Ort automatisch gesetzt: ' + cities[0];
        }
    };

    const updateStreetSuggestions = async function () {
        const plz = (plzEl.value || '').trim();
        renderDatalistOptions('street-suggestions', []);
        if (plz.length < 4) {
            renderDatalistOptions('street-suggestions', []);
            return;
        }
        const city = cityEl.value;
        const country = document.getElementById('f-land')?.value;
        const streets = await addressDirectoryLookup('streets', plz);
        if (plz !== plzEl.value.trim() || city !== cityEl.value || country !== document.getElementById('f-land')?.value) return;
        renderDatalistOptions('street-suggestions', streets);
    };

    plzEl.addEventListener('input', function () {
        if (addressLookupDebounce.city) clearTimeout(addressLookupDebounce.city);
        if (addressLookupDebounce.streets) clearTimeout(addressLookupDebounce.streets);
        addressLookupDebounce.city = setTimeout(() => updateCitySuggestions().catch(console.error), 220);
        addressLookupDebounce.streets = setTimeout(() => updateStreetSuggestions().catch(console.error), 220);
    });
    plzEl.addEventListener('blur', function () {
        updateCitySuggestions().catch(console.error);
        updateStreetSuggestions().catch(console.error);
    });
    cityEl.addEventListener('change', () => updateStreetSuggestions().catch(console.error));
    document.getElementById('f-land')?.addEventListener('change', () => {
        renderDatalistOptions('city-suggestions', []);
        renderDatalistOptions('street-suggestions', []);
        updateCitySuggestions().catch(console.error);
        updateStreetSuggestions().catch(console.error);
    });
}

// ── Zahlungsmethode ───────────────────────────────────────────────────────────
function toggleBankFields() {
    const hasPaidItems = Object.values(cart).some(({ item }) => Number(item.price) > 0);
    const showPayment = MANUAL_ORDER_ADMIN || hasPaidItems;
    document.getElementById('payment-methods').hidden = !showPayment;
    if (!showPayment) document.getElementById('zm-vorkasse').checked = true;
    const isDebit = showPayment && document.getElementById('zm-last').checked;
    document.getElementById('bank-fields').style.display = isDebit ? '' : 'none';
}

// ── Item-Suche ────────────────────────────────────────────────────────────────
function filterItems() {
    const q = document.getElementById('item-search').value.toLowerCase();
    document.querySelectorAll('#catalog .item-card').forEach(function (card) {
        const show = q === '' || card.dataset.search.includes(q);
        card.style.display = show ? '' : 'none';
    });
    document.querySelectorAll('#catalog .item-grid').forEach(function (grid) {
        const cat  = grid.dataset.cat;
        const vis  = Array.from(grid.querySelectorAll('.item-card')).some(c => c.style.display !== 'none');
        grid.style.display = vis ? '' : 'none';
        const label = document.querySelector(`.cat-label[data-cat="${CSS.escape(cat)}"]`);
        if (label) label.style.display = vis ? '' : 'none';
    });
    const favSection = document.getElementById('favorites-section');
    const favGrid = document.getElementById('favorites-grid');
    if (favSection && favGrid) {
        const hasVisibleFavs = Array.from(favGrid.querySelectorAll('.item-card')).some(c => c.style.display !== 'none');
        favSection.style.display = hasVisibleFavs ? '' : 'none';
    }
}

async function initFavorites() {
    let idx = 0;
    document.querySelectorAll('#catalog .item-grid[data-cat]:not([data-cat="__fav"]) .item-card').forEach(function (card) {
        const grid = card.closest('.item-grid');
        card.dataset.originCat = grid ? (grid.dataset.cat || '') : '';
        card.dataset.sortIndex = String(idx++);
    });

    try {
        const res = await fetch(MANUAL_ORDER_ENDPOINT + '?action=get_favorites', { credentials: 'same-origin' });
        const data = await res.json().catch(() => null);
        const favs = Array.isArray(data?.favorites) ? data.favorites : [];
        favs.forEach(function (k) {
            const key = String(k);
            if (itemMap[key]) favoriteKeys.add(key);
        });
    } catch (e) {}

    syncFavoritesLayout();
}

function toggleFavorite(cartKey) {
    const key = String(cartKey);
    if (favoriteKeys.has(key)) favoriteKeys.delete(key);
    else favoriteKeys.add(key);
    persistFavorites();
    syncFavoritesLayout();
}

async function persistFavorites() {
    const fd = new FormData();
    fd.append('csrf_token', CSRF);
    fd.append('favorites', JSON.stringify(Array.from(favoriteKeys)));
    try {
        await fetch(MANUAL_ORDER_ENDPOINT + '?action=save_favorites', {
            method: 'POST',
            body: fd,
            credentials: 'same-origin',
        });
    } catch (e) {}
}

function syncFavoritesLayout() {
    const favSection = document.getElementById('favorites-section');
    const favGrid = document.getElementById('favorites-grid');
    if (!favSection || !favGrid) return;

    document.querySelectorAll('#catalog .item-card[data-cart-key]').forEach(function (card) {
        const key = String(card.dataset.cartKey || '');
        const isFav = favoriteKeys.has(key);
        const btn = card.querySelector('.ic-fav-btn');

        card.classList.toggle('is-favorite', isFav);
        if (btn) {
            btn.classList.toggle('is-active', isFav);
            btn.textContent = isFav ? '★' : '☆';
            btn.title = isFav ? 'Favorit entfernen' : 'Als Favorit markieren';
            btn.setAttribute('aria-label', btn.title);
        }

        if (isFav) {
            if (card.parentElement !== favGrid) {
                favGrid.appendChild(card);
            }
        } else {
            const originCat = card.dataset.originCat || '';
            const targetGrid = originCat
                ? document.querySelector(`.item-grid[data-cat="${CSS.escape(originCat)}"]`)
                : null;
            if (targetGrid && card.parentElement !== targetGrid) {
                insertCardBySortIndex(targetGrid, card);
            }
        }
    });

    favSection.style.display = favGrid.querySelector('.item-card') ? '' : 'none';
    filterItems();
}

function insertCardBySortIndex(grid, card) {
    const cardIndex = parseInt(card.dataset.sortIndex || '0', 10);
    const siblings = Array.from(grid.querySelectorAll('.item-card'));
    const before = siblings.find(function (s) {
        return parseInt(s.dataset.sortIndex || '0', 10) > cardIndex;
    });
    if (before) grid.insertBefore(card, before);
    else grid.appendChild(card);
}

// ── Warenkorb ─────────────────────────────────────────────────────────────────
function addToCart(cartKey) {
    const key = String(cartKey);
    const item = itemMap[key];
    if (!item) return;
    const qtyEl = document.getElementById('qty-' + key);
    const qty   = Math.max(1, parseInt(qtyEl ? qtyEl.value : '1') || 1);
    if (cart[key]) {
        cart[key].qty += qty;
    } else {
        cart[key] = { item, qty };
    }
    renderCart();
}

function changeQty(cartKey, delta) {
    const key = String(cartKey);
    if (!cart[key]) return;
    cart[key].qty = Math.max(1, cart[key].qty + delta);
    renderCart();
}

function removeFromCart(cartKey) {
    const key = String(cartKey);
    delete cart[key];
    renderCart();
}

function renderCart() {
    toggleBankFields();
    const container = document.getElementById('cart-items');
    const summary   = document.getElementById('cart-summary');
    const submitBtn = document.getElementById('btn-submit');
    const countEl   = document.getElementById('cart-count');

    const keys = Object.keys(cart);
    if (!keys.length) {
        container.innerHTML = '<div class="cart-empty" id="cart-empty">Noch keine Artikel</div>';
        summary.style.display = 'none';
        submitBtn.disabled = true;
        return;
    }

    summary.style.display = '';
    submitBtn.disabled = false;

    let html = '';
    let total = 0;
    keys.forEach(function (cartKey) {
        const { item, qty } = cart[cartKey];
        const keyAttr = escAttr(String(cartKey));
        total += qty;
        html += `<div class="cart-row">
            <div class="cr-name">${escHtml(item.name)}
                ${item.price ? '<span class="text-muted" style="font-size:.7rem;display:block">'
                    + (parseFloat(item.price) * qty).toFixed(2).replace('.', ',') + ' €</span>' : ''}
            </div>
            <div class="cr-qty">
                <button type="button" data-act="dec" data-key="${keyAttr}" title="−">−</button>
                <span>${qty}</span>
                <button type="button" data-act="inc" data-key="${keyAttr}" title="+">+</button>
            </div>
            <button type="button" class="btn btn-link btn-sm p-0 ms-1 text-danger" data-act="del" data-key="${keyAttr}"
                    title="Entfernen" style="font-size:.8rem">
                <i class="bi bi-x-lg"></i>
            </button>
        </div>`;
    });

    container.innerHTML = html;
    if (countEl) countEl.textContent = total;
}

// Mengen-/Lösch-Buttons im Warenkorb (Event-Delegation; der Container bleibt
// bestehen, während sein Inhalt bei jedem renderCart() neu aufgebaut wird).
(function () {
    const container = document.getElementById('cart-items');
    if (!container) return;
    container.addEventListener('click', function (e) {
        const btn = e.target.closest('button[data-act]');
        if (!btn || !container.contains(btn)) return;
        const key = btn.getAttribute('data-key');
        if (key === null) return;
        if (btn.dataset.act === 'inc')      changeQty(key, 1);
        else if (btn.dataset.act === 'dec') changeQty(key, -1);
        else if (btn.dataset.act === 'del') removeFromCart(key);
    });
})();

// ── CSV-Import ────────────────────────────────────────────────────────────────
let csvParsedRows = [];

function handleCsvDrop(e) {
    e.preventDefault();
    document.getElementById('csv-dropzone').style.borderColor = '#ced4da';
    const file = e.dataTransfer.files[0];
    if (file) handleCsvFile(file);
}

function handleCsvFile(file) {
    if (!file) return;
    const reader = new FileReader();
    reader.onload = function (e) {
        const text = e.target.result;
        const rows = parseCSV(text);
        csvParsedRows = validateCsvRows(rows);
        renderCsvPreview();
    };
    reader.readAsText(file, 'UTF-8');
}

function parseCSV(text) {
    // Remove BOM
    if (text.charCodeAt(0) === 0xFEFF) text = text.slice(1);
    const lines = text.split(/\r?\n/);
    const result = [];
    let headers = null;
    for (const line of lines) {
        if (!line.trim()) continue;
        const fields = parseCSVLine(line);
        if (!headers) {
            headers = fields.map(f => f.trim().toLowerCase().replace(/\s+/g, '_'));
            continue;
        }
        const row = {};
        headers.forEach(function (h, i) { row[h] = (fields[i] ?? '').trim(); });
        result.push(row);
    }
    return result;
}

function parseCSVLine(line) {
    const fields = [];
    let field = '', inQ = false;
    for (let i = 0; i < line.length; i++) {
        const c = line[i];
        if (inQ) {
            if (c === '"' && line[i + 1] === '"') { field += '"'; i++; }
            else if (c === '"') { inQ = false; }
            else { field += c; }
        } else {
            if (c === '"') { inQ = true; }
            else if (c === ',') { fields.push(field); field = ''; }
            else { field += c; }
        }
    }
    fields.push(field);
    return fields;
}

function validateCsvRows(rows) {
    return rows.map(function (row, idx) {
        const errors = [];
        if (!row.nachname) errors.push('Nachname fehlt');
        if (!row.artikel_id) {
            errors.push('artikel_id fehlt');
        } else {
            const item = ITEMS.find(it => it.item_id === row.artikel_id);
            if (!item) errors.push('Artikel „' + row.artikel_id + '" nicht gefunden');
            else { row._item = item; }
        }
        const menge = parseInt(row.menge || '1');
        if (isNaN(menge) || menge < 1) errors.push('Menge ungültig');
        row._errors = errors;
        row._valid  = errors.length === 0;
        row._rowNum = idx + 2;
        return row;
    });
}

function renderCsvPreview() {
    const preview = document.getElementById('csv-preview');
    const tbody   = document.getElementById('csv-tbody');
    const summary = document.getElementById('csv-summary');
    const errBadge = document.getElementById('csv-error-count');
    const importBtn = document.getElementById('csv-import-btn');

    preview.style.display = '';

    const total  = csvParsedRows.length;
    const valid  = csvParsedRows.filter(r => r._valid).length;
    const errors = total - valid;

    summary.textContent = total + ' Zeile' + (total !== 1 ? 'n' : '') + ' eingelesen — '
        + valid + ' gültig';
    if (errors > 0) {
        errBadge.textContent = errors + ' Fehler';
        errBadge.style.display = '';
    } else {
        errBadge.style.display = 'none';
    }
    importBtn.disabled = valid === 0;

    tbody.innerHTML = csvParsedRows.map(function (r) {
        const name  = [r.anrede, r.titel, r.vorname, r.nachname].filter(Boolean).join(' ');
        const item  = r._item ? r._item.name : (r.artikel_id || '—');
        const menge = parseInt(r.menge || '1') || 1;
        const zm    = r.zahlungsmethode || 'VORKASSE';
        const cls   = r._valid ? '' : 'table-danger';
        const icon  = r._valid
            ? '<i class="bi bi-check-circle-fill text-success"></i>'
            : '<i class="bi bi-x-circle-fill text-danger"></i>';
        return `<tr class="${cls}">
            <td>${icon}</td>
            <td>${escHtml(name || '—')}</td>
            <td>${escHtml(item)}</td>
            <td class="text-center">${menge}</td>
            <td><small>${escHtml((r.plz || '') + ' ' + (r.ort || ''))}</small></td>
            <td><small>${escHtml(r.email || '—')}</small></td>
            <td><small>${escHtml(zm)}</small></td>
            <td class="text-danger small">${escHtml(r._errors.join('; '))}</td>
        </tr>`;
    }).join('');
}

function clearCsv() {
    csvParsedRows = [];
    document.getElementById('csv-preview').style.display = 'none';
    document.getElementById('csv-file').value = '';
    document.getElementById('csv-import-result').innerHTML = '';
}

async function importCsvRows() {
    const valid = csvParsedRows.filter(r => r._valid);
    if (!valid.length) return;

    const btn = document.getElementById('csv-import-btn');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Importiere…';

    const payload = valid.map(function (r) {
        return {
            mnr:            r.mnr          || '',
            anrede:         r.anrede       || '',
            titel:          r.titel        || '',
            vorname:        r.vorname      || '',
            nachname:       r.nachname     || '',
            strasse:        r.strasse      || '',
            plz:            r.plz          || '',
            ort:            r.ort          || '',
            land:           r.land         || 'DE',
            email:          r.email        || '',
            zahlungsmethode: r.zahlungsmethode || 'VORKASSE',
            iban:           r.iban         || '',
            bic:            r.bic          || '',
            kontoinhaber:   r.kontoinhaber || '',
            bank:           r.bank         || '',
            artikel_id:     r.artikel_id,
            item_name:      r._item?.name  || r.artikel_id,
            price:          r._item?.price || 0,
            menge:          parseInt(r.menge || '1') || 1,
        };
    });

    const fd = new FormData();
    fd.append('csrf_token', CSRF);
    fd.append('rows', JSON.stringify(payload));

    try {
        const res  = await fetch(MANUAL_ORDER_ENDPOINT + '?action=import_csv_rows', { method: 'POST', body: fd });
        const data = await res.json().catch(() => null);
        const resultEl = document.getElementById('csv-import-result');
        if (data?.ok) {
            resultEl.innerHTML = `<div class="alert alert-success py-2 mb-0">
                <i class="bi bi-check-circle me-1"></i>
                <strong>${data.inserted} Zeile${data.inserted !== 1 ? 'n' : ''}</strong> erfolgreich in z2 geschrieben.
                ${data.errors?.length ? '<br><span class="text-warning small">' + data.errors.map(escHtml).join('<br>') + '</span>' : ''}
            </div>`;
            csvParsedRows = [];
            document.getElementById('csv-tbody').innerHTML = '';
            document.getElementById('csv-summary').textContent = 'Import abgeschlossen.';
        } else {
            resultEl.innerHTML = `<div class="alert alert-danger py-2 mb-0">
                <i class="bi bi-x-circle me-1"></i>${escHtml(data?.error || 'Unbekannter Fehler')}
            </div>`;
        }
    } catch (e) {
        document.getElementById('csv-import-result').innerHTML =
            `<div class="alert alert-danger py-2 mb-0">Netzwerkfehler: ${escHtml(e.message)}</div>`;
    } finally {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-send-fill me-1"></i>Importieren';
    }
}

function escHtml(str) {
    return (str || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
}
function escAttr(str) {
    return escHtml(str).replace(/"/g,'&quot;').replace(/'/g,'&#39;');
}

function newOrderReset() {
    sessionStorage.removeItem(MANUAL_ORDER_REQUEST_STORAGE);
    setField('f-identifikation', '');
    setField('f-anrede', '');
    setField('f-titel', '');
    setField('f-vorname', '');
    setField('f-nachname', '');
    setField('f-email', '');
    setField('f-strasse', '');
    setField('f-streetno', '');
    setField('f-plz', '');
    setField('f-ort', '');
    setField('f-land', 'DE');
    setField('f-iban', '');
    setField('f-bic', '');
    setField('f-kontoinhaber', '');
    setField('f-bank', '');
    setField('mnr-input', '');

    const mnrStatus = document.getElementById('mnr-status');
    if (mnrStatus) {
        mnrStatus.textContent = '';
        mnrStatus.className = 'text-muted small';
    }

    const vorkasse = document.getElementById('zm-vorkasse');
    if (vorkasse) vorkasse.checked = true;
    toggleBankFields();

    const sendConfirmation = document.getElementById('send-confirmation');
    if (sendConfirmation) sendConfirmation.checked = false;

    const search = document.getElementById('item-search');
    if (search) {
        search.value = '';
        filterItems();
    }

    document.querySelectorAll('.ic-qty').forEach(function (el) {
        el.value = '1';
    });

    Object.keys(cart).forEach(function (k) { delete cart[k]; });
    renderCart();

    const submitStatus = document.getElementById('submit-status');
    if (submitStatus) submitStatus.innerHTML = '';

    setBestellerAlert(false);
    addrLiveState.lastFingerprint = '';
    addrLiveState.data = null;
    renderAddrSuggestions(addrLiveInput(), null, false, '');

    const nachname = document.getElementById('f-nachname');
    if (nachname) nachname.focus();
}

function collectOrderAddress() {
    const street = (document.getElementById('f-strasse')?.value || '').trim();
    const streetNo = (document.getElementById('f-streetno')?.value || '').trim();
    const mergedStreet = [street, streetNo].filter(Boolean).join(' ').replace(/\s+/g, ' ').trim();
    return {
        address: mergedStreet,
        address2: '',
        postCode: (document.getElementById('f-plz')?.value || '').trim(),
        city: (document.getElementById('f-ort')?.value || '').trim(),
        regionCode: ((document.getElementById('f-land')?.value || 'DE').trim() || 'DE').toUpperCase(),
    };
}

function normalizeAddrValue(v) {
    return String(v || '').trim().replace(/\s+/g, ' ').toLowerCase();
}

function hasAddressContent(addr) {
    return [addr.address, addr.address2, addr.postCode, addr.city].some(v => String(v || '').trim() !== '');
}

function addressHasRelevantChanges(originalAddr, correctedAddr) {
    const fields = ['address', 'address2', 'postCode', 'city', 'regionCode'];
    return fields.some(function (key) {
        const o = normalizeAddrValue(originalAddr[key]);
        const c = normalizeAddrValue(correctedAddr[key]);
        return c !== '' && c !== o;
    });
}

function mergeAddressSelection(originalAddr, correctedAddr, useCorrected) {
    if (!useCorrected) return { ...originalAddr };
    const out = { ...originalAddr };
    ['address', 'address2', 'postCode', 'city', 'regionCode'].forEach(function (k) {
        const c = String(correctedAddr?.[k] || '').trim();
        if (c !== '') out[k] = c;
    });
    return out;
}

function renderAddressChoiceRows(originalAddr, correctedAddr) {
    const fields = [
        ['address', 'Strasse'],
        ['address2', 'Zusatz'],
        ['postCode', 'PLZ'],
        ['city', 'Ort'],
        ['regionCode', 'Land'],
    ];
    let html = '';
    fields.forEach(function (pair) {
        const key = pair[0];
        const label = pair[1];
        const o = String(originalAddr[key] || '').trim();
        const cRaw = String(correctedAddr?.[key] || '').trim();
        const c = cRaw !== '' ? cRaw : o;
        const changed = cRaw !== '' && normalizeAddrValue(o) !== normalizeAddrValue(cRaw);
        if (o === '' && c === '') return;
        html += `<tr class="${changed ? 'table-warning' : ''}">
            <th class="text-nowrap">${escHtml(label)}</th>
            <td>${escHtml(o || '—')}</td>
            <td>${changed ? '<strong>' + escHtml(c || '—') + '</strong>' : escHtml(c || '—')}</td>
        </tr>`;
    });
    return html;
}

function showAddressChoiceDialog(originalAddr, correctedAddr, data) {
    return new Promise(function (resolve) {
        const modalEl = document.getElementById('address-choice-modal');
        if (!modalEl || typeof bootstrap === 'undefined') {
            const useCorrected = confirm('Vorschlag aus der Adressdatenbank uebernehmen? Hausnummern sind nicht verifiziert.');
            resolve(useCorrected ? 'corrected' : 'original');
            return;
        }

        const tbody = document.getElementById('address-choice-body');
        const formattedEl = document.getElementById('address-choice-formatted');
        if (tbody) tbody.innerHTML = renderAddressChoiceRows(originalAddr, correctedAddr);

        const formatted = (data?.formattedAddress || '').trim();
        if (formattedEl) {
            if (formatted !== '') {
                formattedEl.style.display = '';
                formattedEl.innerHTML = '<i class="bi bi-database me-1"></i>Adressdatenbank: ' + escHtml(formatted);
            } else {
                formattedEl.style.display = 'none';
                formattedEl.textContent = '';
            }
        }

        const modal = bootstrap.Modal.getOrCreateInstance(modalEl, { backdrop: 'static', keyboard: false });
        const btnOrig = document.getElementById('btn-address-use-original');
        const btnCorr = document.getElementById('btn-address-use-corrected');

        let decided = false;
        const cleanup = function () {
            btnOrig?.removeEventListener('click', onOrig);
            btnCorr?.removeEventListener('click', onCorr);
            modalEl.removeEventListener('hidden.bs.modal', onHidden);
        };
        const finish = function (choice) {
            if (decided) return;
            decided = true;
            cleanup();
            modal.hide();
            resolve(choice);
        };
        const onOrig = function () { finish('original'); };
        const onCorr = function () { finish('corrected'); };
        const onHidden = function () {
            if (!decided) {
                decided = true;
                cleanup();
                resolve(null);
            }
        };

        btnOrig?.addEventListener('click', onOrig);
        btnCorr?.addEventListener('click', onCorr);
        modalEl.addEventListener('hidden.bs.modal', onHidden);
        modal.show();
    });
}

async function runAddressCheckBeforeSubmit() {
    const originalAddr = collectOrderAddress();
    if (!hasAddressContent(originalAddr)) {
        return { original: originalAddr, selected: originalAddr, choice: 'original', checked: false, reason: 'no-address' };
    }

    const body = new URLSearchParams();
    body.set('csrf_token', CSRF);
    body.set('address', originalAddr.address || '');
    body.set('address2', originalAddr.address2 || '');
    body.set('postCode', originalAddr.postCode || '');
    body.set('city', originalAddr.city || '');
    body.set('regionCode', originalAddr.regionCode || 'DE');
    body.set('member_id', document.getElementById('mnr-input')?.value.trim() || '');

    let data = null;
    try {
        const response = await fetch(MANUAL_ORDER_ENDPOINT + '?action=validate_address', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
            body,
            credentials: 'same-origin',
        });
        const text = await response.text();
        data = JSON.parse(text);
    } catch (err) {
        const proceed = confirm('Adresspruefung konnte nicht ausgefuehrt werden. Mit eingegebener Adresse fortfahren?');
        return proceed ? { original: originalAddr, selected: originalAddr, choice: 'original', checked: false, reason: 'check-failed' } : null;
    }

    if (!data?.ok) {
        const msg = data?.error ? '\n\n' + data.error : '';
        const proceed = confirm('Adresspruefung meldet einen Fehler.' + msg + '\n\nMit eingegebener Adresse fortfahren?');
        return proceed ? { original: originalAddr, selected: originalAddr, choice: 'original', checked: false, reason: 'api-error' } : null;
    }

    const corrected = data.corrected || {};
    if (data.hasIssues && data.status !== 'matched' && !addressHasRelevantChanges(originalAddr, corrected)) {
        if (!confirm((data.message || 'Adresse nicht eindeutig im Verzeichnis bestätigt.')
            + '\n\nHausnummern werden nicht auf Existenz geprüft. Mit der eingegebenen Adresse fortfahren?')) return null;
        return { original: originalAddr, selected: originalAddr, choice: 'original', checked: true, reason: data.status || 'unconfirmed' };
    }
    if (!addressHasRelevantChanges(originalAddr, corrected)) {
        return { original: originalAddr, selected: originalAddr, choice: 'original', checked: true, reason: 'no-change' };
    }

    const choice = await showAddressChoiceDialog(originalAddr, corrected, data);
    if (!choice) return null;

    const selected = mergeAddressSelection(originalAddr, corrected, choice === 'corrected');
    return { original: originalAddr, selected, choice, checked: true, reason: 'user-choice' };
}

// ── Bestellung absenden ───────────────────────────────────────────────────────
async function submitOrder() {
    const identField = document.getElementById('f-identifikation');
    if (identField && !identField.reportValidity()) return;
    const nachname = document.getElementById('f-nachname').value.trim();
    if (!nachname) {
        alert('Bitte mindestens den Nachnamen angeben.');
        document.getElementById('f-nachname').focus();
        return;
    }
    if (!Object.keys(cart).length) { alert('Warenkorb ist leer.'); return; }

    const btn = document.getElementById('btn-submit');
    const st  = document.getElementById('submit-status');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Pruefe Adresse…';
    st.innerHTML = '';

    const addrDecision = await runAddressCheckBeforeSubmit();
    if (!addrDecision) {
        st.innerHTML = '<div class="alert alert-secondary py-2 mb-0"><i class="bi bi-x-circle me-1"></i>Versand abgebrochen.</div>';
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-send-fill me-2"></i>Bestellung absenden';
        return;
    }

    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Uebermitteln…';

    const cartItems = Object.values(cart).map(function ({ item, qty }) {
        return { name: item.name, item_id: item.item_id, qty, price: item.price || 0 };
    });

    const hasPaidItems = cartItems.some(item => parseFloat(item.price) > 0);
    const zm = !MANUAL_ORDER_ADMIN && !hasPaidItems
        ? ''
        : (document.querySelector('input[name="zahlungsmethode"]:checked')?.value || 'VORKASSE');

    const fd = new FormData();
    // Keep the operation key across uncertain HTTP responses and reloads of this tab.
    let orderRequestKey=sessionStorage.getItem(MANUAL_ORDER_REQUEST_STORAGE);
    if (!orderRequestKey) {
        orderRequestKey=Array.from(crypto.getRandomValues(new Uint8Array(16)),v=>v.toString(16).padStart(2,'0')).join('');
        sessionStorage.setItem(MANUAL_ORDER_REQUEST_STORAGE,orderRequestKey);
    }
    fd.append('order_request_key',orderRequestKey);
    if (identField) fd.append('identifikation',identField.value.trim());
    fd.append('csrf_token',      CSRF);
    fd.append('cart',            JSON.stringify(cartItems));
    fd.append('zahlungsmethode', zm);
    fd.append('anrede',       document.getElementById('f-anrede').value);
    fd.append('titel',        document.getElementById('f-titel').value);
    fd.append('vorname',      document.getElementById('f-vorname').value);
    fd.append('nachname',     nachname);
    fd.append('adresszusatz', '');
    fd.append('strasse',      addrDecision.selected.address || '');
    fd.append('plz',          addrDecision.selected.postCode || '');
    fd.append('ort',          addrDecision.selected.city || '');
    fd.append('land',         addrDecision.selected.regionCode || 'DE');
    fd.append('email',        document.getElementById('f-email').value);
    fd.append('mnr',          document.getElementById('mnr-input').value);
    fd.append('iban',         document.getElementById('f-iban')?.value  || '');
    fd.append('bic',          document.getElementById('f-bic')?.value   || '');
    fd.append('kontoinhaber', document.getElementById('f-kontoinhaber')?.value || '');
    fd.append('bank',         document.getElementById('f-bank')?.value  || '');
    fd.append('send_confirmation', document.getElementById('send-confirmation')?.checked ? '1' : '0');

    try {
        const r    = await fetch(MANUAL_ORDER_ENDPOINT + '?action=submit_order', { method: 'POST', body: fd });
        const data = await r.json().catch(() => null);
        if (data?.ok) {
            sessionStorage.removeItem(MANUAL_ORDER_REQUEST_STORAGE);
            if (identField) identField.value = '';
            if (addrDecision.choice === 'corrected') {
                setField('f-strasse', addrDecision.selected.address || '');
                setField('f-streetno', '');
                setField('f-plz', addrDecision.selected.postCode || '');
                setField('f-ort', addrDecision.selected.city || '');
                setField('f-land', addrDecision.selected.regionCode || 'DE');
            }

            const addrInfo = addrDecision.choice === 'corrected'
                ? '<br><span class="text-info"><i class="bi bi-geo-alt me-1"></i>Verzeichnisvorschlag wurde uebernommen.</span>'
                : '';
            const addrChoiceLabel = addrDecision.choice === 'corrected' ? 'Adressdatenbank' : 'Eingabe (Original)';
            const addrTrace = '<br><span class="text-muted"><i class="bi bi-clipboard-check me-1"></i>Adressvariante: '
                + escHtml(addrChoiceLabel)
                + (addrDecision.choice === 'corrected'
                    ? ' -> ' + escHtml((addrDecision.original?.address || '')) + ' -> ' + escHtml((addrDecision.selected?.address || ''))
                    : '')
                + '</span>';

            let mailInfo = '';
            if (data.replayed) {
                mailInfo='<br>Bereits gespeicherter Auftrag wiederverwendet. Kein erneuter Mailversand; Mailprotokoll prüfen.';
            } else if (data.mail?.requested) {
                if (data.mail?.sent) {
                    mailInfo = `<br><span class="text-success"><i class="bi bi-envelope-check me-1"></i>Bestellbestaetigung wurde an ${escHtml(data.mail.recipient || '')} gesendet.</span>`;
                } else {
                    mailInfo = `<br><span class="text-warning"><i class="bi bi-envelope-exclamation me-1"></i>Bestellung gespeichert, aber Mail nicht gesendet: ${escHtml(data.mail?.error || 'Unbekannter Fehler')}</span>`;
                }
            }
            st.innerHTML = `<div class="alert alert-success py-2 mb-0">
                <i class="bi bi-check-circle me-1"></i>
                <strong>${data.inserted} Zeile${data.inserted !== 1 ? 'n' : ''}</strong> in z2 geschrieben.
                Kennung: <code>${escHtml(data.identifikation)}</code>
                ${addrInfo}
                ${addrTrace}
                ${mailInfo}
            </div>`;
            // Warenkorb leeren
            Object.keys(cart).forEach(k => delete cart[k]);
            renderCart();
        } else {
            st.innerHTML = `<div class="alert alert-danger py-2 mb-0">
                <i class="bi bi-x-circle me-1"></i>${escHtml(data?.error || 'Unbekannter Fehler')}
            </div>`;
            btn.disabled = false;
        }
    } catch (e) {
        st.innerHTML = `<div class="alert alert-danger py-2 mb-0">Netzwerkfehler: ${escHtml(e.message)}</div>`;
        btn.disabled = false;
    } finally {
        btn.innerHTML = '<i class="bi bi-send-fill me-2"></i>Bestellung absenden';
    }
}
</script>

<?php layoutEnd(); ?>
