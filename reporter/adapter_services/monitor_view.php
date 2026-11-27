<link rel="stylesheet" href="assets/adapter-services/monitor.css">
<section id="adapter-monitor" aria-label="Service-Monitoring">
    <div class="am-toolbar">
        <div><div class="am-eyebrow">SERVICE OPERATIONS</div><h2 class="am-title">Live-Monitoring</h2><p class="text-muted mb-0">Zugriffe, Anmeldungen und Shop-Aktivität im laufenden Betrieb.</p></div>
        <div class="d-flex gap-2 align-items-center flex-wrap"><span id="am-live" class="am-live" role="status">Verbindung wird aufgebaut</span><button id="am-pause" type="button" class="btn btn-outline-secondary btn-sm">Pausieren</button><button id="am-export" type="button" class="btn btn-outline-secondary btn-sm" disabled>Snapshot exportieren</button></div>
    </div>
    <div class="am-controls">
        <label>Zeitraum<select id="am-window" class="form-select"><option value="900">Letzte 15 Minuten</option><option value="3600" selected>Letzte Stunde</option><option value="21600">Letzte 6 Stunden</option><option value="86400">Letzte 24 Stunden</option></select></label>
        <label>Aktivität<select id="am-kind" class="form-select"><option value="">Alle Aktivitäten</option><option value="login">Login</option><option value="logout">Logout</option><option value="access">Zugriffe / Daten</option><option value="password">Passwort</option><option value="shop">Shop-Sessions</option><option value="basket">Warenkorb</option><option value="checkout">Bestellabschluss</option><option value="consultation">Sprechstunde</option></select></label>
        <label>Ergebnis<select id="am-outcome" class="form-select"><option value="">Alle Ergebnisse</option><option value="success">Erfolgreich</option><option value="failure">Fehlgeschlagen</option></select></label>
        <label>Endpunkt<select id="am-route" class="form-select"><option value="">Alle Endpunkte</option></select></label>
        <button id="am-reset" type="button" class="btn btn-light">Filter zurücksetzen</button>
    </div>
    <div id="am-error" class="alert alert-danger" hidden role="alert"></div>
    <div class="am-source"><i class="bi bi-info-circle" aria-hidden="true"></i><span><strong>Datenquelle: native /rest-Services.</strong> Der bisherige Java-Adapter auf Port 8000/8082 und Drupal-Seitenaufrufe sind nicht angebunden. <?= env('REST_ENABLED','0')==='1' ? 'Native REST-Services sind freigeschaltet.' : '<strong>Native REST-Services sind derzeit deaktiviert; Dienstaufrufe werden mit HTTP 503 abgewiesen.</strong>' ?></span></div>
    <div id="am-coverage" class="small text-muted my-3">Noch keine Messdaten geladen. Fehlende Daten werden nicht als Nullwerte ausgegeben.</div>
    <div class="am-kpis">
        <article class="am-card"><span>Zugriffe</span><strong id="am-requests">—</strong><small id="am-rate">Anfragen im gewählten Zeitraum</small></article>
        <article class="am-card"><span>Erfolgreiche Logins</span><strong id="am-logins">—</strong><small id="am-login-fail">Mitglieder · Beauftragte · Einmal-Login</small></article>
        <article class="am-card"><span>Erfolgreiche Logouts</span><strong id="am-logouts">—</strong><small>Bestätigte Aufrufe, inklusive Wiederholungen</small></article>
        <article class="am-card"><span>Fehlgeschlagene Anfragen</span><strong id="am-failure-pct">—</strong><small id="am-failures">HTTP ≥ 400 und abgelehnte Login-Redirects</small></article>
        <article class="am-card"><span>Antwortzeit p95</span><strong id="am-p95">—</strong><small id="am-percentiles">Serverlaufzeit bis zur Antwort</small></article>
        <article class="am-card"><span>Shop-Session-Aufrufe</span><strong id="am-shops">—</strong><small id="am-shop-success">Anlegen, Lesen und Aktualisieren</small></article>
    </div>
    <div id="am-incidents" class="am-incidents" aria-live="polite"></div>
    <div class="am-main-grid">
        <article class="am-panel"><div class="am-panel-head"><h3>Zugriffe und Fehler</h3><span class="small text-muted">30 Zeitintervalle</span></div><div class="am-legend"><span><i style="background:#2563eb"></i>Alle Anfragen</span><span><i style="background:#dc3545"></i>Fehlgeschlagen</span></div><div id="am-traffic-chart" class="am-chart" role="img" aria-label="Zeitverlauf der Anfragen"></div><div class="am-chart-times"><span id="am-chart-start">—</span><span id="am-chart-end">—</span></div><h3 class="mt-4">Antwortzeiten</h3><div id="am-latency-chart" class="am-chart am-chart-small" role="img" aria-label="Mittlere Antwortzeit je Zeitintervall"></div><p class="small text-muted mb-0">Mittelwert pro Intervall in Millisekunden. Lücken bedeuten keine Anfragen; HTTP-Healthchecks zählen nicht mit.</p></article>
        <article class="am-panel"><div class="am-panel-head"><h3>Aktivitäten</h3><span class="small text-muted">Erfolg / Fehler</span></div><div id="am-activities"></div><h3 class="mt-4">HTTP-Statuscodes</h3><div id="am-statuses" class="d-flex flex-wrap gap-2 mt-3"></div></article>
    </div>
    <article class="am-panel mt-3"><div class="am-panel-head"><div><h3>Sitzungen und Verarbeitung</h3><p class="small text-muted mb-0">Aktueller Datenbankbestand · unabhängig von den Filtern · Aktualisierung alle 30 Sekunden</p></div><span id="am-state-time" class="small text-muted">Wird geladen</span></div><div id="am-state-error" class="alert alert-warning mt-3" hidden></div><div class="am-state-grid">
        <div><strong id="am-valid-sessions">—</strong><span>Gültige native Tokens</span><small>Unwiderrufen, noch nicht abgelaufen</small></div>
        <div><strong id="am-session-subjects">—</strong><span>Konten mit gültigen Tokens</span><small>Keine Aussage über aktuelle Anwesenheit</small></div>
        <div><strong id="am-shop-sessions-total">—</strong><span>Shop-Sessions gesamt</span><small>Inklusive Altbestand und abgeschlossener Sessions</small></div>
        <div><strong id="am-completed-orders-24h">—</strong><span>Native Bestellungen / 24 h</span><small>Eindeutige Bestellabschlüsse aus Belegen</small></div>
        <div><strong id="am-mail-pending">—</strong><span>Ausstehende E-Mails</span><small id="am-mail-oldest">Ältester Auftrag: —</small></div>
        <div><strong id="am-mail-exhausted">—</strong><span>E-Mails mit 10 Fehlversuchen</span><small>Manuelle Prüfung erforderlich</small></div>
    </div></article>
    <article class="am-panel mt-3"><div class="am-panel-head"><h3>Endpunkte im Betrieb</h3><span class="small text-muted">Nach Aufrufen sortiert · Klick auf Endpunkt filtert</span></div><div class="table-responsive"><table class="table am-table"><thead><tr><th>Endpunkt</th><th>Aufrufe</th><th>Fehlerquote</th><th>HTTP 5xx</th><th>Ø ms</th><th>p95 ms</th><th>Letzter Aufruf</th></tr></thead><tbody id="am-routes"><tr><td colspan="7">Noch keine Daten geladen.</td></tr></tbody></table></div></article>
    <article class="am-panel mt-3"><div class="am-panel-head"><h3>Live-Ereignisse</h3><span class="small text-muted">Letzte 100 passende Anfragen · neueste zuerst</span></div><div class="table-responsive am-events"><table class="table am-table"><thead><tr><th>Zeit</th><th>Aktivität</th><th>Endpunkt</th><th>HTTP</th><th>Ergebnis</th><th>Laufzeit</th><th>Referenz</th></tr></thead><tbody id="am-events"><tr><td colspan="7">Warte auf Ereignisse.</td></tr></tbody></table></div></article>
    <p class="small text-muted mt-3 mb-0">Messung pro REST-Anfrage. Wiederholungen zählen erneut; erfolgreiche Passwortreset-Anfragen bestätigen keine existierenden Konten. Keine Speicherung von Passwörtern, Tokens, IP-Adressen, E-Mail-Adressen, Nutzdaten oder konkreten Session-IDs. Pfade werden als Routenvorlagen gespeichert. Die Bestandszahlen sind keine Besucherzählung.</p>
</section>
