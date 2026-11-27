<?php
/**
 * Konfiguration: .env-Parser, Datenbankverbindung, Session-Handling
 */

// Session starten
session_start();

// .env Datei parsen
function loadEnv(string $path): array {
    $env = [];
    if (!file_exists($path)) {
        die('<div style="color:red;font-family:sans-serif;padding:2rem;">Fehler: .env Datei nicht gefunden unter: ' . htmlspecialchars($path) . '</div>');
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        if (strpos($line, '=') === false) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value);
        // Anführungszeichen entfernen
        if ((str_starts_with($value, '"') && str_ends_with($value, '"')) ||
            (str_starts_with($value, "'") && str_ends_with($value, "'"))) {
            $value = substr($value, 1, -1);
        }
        $env[$key] = $value;
    }
    return $env;
}

// .env laden — zentrale .env (Basis) + lokale .env (Override, gewinnt)
$centralEnvPath = '/data/app/vhosts/adapter/.env';
$localEnvPath   = __DIR__ . '/.env';
$env = array_merge(
    file_exists($centralEnvPath) ? loadEnv($centralEnvPath) : [],
    file_exists($localEnvPath)   ? loadEnv($localEnvPath)   : []
);

// Hilfsfunktion für Umgebungsvariablen
function env(string $key, string $default = ''): string {
    global $env;
    return $env[$key] ?? $default;
}

// Datenbankverbindung herstellen
function getDb(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            env('DB_HOST', 'localhost'),
            env('DB_PORT', '3306'),
            env('DB_NAME'),
            env('DB_CHARSET', 'utf8mb4')
        );
        try {
            $pdo = new PDO($dsn, env('DB_USER'), env('DB_PASS'), [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        } catch (PDOException $e) {
            die('<div style="color:red;font-family:sans-serif;padding:2rem;">Datenbankverbindung fehlgeschlagen: ' . htmlspecialchars($e->getMessage()) . '</div>');
        }
    }
    return $pdo;
}

// CSRF-Token generieren
function csrfToken(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

// CSRF-Token prüfen
function verifyCsrf(): bool {
    return isset($_POST['csrf_token']) && hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token']);
}

// XSS-Schutz
function e(mixed $value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

// Flash-Nachrichten
function setFlash(string $type, string $message): void {
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function getFlash(): array {
    $flash = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $flash;
}

// Admin-Login prüfen
function isLoggedIn(): bool {
    return !empty($_SESSION['admin_logged_in']);
}

function requireLogin(): void {
    if (!isLoggedIn()) {
        header('Location: index.php?action=login');
        exit;
    }
}
