<?php
requireAuth();

$db = getDb();

// ── Tabelle anlegen falls nicht vorhanden ─────────────────────────────────────
$db->exec("CREATE TABLE IF NOT EXISTS newsletter_sends (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    sent_at    DATETIME     NOT NULL,
    subject    VARCHAR(255) NOT NULL DEFAULT '',
    INDEX idx_sent_at (sent_at)
)");

// ── GET: Liste ────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $rows = $db->query(
        "SELECT id, sent_at, subject FROM newsletter_sends ORDER BY sent_at DESC"
    )->fetchAll();
    jsonResponse($rows);
}

// ── POST: Eintrag speichern ───────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true) ?? [];
    $sentAt  = trim($body['sent_at']  ?? '');
    $subject = trim($body['subject']  ?? '');

    if (!$sentAt || !preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/', $sentAt)) {
        jsonError(400, 'Ungültiges Datum (YYYY-MM-DD HH:MM erwartet)');
    }
    $sentAt = str_replace('T', ' ', substr($sentAt, 0, 16)) . ':00';

    $stmt = $db->prepare(
        "INSERT INTO newsletter_sends (sent_at, subject) VALUES (:sent_at, :subject)"
    );
    $stmt->execute([':sent_at' => $sentAt, ':subject' => $subject]);
    jsonResponse(['id' => (int)$db->lastInsertId(), 'sent_at' => $sentAt, 'subject' => $subject], 201);
}

// ── DELETE: Eintrag entfernen ─────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
    $id = (int)($_GET['id'] ?? 0);
    if ($id < 1) jsonError(400, 'Ungültige ID');
    $stmt = $db->prepare("DELETE FROM newsletter_sends WHERE id = :id");
    $stmt->execute([':id' => $id]);
    jsonResponse(['deleted' => $id]);
}

jsonError(405, 'Method not allowed');
