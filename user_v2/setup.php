<?php
/**
 * Setup-Skript: Generiert den Passwort-Hash für die .env Datei.
 * Nach dem Einrichten UNBEDINGT löschen oder den Zugriff sperren!
 */
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Setup — Admin-Backend</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container py-5" style="max-width:600px;">
    <div class="card shadow-sm">
        <div class="card-header bg-primary text-white fw-bold">
            Admin-Backend Setup
        </div>
        <div class="card-body">
            <p class="text-muted">Geben Sie ein Passwort ein, um den bcrypt-Hash für die <code>.env</code> Datei zu generieren.</p>

            <?php if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['password'])): ?>
                <?php $hash = password_hash($_POST['password'], PASSWORD_BCRYPT); ?>
                <div class="alert alert-success">
                    <strong>Hash wurde generiert!</strong><br>
                    Fügen Sie folgende Zeile in Ihre <code>.env</code> Datei ein:
                </div>
                <div class="bg-dark text-white p-3 rounded mb-3" style="font-family:monospace;word-break:break-all;font-size:0.85rem;">
                    ADMIN_PASS_HASH=<?= htmlspecialchars($hash) ?>
                </div>
                <div class="alert alert-warning mb-0">
                    <strong>Wichtig:</strong> Löschen Sie diese Datei (<code>setup.php</code>) nach dem Einrichten vom Server!
                </div>
            <?php else: ?>
                <form method="POST">
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Admin-Passwort</label>
                        <input type="password" name="password" class="form-control" required minlength="8" autofocus>
                        <div class="form-text">Mindestens 8 Zeichen empfohlen.</div>
                    </div>
                    <button type="submit" class="btn btn-primary w-100">Hash generieren</button>
                </form>
            <?php endif; ?>

            <hr>
            <h6 class="fw-bold">Checkliste für die .env Datei:</h6>
            <ol class="small text-muted">
                <li>Kopieren Sie <code>.env.example</code> nach <code>.env</code></li>
                <li>Tragen Sie die Datenbank-Zugangsdaten ein</li>
                <li>Tragen Sie die SMTP-Zugangsdaten ein</li>
                <li>Generieren Sie den Passwort-Hash mit diesem Tool und tragen ihn ein</li>
                <li>Löschen Sie <code>setup.php</code> vom Server</li>
            </ol>
        </div>
    </div>
</div>
</body>
</html>
