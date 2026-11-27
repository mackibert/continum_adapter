<?php
declare(strict_types=1);
require_once __DIR__ . '/order_number_check.php';
require_once __DIR__ . '/shopping_z2x.php';

final class OrderMailRecovery
{
    public function __construct(
        private PDO $db,
        private string $mailDirectory = '/data/app/vhosts/adapter/mailservice/correspondence'
    ) {}

    private static function tableRows(string $html): array
    {
        $html = preg_replace('~<!--.*?-->|<(script|style)\b[^>]*>.*?</\1\s*>~is', '', $html);
        if ($html === null) throw new RuntimeException('Mail-HTML konnte nicht zerlegt werden.');
        // Tokenize markup with quoted attributes intact; never interpret or execute HTML.
        $pattern = '~<!--.*?-->|<![^>]*>|<\?[^>]*\?>|</?[a-zA-Z][a-zA-Z0-9:-]*(?:\s+(?:[^<>"\']|"[^"]*"|\'[^\']*\')*)?\s*/?>|[^<]+~s';
        if (preg_match_all($pattern, $html, $matches) === false || implode('', $matches[0]) !== $html) {
            throw new RuntimeException('Mail-HTML enthält nicht unterstützte oder unvollständige Tags.');
        }
        $tables = [];
        $stack = [];
        foreach ($matches[0] as $token) {
            if ($token[0] !== '<') {
                if ($stack) {
                    $index = count($stack) - 1;
                    if ($stack[$index]['cell'] !== null) $stack[$index]['text'] .= $token;
                }
                continue;
            }
            if (!preg_match('~^<(/?)([a-zA-Z][a-zA-Z0-9:-]*)\b~', $token, $tag)) continue;
            $name = strtolower($tag[2]);
            $closing = $tag[1] === '/';
            if (in_array($name, ['script','style','template'], true)) {
                throw new RuntimeException('Mail-HTML enthält nicht unterstützte Script-, Style- oder Template-Blöcke.');
            }
            if ($name === 'table' && !$closing) {
                if (count($stack) >= 30) throw new RuntimeException('Mailtabellen sind zu tief verschachtelt.');
                if ($stack) {
                    $index = count($stack) - 1;
                    if ($stack[$index]['cell'] === null) throw new RuntimeException('Verschachtelte Mailtabelle außerhalb einer Zelle.');
                    $stack[$index]['nested'] = true;
                }
                $stack[] = ['rows'=>[], 'row'=>null, 'cell'=>null, 'text'=>'', 'nested'=>false, 'skip'=>false];
                continue;
            }
            if (!in_array($name, ['table','tr','td','th'], true)) {
                if ($name === 'br' && $stack) $stack[count($stack)-1]['text'] .= ' ';
                continue;
            }
            if (!$stack) throw new RuntimeException('Mail-HTML enthält Tabellenbestandteile ohne Tabelle.');
            $index = count($stack) - 1;
            $frame = &$stack[$index];
            if ($name === 'table') {
                if ($frame['row'] !== null || $frame['cell'] !== null) throw new RuntimeException('Mailtabelle ist nicht vollständig geschlossen.');
                $tables[] = $frame['rows'];
                unset($frame);
                array_pop($stack);
                continue;
            }
            if ($name === 'tr') {
                if ($closing) {
                    if ($frame['row'] === null || $frame['cell'] !== null) throw new RuntimeException('Mailzeile ist nicht vollständig geschlossen.');
                    $frame['rows'][] = $frame['skip'] ? null : $frame['row'];
                    $frame['row'] = null;
                } else {
                    if ($frame['row'] !== null) throw new RuntimeException('Mailzeilen sind uneindeutig verschachtelt.');
                    $frame['row'] = [];
                    $frame['skip'] = false;
                }
            } elseif (!$closing) {
                if ($frame['row'] === null || $frame['cell'] !== null) throw new RuntimeException('Mailzellen sind uneindeutig verschachtelt.');
                if (preg_match('/\b(?:colspan|rowspan)\s*=/i', $token)) throw new RuntimeException('Zusammengefasste Mailzellen werden nicht unterstützt.');
                $frame['cell'] = $name;
                $frame['text'] = '';
                $frame['nested'] = false;
            } else {
                if ($frame['cell'] !== $name) throw new RuntimeException('Mailzelle ist nicht korrekt geschlossen.');
                $text = html_entity_decode($frame['text'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $text = preg_replace('/\s+/u', ' ', $text);
                if ($text === null) throw new RuntimeException('Mail enthält ungültigen UTF-8-Text.');
                $frame['row'][] = trim($text);
                $frame['skip'] = $frame['skip'] || $frame['nested'];
                $frame['cell'] = null;
            }
            unset($frame);
        }
        if ($stack) throw new RuntimeException('Mail-HTML enthält unvollständige Tabellen.');
        return $tables;
    }

    public static function parse(array $mail, string $number, bool $fileSource = false): array
    {
        $html = trim((string)$mail['content']);
        if (filter_var($html, FILTER_VALIDATE_URL)) throw new RuntimeException('Mail speichert nur eine externe Inhalts-URL, keinen rekonstruierbaren Mailtext.');
        if (strlen($html) > 2000000) throw new RuntimeException('Mailinhalt ist zu groß.');
        $references = orderNumberCheckParse((string)$mail['subject'] . ' ' . $html);
        if ($references !== [$number]) throw new RuntimeException('Mail ist nicht eindeutig genau dieser Bestellung zugeordnet.');
        $tables = self::tableRows($html);
        $fields = [];
        $lines = [];
        $labels = ['vorname'=>'vorname','nachname'=>'nachname','e-mail'=>'email','e-mail-adresse'=>'email',
            'straße'=>'strasse','strasse'=>'strasse','plz'=>'plz','ort'=>'ort','land'=>'land',
            'anrede'=>'anrede','titel'=>'titel','zahlungsmethode'=>'zahlungsmethode',
            'iban'=>'konto','kontoinhaber'=>'kontoinhaber','bic'=>'blz'];
        foreach ($tables as $table) {
            foreach ($table as $cells) {
                if ($cells !== null && count($cells) === 2) {
                    $label = mb_strtolower(rtrim($cells[0], ': '));
                    if (isset($labels[$label])) {
                        $key = $labels[$label];
                        if (isset($fields[$key]) && $fields[$key] !== $cells[1]) throw new RuntimeException('Widersprüchliches Mailfeld: ' . $key);
                        $fields[$key] = $cells[1];
                    }
                }
            }
        }
        foreach ($tables as $table) {
            $headers = null;
            foreach ($table as $cells) {
                if ($cells === null) {
                    if ($headers !== null) throw new RuntimeException('Verschachtelte Artikelzeilen sind nicht eindeutig auswertbar.');
                    continue;
                }
                $normalized = array_map(static fn(string $s): string => mb_strtolower(rtrim($s, ': ')), $cells);
                if (in_array('artikelnummer', $normalized, true) && in_array('menge', $normalized, true)
                    && in_array('positionsbetrag', $normalized, true) && in_array('artikel', $normalized, true)) {
                    if (count(array_unique($normalized)) !== count($normalized)) throw new RuntimeException('Artikeltabelle enthält doppelte Spaltenüberschriften.');
                    $headers = array_flip($normalized); continue;
                }
                if ($headers === null || !$cells) continue;
                foreach (['artikelnummer','artikel','menge','positionsbetrag'] as $key) {
                    if (!isset($cells[$headers[$key]])) throw new RuntimeException('Unvollständige Artikelzeile.');
                }
                $qty = filter_var($cells[$headers['menge']], FILTER_VALIDATE_INT);
                $amount = str_replace([' €','€'], '', $cells[$headers['positionsbetrag']]);
                if (preg_match('/^[0-9]+,[0-9]{2}$/D', $amount)) $amount = str_replace(',', '.', $amount);
                if ($qty === false || $qty < 1 || $qty > 10000 || !preg_match('/^[0-9]+(?:\.[0-9]{1,2})?$/D', $amount)
                    || (float)$amount > 999999999.99) throw new RuntimeException('Menge oder ausdrücklich ausgewiesener Positionsbetrag ist ungültig.');
                $lines[] = ['mediumcodierung'=>$cells[$headers['artikelnummer']], 'medium'=>$cells[$headers['artikel']],
                    'anzahlprivate'=>$qty, 'betrag'=>round((float)$amount,2)];
            }
        }
        foreach (['vorname','nachname','email','strasse','plz','ort','land','zahlungsmethode'] as $key) {
            if (empty($fields[$key])) throw new RuntimeException('Mail nicht vollständig eindeutig rekonstruierbar: explizites Feld fehlt: ' . $key);
        }
        if (!filter_var($fields['email'], FILTER_VALIDATE_EMAIL)
            || (!$fileSource && strcasecmp(trim((string)$mail['address']), $fields['email']) !== 0)) {
            throw new RuntimeException('Mail-Empfänger und ausdrückliche Besteller-E-Mail stimmen nicht überein.');
        }
        $mode = mb_strtolower($fields['zahlungsmethode']);
        [$prefix, $payment] = match ($mode) {
            'vorkasse'=>['V','VORKASSE'], 'lastschrift','lastdeb'=>['E','LASTDEB'],
            'rechnung'=>['B','RECHNUNG'], 'kostenfrei'=>['B','kostenfrei'],
            default=>throw new RuntimeException('Zahlungsmethode der Mail ist nicht eindeutig unterstützt.'),
        };
        if (!str_starts_with($number, $prefix . '2020-')) throw new RuntimeException('Präfix und Mail-Zahlungsmethode widersprechen sich.');
        if (!$lines || count($lines) > 100) throw new RuntimeException('Keine eindeutige Artikeltabelle mit Artikelnummer, Artikel, Menge und Positionsbetrag (maximal 100 Positionen).');
        if ($payment === 'LASTDEB' && (empty($fields['konto']) || empty($fields['kontoinhaber']))) throw new RuntimeException('Lastschrift-Mail enthält keine vollständigen Bankdaten.');
        $rows = [];
        foreach ($lines as $line) {
            if ($line['medium'] === '' || $line['mediumcodierung'] === '') throw new RuntimeException('Artikelname oder Artikelnummer fehlt.');
            $row = array_replace(array_fill_keys(ShoppingZ2X::TEXT_FIELDS, ''), $fields, $line,
                ['identifikation'=>$number, 'zahlungsmethode'=>$payment]);
            if ($payment !== 'LASTDEB') foreach (['konto','kontoinhaber','blz'] as $key) $row[$key] = '';
            foreach ($row as $value) if (is_string($value) && mb_strlen($value) > 255) throw new RuntimeException('Mailfeld überschreitet z2-Feldgrenze.');
            foreach (['plz_alt'=>10,'ort_alt'=>128,'land_alt'=>128] as $key=>$length) {
                if (mb_strlen($row[$key]) > $length) throw new RuntimeException('Adressfeld überschreitet z2-Feldgrenze.');
            }
            $rows[] = $row;
        }
        return $rows;
    }

    private function readFile(string $file): string
    {
        if (!preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\.html$/iD', $file)) {
            throw new RuntimeException('Ungültiger UUID-Maildateiname.');
        }
        $directory = realpath($this->mailDirectory);
        $path = $directory === false ? false : realpath($directory . '/' . $file);
        if ($path === false || dirname($path) !== $directory || !is_file($path) || !is_readable($path)) {
            throw new RuntimeException('Maildatei fehlt oder ist nicht lesbar im konfigurierten Mailverzeichnis: ' . $file);
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) throw new RuntimeException('Maildatei konnte nicht geöffnet werden: ' . $file);
        try {
            $content = stream_get_contents($handle, 2000001);
            if ($content === false || strlen($content) > 2000000) throw new RuntimeException('Maildatei nicht lesbar oder größer als 2 MB: ' . $file);
            return $content;
        } finally { fclose($handle); }
    }

    private function filePlan(string $number, array $files): array
    {
        if (count($files) !== 1) throw new RuntimeException('Konflikt: mehrere Maildateien für ' . $number . '. Keine automatische Rekonstruktion.');
        $content = $this->readFile($files[0]);
        $rows = self::parse(['content'=>$content,'subject'=>'','address'=>''], $number, true);
        return ['identifikation'=>$number,'rows'=>$rows,'source_ids'=>[],'source_files'=>$files,
            'preview'=>['sum'=>array_sum(array_column($rows,'betrag'))],
            'fingerprint'=>hash('sha256',json_encode([$number,$files,$content,$rows],JSON_THROW_ON_ERROR))];
    }

    public function plan(string $number, array $files = []): array
    {
        if (orderNumberCheckParse($number) !== [$number]) throw new RuntimeException('Ungültige Bestellnummer.');
        if (orderNumberCheck($this->db, [$number])[0]['positions'] > 0) throw new RuntimeException('Bestellung bereits in z2 vorhanden.');
        if ($files) return $this->filePlan($number, $files);
        $suffix = substr($number, strrpos($number,'-')+1);
        $query = $this->db->prepare("SELECT id,address,subject,content,`timestamp` FROM mailer
            WHERE LOWER(subject) LIKE '%bestell%' AND (content LIKE ? OR subject LIKE ?) ORDER BY id DESC LIMIT 101"
            . ($this->db->inTransaction() ? ' FOR UPDATE' : ''));
        $query->execute(['%' . $suffix . '%','%' . $suffix . '%']);
        $mails = $query->fetchAll(PDO::FETCH_ASSOC);
        if (count($mails)>100) throw new RuntimeException('Zu viele Mailkandidaten; keine sichere vollständige Prüfung.');
        $variants = [];
        $failures = [];
        $sources = [];
        foreach ($mails as $mail) {
            try {
                $references = orderNumberCheckParse($mail['subject'].' '.$mail['content']);
            } catch (InvalidArgumentException $error) {
                continue;
            }
            if (!in_array($number, $references, true)) continue;
            try {
                $rows = self::parse($mail,$number);
                $variants[hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR))] = $rows;
                $sources[] = $mail;
            } catch (InvalidArgumentException|RuntimeException $error) {
                $failures[] = 'Mail #' . $mail['id'] . ': ' . $error->getMessage();
            }
        }
        if (count($variants)!==1 || $failures) throw new RuntimeException('Mailrekonstruktion nicht eindeutig vollständig. '
            . implode(' ', $failures) . (count($variants)>1 ? ' Widersprüchliche Mailinhalte.' : (!$variants ? ' Keine vollständige Bestellmail gefunden.' : '')));
        $rows = array_values($variants)[0];
        return ['identifikation'=>$number,'rows'=>$rows,'source_ids'=>array_column($sources,'id'),'source_files'=>[],
            'preview'=>['sum'=>array_sum(array_column($rows,'betrag'))],
            'fingerprint'=>hash('sha256',json_encode([$sources,$rows],JSON_THROW_ON_ERROR))];
    }

