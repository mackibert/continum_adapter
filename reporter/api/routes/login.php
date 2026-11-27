<?php
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError(405, 'Method not allowed');
}

$body = json_decode(file_get_contents('php://input'), true);
$username = trim($body['username'] ?? '');
$password = trim($body['password'] ?? '');

if (!$username || !$password) {
    jsonError(400, 'Benutzername und Passwort erforderlich');
}

$users = getUsers();
$hash = $users[$username] ?? null;

if ($hash === null || !hash_equals($hash, hash('sha256', $password))) {
    jsonError(401, 'Ungültige Anmeldedaten');
}

jsonResponse([
    'token'    => generateToken($username),
    'username' => $username,
]);
