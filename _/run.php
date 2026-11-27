<?php
header('Content-Type: text/plain; charset=UTF-8');

// Sicherstellen, dass 'script' übergeben wurde
if (empty($_GET['script'])) {
    http_response_code(400);
    exit("Fehler: Der 'script'-Parameter fehlt.\n");
}
echo var_dump($_GET);
$script = $_GET['script'];
$realScriptPath = realpath($script);

echo escapeshellarg($realScriptPath);

// Grundbefehl vorbereiten
$command = escapeshellcmd('php') . ' ' . escapeshellarg($realScriptPath);
echo "\n--- Auszuführender Befehl ---\n$command\n\n";

// Optionale Parameter in der Reihenfolge Modus, Datum, Extra
$optionalArgs = [];

// Modus
if (!empty($_GET['mode'])) {
    $optionalArgs[] = escapeshellarg($_GET['mode']);
}

// Datum
if (!empty($_GET['datum'])) {
    $optionalArgs[] = escapeshellarg($_GET['datum']);
}

// Extra
if (!empty($_GET['extra'])) {
    $optionalArgs[] = escapeshellarg($_GET['extra']);
}

// Argumente anhängen
if (!empty($optionalArgs)) {
    $command .= ' ' . implode(' ', $optionalArgs);
}

// Debug-Ausgabe
echo "Starte Skript:\n$command\n\n";

// Skript ausführen
$output = [];
$returnVar = 0;
exec($command, $output, $returnVar);

// Ergebnis anzeigen
if ($returnVar !== 0) {
    http_response_code(500);
    echo "Fehler beim Ausführen des Skripts.\n";
} else {
    echo "Skript erfolgreich ausgeführt.\n";
}

echo "--- Ausgabe des Skripts ---\n";
echo implode("\n", $output);
?>
