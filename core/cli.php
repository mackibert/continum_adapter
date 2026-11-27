<?php
declare(strict_types=1);

/**
 * cli.php — Kommandozeilen-Frontend des konsolidierten Mailers.
 *
 * Beispiele:
 *   php core/cli.php --to=me@example.com --subject="Hallo" --html="<p>Hi</p>" --source=cli:test --dry-run
 *   php core/cli.php --to=me@example.com --subject="Willkommen" --template=spende --placeholder=NACHNAME=Muster
 *
 * Optionen:
 *   --to=            Empfänger (Pflicht)
 *   --subject=       Betreff (Pflicht)
 *   --html=          HTML-Body            (ODER --template=)
 *   --template=      Template-Name
 *   --placeholder=KEY=VALUE   (mehrfach)
 *   --bcc=           BCC (kommagetrennt)
 *   --profile=       DHS|DSHF|IONOS       (sonst Auto)
 *   --source=        Quelle fürs Logging  (Default cli:manual)
 *   --exempt         Doubletten erlauben
 *   --dry-run        nur protokollieren, nicht senden
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Nur CLI.\n");
}

require_once __DIR__ . '/mailer_bootstrap.php';

$opts         = [];
$placeholders = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--placeholder=([A-Za-z0-9_]+)=(.*)$/s', $arg, $m)) {
        $placeholders[$m[1]] = $m[2];
    } elseif (preg_match('/^--([a-z-]+)=(.*)$/s', $arg, $m)) {
        $opts[$m[1]] = $m[2];
    } elseif (preg_match('/^--([a-z-]+)$/', $arg, $m)) {
        $opts[$m[1]] = true;
    }
}

if (empty($opts['to']) || empty($opts['subject'])) {
    fwrite(STDERR, "Fehlt: --to und --subject sind Pflicht.\n");
    exit(2);
}

$result = DhsMailer::send([
    'to'           => $opts['to'],
    'subject'      => $opts['subject'],
    'html'         => $opts['html'] ?? '',
    'template'     => $opts['template'] ?? '',
    'placeholders' => $placeholders,
    'bcc'          => $opts['bcc'] ?? '',
    'profile'      => $opts['profile'] ?? '',
    'source'       => $opts['source'] ?? 'cli:manual',
    'exempt'       => isset($opts['exempt']),
    'dry_run'      => isset($opts['dry-run']),
    'triggered_by' => 'cli:' . (getenv('USER') ?: 'system'),
]);

echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
exit($result['ok'] ? 0 : 1);