    public function create(string $number,string $fingerprint,string $actor,array $files = []): void
    {
        $this->db->exec("CREATE TABLE IF NOT EXISTS order_mail_recovery(
            id BIGINT AUTO_INCREMENT PRIMARY KEY,identifikation VARCHAR(255) NOT NULL UNIQUE,
            source_mail_ids TEXT NOT NULL,source_files TEXT NULL,actor VARCHAR(255) NOT NULL,z2_ids TEXT NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        if (!$this->db->query("SHOW COLUMNS FROM order_mail_recovery LIKE 'source_files'")->fetch()) {
            $this->db->exec('ALTER TABLE order_mail_recovery ADD COLUMN source_files TEXT NULL');
        }
        $lock = 'mail-recover:' . substr(hash('sha256',(string)$this->db->query('SELECT DATABASE()')->fetchColumn().$number),0,48);
        $stmt = $this->db->prepare('SELECT GET_LOCK(?,0)'); $stmt->execute([$lock]);
        if ((int)$stmt->fetchColumn()!==1) throw new RuntimeException('Bestellung wird gerade rekonstruiert.');
        try {
            $tables = $files ? "'z2','order_mail_recovery'" : "'z2','mailer','order_mail_recovery'";
            $engines = $this->db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($tables)")->fetchAll(PDO::FETCH_COLUMN);
            if (count($engines)!==($files ? 2 : 3) || array_filter($engines,static fn(string $engine):bool=>strcasecmp($engine,'InnoDB')!==0)) throw new RuntimeException('Mailrekonstruktion benötigt InnoDB für z2, Datenbank-Mailquelle und Beleg.');
            $this->db->beginTransaction();
            // Lock target range and mail sources before revalidating the approved plan.
            $parts = explode('-',$number,2);
            $stmt = $this->db->prepare('SELECT id FROM z2 WHERE TRIM(identifikation) REGEXP ? FOR UPDATE');
            $stmt->execute(['^'.$parts[0].'-0*'.$parts[1].'$']);
            if ($stmt->fetchColumn()!==false) throw new RuntimeException('Bestellung inzwischen vorhanden.');
            $plan = $this->plan($number, $files);
            $ids = $plan['source_ids'];
            if ($ids) {
                $stmt = $this->db->prepare('SELECT id FROM mailer WHERE id IN ('.implode(',',array_fill(0,count($ids),'?')).') FOR UPDATE');
                $stmt->execute($ids); $stmt->fetchAll();
            }
            $plan = $this->plan($number, $files);
            if (!hash_equals($fingerprint,$plan['fingerprint'])) throw new RuntimeException('Mailinhalt geändert. Neue Vorschau erforderlich.');
            $created = [];
            foreach ($plan['rows'] as $row) {
                $this->db->prepare('INSERT INTO z2 (`timestamp`,`'.implode('`,`',array_keys($row)).'`) VALUES(NOW(),'.implode(',',array_fill(0,count($row),'?')).')')->execute(array_values($row));
                $created[] = (int)$this->db->lastInsertId();
            }
            if ($files && !hash_equals($fingerprint, $this->filePlan($number, $files)['fingerprint'])) {
                throw new RuntimeException('Maildatei während der Anlage geändert. Neue Vorschau erforderlich.');
            }
            $this->db->prepare('INSERT INTO order_mail_recovery(identifikation,source_mail_ids,source_files,actor,z2_ids) VALUES(?,?,?,?,?)')
                ->execute([$number,json_encode($ids,JSON_THROW_ON_ERROR),json_encode($files,JSON_THROW_ON_ERROR),mb_substr($actor,0,255),json_encode($created,JSON_THROW_ON_ERROR)]);
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        } finally { $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]); }
    }
}
