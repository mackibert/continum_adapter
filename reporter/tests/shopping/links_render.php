<?php
function e($value): string {return htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');}
function csrfToken(): string {return 'fixture-csrf';}
function layoutEnd(): void {}
$now=new DateTimeImmutable('2026-10-20 12:00:00',new DateTimeZone('Europe/Berlin'));
$source=file_get_contents(__DIR__.'/../../shopping_verbindungen.php');
$start=strpos($source,'<link rel="stylesheet"');
ob_start();eval('?>'.substr($source,$start));$html=ob_get_clean();
file_put_contents('/tmp/shopping-links.html','<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><style>body{font-family:Arial;margin:20px}[hidden]{display:none!important}</style></head><body>'.$html.'</body></html>');
echo "Synthetic connection view rendered.\n";
