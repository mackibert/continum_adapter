<?php
declare(strict_types=1);
require_once __DIR__.'/config.php';
requireModule('bestellungen');
require_once __DIR__.'/layout.php';
require_once __DIR__.'/mailer_status.php';
require_once __DIR__.'/lib/order_mails.php';
header('Cache-Control: no-store');

$filter=['q'=>'','from'=>'','to'=>'']; $error=null; $result=null; $mail=null;
$id=filter_var($_GET['id']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
$page=filter_var($_GET['page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$compare=($_GET['view']??'')==='compare';
try {
    if ($id===false || $page===false) throw new InvalidArgumentException('Ungültige Mail-ID oder Seitennummer.');
    $filter=orderMailsFilter($_GET);
    $db=getDb();
    $result=$compare?orderMailsCompare($db,$filter,$page):orderMailsList($db,$filter,$page);
    if ($id>0) {
        $mail=orderMailsGet($db,$id);
        if (!$mail) { http_response_code(404); $error='Bestell-E-Mail nicht gefunden.'; }
    }
} catch (InvalidArgumentException $e) {
    http_response_code(400); $error=$e->getMessage();
} catch (PDOException $e) {
    error_log('Order mail listing failed: SQLSTATE '.$e->getCode());
    http_response_code(503); $error='Bestell-E-Mails konnten nicht geladen werden. Bitte das Datenbank-/PHP-Fehlerprotokoll prüfen.';
}
function orderMailsUrl(array $params=[]): string
{
    global $filter,$result,$compare;
    return 'bestell_mails.php?'.http_build_query([...$filter,'view'=>$compare?'compare':'mails','page'=>$result['page']??1,...$params]);
}
layoutStart('Bestell-E-Mails','bestell_mails','bestellungen');
?>
<h1 class="h4">Bestell-E-Mails</h1>
<nav class="nav nav-pills gap-2 mb-3">
    <a class="nav-link <?= !$compare?'active':'' ?>" href="bestell_mails.php">Mail-Protokoll</a>
    <a class="nav-link <?= $compare?'active':'' ?>" href="bestell_mails.php?view=compare">Bestellungen ↔ E-Mails</a>
</nav>
<p class="text-muted">Bestellbezogene Mailer-Einträge (Betreff enthält „bestell“), einschließlich protokollierter Fehlversuche.
    Eine SMTP-Annahme ist kein Zustellnachweis. Auf dieser Seite werden keine E-Mails versendet.</p>
<form method="get" class="row g-3 align-items-end mb-4">
    <input type="hidden" name="view" value="<?= $compare?'compare':'mails' ?>">
    <div class="col-md-5"><label class="form-label" for="om-q"><?= $compare?'Bestellnummer oder Besteller-E-Mail':'Empfänger, Betreff oder Mailinhalt (z. B. Bestellnummer)' ?></label>
        <input id="om-q" name="q" class="form-control" maxlength="255" value="<?= e($filter['q']) ?>"></div>
    <div class="col-md-2"><label class="form-label" for="om-from">Von</label>
        <input id="om-from" name="from" type="date" class="form-control" value="<?= e($filter['from']) ?>"></div>
    <div class="col-md-2"><label class="form-label" for="om-to">Bis (einschließlich)</label>
        <input id="om-to" name="to" type="date" class="form-control" value="<?= e($filter['to']) ?>"></div>
    <div class="col-md-3 d-flex gap-2"><button class="btn btn-primary">Suchen</button><a class="btn btn-outline-secondary" href="bestell_mails.php<?= $compare?'?view=compare':'' ?>">Zurücksetzen</a></div>
    <div class="col-12 small text-muted">Ohne Datumsfilter: gesamter Bestand. Datumsangaben beziehen sich auf <?= $compare?'Bestellungen (z2)':'Mail-Einträge' ?> in Datenbankzeit.</div>
    <?php if (!$compare): ?><div class="col-12 small text-muted">Die Suche findet auch Teile einer Bestellnummer im gespeicherten Mailinhalt. Nur verlinkte externe Mailtexte werden nicht durchsucht.</div><?php endif; ?>
</form>
<?php if ($error!==null): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if ($mail): ?>
<section class="card mb-4" aria-label="Mailansicht">
    <div class="card-header d-flex justify-content-between gap-2"><strong><?= e(fixMojibake((string)$mail['subject'])) ?></strong>
        <a href="<?= e(orderMailsUrl()) ?>" class="btn btn-sm btn-outline-secondary">Ansicht schließen</a></div>
    <div class="card-body">
        <dl class="row"><dt class="col-sm-2">Mail-ID / Zeitpunkt</dt><dd class="col-sm-10"><?= (int)$mail['id'] ?> · <?= e((string)$mail['timestamp']) ?></dd>
            <dt class="col-sm-2">Empfänger</dt><dd class="col-sm-10"><?= e((string)$mail['address']) ?></dd></dl>
        <?php $raw=trim((string)$mail['content']); ?>
        <?php if (filter_var($raw,FILTER_VALIDATE_URL) && in_array(strtolower((string)parse_url($raw,PHP_URL_SCHEME)),['http','https'],true)): ?>
            <div class="alert alert-info">Dieser Eintrag speichert nur eine Inhalts-URL, keinen Mailtext.
                Sie wird zum Schutz vor externen Zugriffen nicht automatisch geladen.</div>
            <a href="<?= e($raw) ?>" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer">Gespeicherte Inhalts-URL öffnen</a>
        <?php elseif ($raw===''): ?>
            <p class="text-muted">Kein Mailinhalt gespeichert.</p>
        <?php else: ?>
            <p class="small text-muted">Geschützte Vorschau: Skripte, externe Bilder und Formulare sind deaktiviert.</p>
            <iframe title="Inhalt der Bestell-E-Mail" sandbox="" referrerpolicy="no-referrer"
                style="width:100%;height:65vh;border:1px solid #dee2e6;border-radius:6px"
                srcdoc="<?= e(orderMailDocument(fixMojibake($raw))) ?>"></iframe>
        <?php endif; ?>
        <details class="mt-3"><summary>SMTP-Protokoll und Annahmestatus</summary>
            <?php $trace=mailerSmtpTrace($mail['smtp_response']??null); ?>
            <?php if (!$trace): ?><p class="text-muted">Kein auswertbarer SMTP-Nachweis gespeichert.</p><?php endif; ?>
            <?php foreach ($trace as $entry): ?><p class="small mt-2"><?= e((string)($entry['recipient']??'')) ?> ·
                <?= e(match ($entry['status']) {
                    'accepted'=>'Vom SMTP-Server angenommen; Zustellung unbekannt',
                    'failed'=>'SMTP-Fehler', default=>'Annahmestatus unklar',
                }) ?></p><?php endforeach; ?>
            <pre class="small border rounded p-2" style="white-space:pre-wrap;max-height:300px;overflow:auto"><?= e((string)($mail['smtp_response']??'')) ?></pre>
        </details>
    </div>
</section>
<?php endif; ?>
<?php if ($result!==null && $compare): ?>
<div class="alert alert-info small">Direkte Referenz: vollständige Bestellnummer im gespeicherten Betreff oder Mailtext.
    Mögliche Zuordnung: gleiche Empfängeradresse innerhalb von ±24 Stunden einer Bestellposition, ohne andere explizite Bestellnummer.
    Dies ist kein sicherer Bestellnachweis. Externe Mailinhalte werden nicht geladen.
    Auch eine direkt referenzierte Mail bestätigt keine vollständigen Artikel oder Mengen.</div>
<div class="card"><div class="card-header"><?= number_format($result['total'],0,',','.') ?> Bestellungen</div>
<div class="table-responsive"><table class="table mb-0"><thead><tr><th>Bestellung</th><th>Besteller / Zeitpunkte</th><th>Mail-Abgleich / SMTP</th></tr></thead><tbody>
<?php foreach ($result['rows'] as $order): ?><tr>
    <td><a href="bestellungen.php?action=view&amp;id=<?= (int)$order['id'] ?>"><?= e($order['identifikation']) ?></a><div class="small"><?= $order['positions'] ?> z2-Positionen</div></td>
    <td><?= e(implode(', ',$order['emails'])) ?><div class="small text-muted"><?= e(implode(', ',$order['times'])) ?></div></td>
    <td>
    <?php if ($order['truncated']): ?><div class="alert alert-warning small">Mehr als 200 Mail-Kandidaten: Ergebnis unvollständig; fehlende Treffer sind kein belastbarer Nachweis.</div><?php endif; ?>
    <?php if (!$order['matches']): ?><span class="badge text-bg-secondary"><?= $order['truncated']?'Kein Treffer im geprüften Ausschnitt':'Kein passender Mail-Eintrag gefunden' ?></span><?php endif; ?>
    <?php foreach ($order['matches'] as $match): ?>
        <div class="mb-3"><span class="badge <?= $match['match']==='reference'?'text-bg-success':'text-bg-warning' ?>"><?= $match['match']==='reference'?'Bestellnummer referenziert':'Nur mögliche Zuordnung (Adresse/Zeit)' ?></span>
            <?php if (!$match['same_email']): ?><span class="badge text-bg-warning">Empfänger weicht ab</span><?php endif; ?>
            <div><a href="<?= e(orderMailsUrl(['id'=>$match['id']])) ?>">Mail #<?= (int)$match['id'] ?> ansehen</a> · <?= e((string)$match['timestamp']) ?></div>
            <div class="small"><?= e(fixMojibake((string)$match['subject'])) ?> · <?= e((string)$match['address']) ?></div>
            <div class="small"><?= e($match['smtp']) ?></div>
        </div>
    <?php endforeach; ?>
    </td></tr>
<?php endforeach; ?>
<?php if (!$result['rows']): ?><tr><td colspan="3" class="text-muted p-4">Keine Bestellungen für diese Filter gefunden.</td></tr><?php endif; ?>
</tbody></table></div></div>
<?php elseif ($result!==null): ?>
<div class="card"><div class="card-header"><?= number_format($result['total'],0,',','.') ?> Bestell-E-Mails</div>
    <div class="table-responsive"><table class="table table-hover mb-0"><thead><tr><th>ID</th><th>Zeitpunkt</th><th>Empfänger</th><th>Betreff</th><th></th></tr></thead><tbody>
        <?php foreach ($result['rows'] as $row): ?><tr>
            <td><?= (int)$row['id'] ?></td><td class="text-nowrap"><?= e((string)$row['timestamp']) ?></td>
            <td style="overflow-wrap:anywhere"><?= e((string)$row['address']) ?></td>
            <td><?= e(fixMojibake((string)$row['subject'])) ?></td>
            <td><a class="btn btn-sm btn-outline-primary" href="<?= e(orderMailsUrl(['id'=>$row['id']])) ?>">Mail ansehen</a></td>
        </tr><?php endforeach; ?>
        <?php if (!$result['rows']): ?><tr><td colspan="5" class="text-center text-muted p-4">Keine Bestell-E-Mails für diese Filter gefunden.</td></tr><?php endif; ?>
    </tbody></table></div>
</div>
<?php endif; if ($result!==null): ?>
<nav class="d-flex gap-3 align-items-center mt-3" aria-label="Ergebnisseiten">
    <?php if ($result['page']>1): ?><a class="btn btn-outline-secondary" href="<?= e(orderMailsUrl(['page'=>$result['page']-1])) ?>">Zurück</a><?php endif; ?>
    <span>Seite <?= $result['page'] ?> von <?= $result['pages'] ?> · <?= $compare?25:50 ?> Einträge pro Seite</span>
    <?php if ($result['page']<$result['pages']): ?><a class="btn btn-outline-secondary" href="<?= e(orderMailsUrl(['page'=>$result['page']+1])) ?>">Weiter</a><?php endif; ?>
</nav>
<?php endif; layoutEnd(); ?>
