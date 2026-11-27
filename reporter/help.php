<?php
require_once __DIR__ . '/config.php';
requireLogin();
require_once __DIR__ . '/layout.php';
layoutStart('Hilfe', 'help');
?>
<style>
/* ── Help page ───────────────────────────────────────────────── */
.help-tabs { display:flex; gap:.5rem; margin-bottom:1.75rem; flex-wrap:wrap; }
.help-tab-btn {
    padding:.55rem 1.2rem; border:1.5px solid #dee2e6; border-radius:8px;
    background:#fff; font-size:.88rem; font-weight:600; cursor:pointer;
    color:#6b7280; transition:all .15s; font-family:var(--dhs-font,inherit);
    display:inline-flex; align-items:center; gap:.45rem;
}
.help-tab-btn.active {
    background:#c8102e; border-color:#c8102e; color:#fff;
}
.help-tab-btn:hover:not(.active) { border-color:#c8102e; color:#c8102e; }
.help-pane { display:none; }
.help-pane.active { display:block; }

/* ── Module cards ────────────────────────────────────────────── */
.help-module-card {
    background:#fff; border:1px solid #e5e7eb; border-radius:12px;
    padding:1.4rem 1.5rem; margin-bottom:1.25rem;
    box-shadow:0 1px 4px rgba(0,0,0,.05);
}
.help-module-header {
    display:flex; align-items:center; gap:1rem; margin-bottom:1rem;
    padding-bottom:.75rem; border-bottom:1px solid #f3f4f6;
}
.help-module-icon {
    width:44px; height:44px; border-radius:10px; display:flex;
    align-items:center; justify-content:center; font-size:1.3rem; flex-shrink:0;
}
.help-module-name { font-size:1.05rem; font-weight:700; color:#1a1d23; margin-bottom:2px; }
.help-module-tagline { font-size:.82rem; color:#6b7280; }

.help-step { display:flex; gap:.75rem; margin-bottom:.9rem; align-items:flex-start; }
.help-step-num {
    width:24px; height:24px; border-radius:50%; background:#c8102e; color:#fff;
    font-size:.75rem; font-weight:700; display:flex; align-items:center;
    justify-content:center; flex-shrink:0; margin-top:1px;
}
.help-step-body { flex:1; font-size:.88rem; color:#374151; line-height:1.55; }
.help-step-body strong { color:#1a1d23; }

.help-tip {
    background:#f0fdf4; border-left:3px solid #16a34a; border-radius:0 6px 6px 0;
    padding:.65rem .9rem; font-size:.83rem; color:#166534; margin-top:.75rem;
}
.help-warn {
    background:#fef9f0; border-left:3px solid #d97706; border-radius:0 6px 6px 0;
    padding:.65rem .9rem; font-size:.83rem; color:#92400e; margin-top:.75rem;
}

/* ── FAQ ─────────────────────────────────────────────────────── */
.help-faq-item { border:1px solid #e5e7eb; border-radius:8px; margin-bottom:.6rem; overflow:hidden; }
.help-faq-q {
    width:100%; text-align:left; padding:.85rem 1rem; border:none; background:#fff;
    font-size:.88rem; font-weight:600; color:#1a1d23; cursor:pointer;
    display:flex; justify-content:space-between; align-items:center; gap:.5rem;
    transition:background .12s;
}
.help-faq-q:hover { background:#f9fafb; }
.help-faq-q .faq-arrow { transition:transform .2s; color:#6b7280; flex-shrink:0; }
.help-faq-q.open .faq-arrow { transform:rotate(180deg); }
.help-faq-a {
    display:none; padding:.75rem 1rem 1rem; font-size:.85rem; color:#374151;
    line-height:1.6; border-top:1px solid #f3f4f6; background:#fafafa;
}

/* ── Expert mode ─────────────────────────────────────────────── */
.expert-section {
    background:#fff; border:1px solid #e5e7eb; border-radius:12px;
    padding:1.4rem 1.5rem; margin-bottom:1.25rem;
}
.expert-section-title {
    font-size:.72rem; font-weight:700; text-transform:uppercase; letter-spacing:.08em;
    color:#9ca3af; margin-bottom:1rem; display:flex; align-items:center; gap:.5rem;
}
.expert-section-title::after { content:''; flex:1; height:1px; background:#f3f4f6; }

.expert-kv { display:grid; grid-template-columns:max-content 1fr; gap:.3rem 1.2rem; font-size:.83rem; }
.expert-kv dt { color:#6b7280; font-weight:600; white-space:nowrap; padding:.1rem 0; }
.expert-kv dd { color:#1a1d23; font-family:monospace; word-break:break-all; padding:.1rem 0; }

.expert-file-tree { font-family:monospace; font-size:.82rem; color:#374151; line-height:1.8; }
.expert-file-tree .file-name { color:#1a1d23; font-weight:600; }
.expert-file-tree .file-desc { color:#6b7280; font-size:.78rem; }

.expert-badge {
    display:inline-block; font-size:.7rem; font-weight:700; padding:2px 7px;
    border-radius:4px; margin-right:4px; vertical-align:middle;
}
.eb-get    { background:#dbeafe; color:#1d4ed8; }
.eb-post   { background:#dcfce7; color:#166534; }
.eb-delete { background:#fee2e2; color:#dc2626; }
.eb-php    { background:#f3e8ff; color:#7c3aed; }
.eb-js     { background:#fef9c3; color:#854d0e; }
.eb-sql    { background:#ecfdf5; color:#065f46; }

code.inline {
    background:#f1f5f9; padding:1px 6px; border-radius:4px;
    font-size:.82rem; color:#c8102e; font-weight:600;
}

.route-row { display:flex; align-items:baseline; gap:.6rem; margin-bottom:.4rem; font-size:.83rem; }
.route-path { font-family:monospace; color:#1a1d23; font-weight:600; }
.route-desc { color:#6b7280; }

.db-table-name { font-weight:700; color:#1a1d23; margin-bottom:.3rem; font-size:.88rem; }
.db-col { font-family:monospace; font-size:.78rem; color:#374151; margin-bottom:1px; }
.db-col span { color:#6b7280; margin-left:.4rem; }

.security-item { display:flex; gap:.75rem; margin-bottom:.7rem; font-size:.85rem; }
.security-icon { color:#16a34a; flex-shrink:0; font-size:1rem; margin-top:1px; }
.security-body strong { color:#1a1d23; }
.security-body { color:#374151; line-height:1.5; }
</style>

<div class="d-flex align-items-start justify-content-between mb-3 flex-wrap gap-2">
    <div>
        <h5 class="fw-bold mb-1"><i class="bi bi-question-circle-fill text-primary me-2"></i>Hilfe &amp; Dokumentation</h5>
        <p class="text-muted mb-0 small">Benutzerhandbuch und technische Referenz für das DHS Admin-Backend.</p>
    </div>
</div>

<!-- Tab-Navigation -->
<div class="help-tabs">
    <button class="help-tab-btn active" data-pane="user">
        <i class="bi bi-book"></i> Benutzerhandbuch
    </button>
    <button class="help-tab-btn" data-pane="faq">
        <i class="bi bi-patch-question"></i> FAQ
    </button>
    <?php if (isAdmin()): ?>
    <button class="help-tab-btn" data-pane="expert" id="expert-tab-btn">
        <i class="bi bi-cpu"></i> Expertenmodus
        <span class="badge bg-danger ms-1" style="font-size:.65rem;padding:2px 5px;">Admin</span>
    </button>
    <?php endif; ?>
    <?php if (hasModule('fundraisingbox')): ?>
    <button class="help-tab-btn" data-pane="doku">
        <i class="bi bi-file-earmark-text"></i> Systemdoku
    </button>
    <?php endif; ?>
</div>

<!-- ═══════════════════════════════════════════════════════════
     PANE 1: BENUTZERHANDBUCH
     ═══════════════════════════════════════════════════════════ -->
<div class="help-pane active" id="pane-user">

    <!-- Mitglieder -->
    <?php if (hasModule('mitglieder')): ?>
    <div class="help-module-card">
        <div class="help-module-header">
            <div class="help-module-icon" style="background:rgba(13,110,253,.1);color:#0d6efd;">
                <i class="bi bi-people-fill"></i>
            </div>
            <div>
                <div class="help-module-name">Mitglieder</div>
                <div class="help-module-tagline">Mitgliederverwaltung, Suche, Anlage und Export aller Mitgliedsdaten</div>
            </div>
        </div>
        <div class="row g-4">
            <div class="col-md-6">
                <p class="fw-semibold small text-muted text-uppercase mb-2" style="letter-spacing:.05em;">Mitglied suchen</p>
                <div class="help-step"><div class="help-step-num">1</div><div class="help-step-body">Suchfeld oben links anklicken oder <strong>⌘/Strg + K</strong> drücken.</div></div>
                <div class="help-step"><div class="help-step-num">2</div><div class="help-step-body">Name, E-Mail, ID oder Benutzername eingeben — Treffer erscheinen sofort.</div></div>
                <div class="help-step"><div class="help-step-num">3</div><div class="help-step-body">Ergebnis anklicken → Detailansicht öffnet sich.</div></div>
                <p class="fw-semibold small text-muted text-uppercase mb-2 mt-3" style="letter-spacing:.05em;">Neues Mitglied anlegen</p>
                <div class="help-step"><div class="help-step-num">1</div><div class="help-step-body"><strong>Neu anlegen</strong> im Seitenmenü auswählen.</div></div>
                <div class="help-step"><div class="help-step-num">2</div><div class="help-step-body">Normal-Modus: nur Pflichtfelder sichtbar. <strong>Experte</strong>-Toggle (oben rechts) aktiviert alle Felder.</div></div>
                <div class="help-step"><div class="help-step-num">3</div><div class="help-step-body">Duplikat-Check erfolgt automatisch vor dem Speichern (nach E-Mail und ID).</div></div>
                <div class="help-step"><div class="help-step-num">4</div><div class="help-step-body">Nach dem Speichern erhält das Mitglied automatisch eine E-Mail mit Zugangsdaten.</div></div>
            </div>
            <div class="col-md-6">
                <p class="fw-semibold small text-muted text-uppercase mb-2" style="letter-spacing:.05em;">Mitglied bearbeiten</p>
                <div class="help-step"><div class="help-step-num">1</div><div class="help-step-body">In der Listenansicht auf das Stift-Symbol klicken oder in der Detailansicht auf <strong>Bearbeiten</strong>.</div></div>
                <div class="help-step"><div class="help-step-num">2</div><div class="help-step-body">Felder anpassen, dann <strong>Speichern</strong>. Alle Änderungen werden per E-Mail an den Admin gemeldet.</div></div>
                <div class="help-step"><div class="help-step-num">3</div><div class="help-step-body">Über <strong>Zugangsdaten senden</strong> kann ein Magic-Link per E-Mail verschickt werden — damit kann sich das Mitglied direkt anmelden.</div></div>
                <p class="fw-semibold small text-muted text-uppercase mb-2 mt-3" style="letter-spacing:.05em;">Export</p>
                <div class="help-step"><div class="help-step-num">1</div><div class="help-step-body">Im Seitenmenü <strong>Export</strong> auswählen.</div></div>
                <div class="help-step"><div class="help-step-num">2</div><div class="help-step-body">CSV-Datei wird mit allen Mitgliedsdaten heruntergeladen.</div></div>
                <div class="help-tip"><i class="bi bi-lightbulb-fill me-1"></i>Geschützte Mitglieder (<code class="inline">protected_user = 1</code>) werden im Export markiert und können nicht gelöscht werden.</div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Mitglieds-Historie -->
    <?php if (hasModule('mitglieder')): ?>
    <div class="help-module-card">
        <div class="help-module-header">
            <div class="help-module-icon" style="background:rgba(99,102,241,.1);color:#6366f1;">
                <i class="bi bi-clock-history"></i>
            </div>
            <div>
                <div class="help-module-name">Mitglieds-Historie</div>
                <div class="help-module-tagline">Chronologische Änderungshistorie eines Mitglieds über alle 167 Navision-Snapshots</div>
            </div>
        </div>
        <div class="row g-4">
            <div class="col-md-6">
                <p class="fw-semibold small text-muted text-uppercase mb-2" style="letter-spacing:.05em;">Historie abrufen</p>
                <div class="help-step"><div class="help-step-num">1</div><div class="help-step-body">Im Seitenmenü unter <strong>Mitglieder → Mitglieds-Historie</strong> öffnen.</div></div>
                <div class="help-step"><div class="help-step-num">2</div><div class="help-step-body">E-Mail-Adresse des Mitglieds eingeben — die Autovervollständigung schlägt bekannte Adressen vor.</div></div>
                <div class="help-step"><div class="help-step-num">3</div><div class="help-step-body"><strong>Historie laden</strong> durchsucht alle 167 Snapshot-Tabellen und baut eine Zeitlinie auf.</div></div>
                <div class="help-step"><div class="help-step-num">4</div><div class="help-step-body">Die Zeitlinie zeigt: <em>Initialer Zustand</em> (erster Fund), <em>Änderungen</em> (welche Felder, alt → neu) und <em>Lücken</em> (Snapshots ohne Eintrag).</div></div>
                <div class="help-tip"><i class="bi bi-cursor me-1"></i>Rechtsklick auf eine E-Mail-Adresse überall im Backend → <strong>Mitglieds-Historie</strong> öffnet direkt die passende Zeitlinie.</div>
            </div>
            <div class="col-md-6">
                <p class="fw-semibold small text-muted text-uppercase mb-2" style="letter-spacing:.05em;">Zeitlinie verstehen</p>
                <div class="route-row"><span class="badge me-1" style="background:#6366f1;color:#fff;"><i class="bi bi-star-fill"></i></span><span class="route-desc">Blau — Initialer Zustand, alle Felder beim ersten Fund</span></div>
                <div class="route-row"><span class="badge bg-warning text-dark me-1"><i class="bi bi-pencil-fill"></i></span><span class="route-desc">Gelb — Änderung: Feldname, alter Wert → neuer Wert</span></div>
                <div class="route-row"><span class="badge bg-danger me-1"><i class="bi bi-dash-lg"></i></span><span class="route-desc">Rot — Lücke: Mitglied in diesem Snapshot nicht vorhanden</span></div>
                <div class="help-tip"><i class="bi bi-lightning-charge me-1"></i><strong>Admin:</strong> Über den <em>DB-Indizes</em>-Bereich unten auf der Seite können fehlende E-Mail-Indizes auf allen 167 Tabellen erstellt werden — das beschleunigt die Suche massiv.</div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Sprechstunde -->
    <?php if (hasModule('sprechstunde')): ?>
    <div class="help-module-card">
        <div class="help-module-header">
            <div class="help-module-icon" style="background:rgba(25,135,84,.1);color:#198754;">
                <i class="bi bi-chat-dots-fill"></i>
            </div>
            <div>
                <div class="help-module-name">Sprechstunde</div>
                <div class="help-module-tagline">Medizinische Beratungsanfragen bearbeiten, beantworten und archivieren</div>
            </div>
        </div>
        <div class="row g-4">
            <div class="col-md-6">
                <p class="fw-semibold small text-muted text-uppercase mb-2" style="letter-spacing:.05em;">Anfrage bearbeiten</p>
                <div class="help-step"><div class="help-step-num">1</div><div class="help-step-body">Tab <strong>Neu</strong> auswählen, um eingehende Anfragen zu sehen.</div></div>
                <div class="help-step"><div class="help-step-num">2</div><div class="help-step-body">Anfrage öffnen → Status auf <strong>In Bearbeitung</strong> setzen, damit andere Mitarbeiter es sehen.</div></div>
                <div class="help-step"><div class="help-step-num">3</div><div class="help-step-body">Antwort im Editor verfassen. Entwurf speichern jederzeit möglich.</div></div>
                <div class="help-step"><div class="help-step-num">4</div><div class="help-step-body"><strong>Senden</strong> schickt die Antwort per E-Mail an den Patienten und setzt Status auf <em>Beantwortet</em>.</div></div>
                <div class="help-tip"><i class="bi bi-stopwatch me-1"></i>Die Bearbeitungszeit wird automatisch gemessen (Übernahme → Abschluss).</div>
            </div>
            <div class="col-md-6">
                <p class="fw-semibold small text-muted text-uppercase mb-2" style="letter-spacing:.05em;">Analyse-Tab</p>
                <div class="help-step"><div class="help-step-num">1</div><div class="help-step-body">Tab <strong>Analyse</strong> öffnet die statistische Auswertung aller Anfragen.</div></div>
                <div class="help-step"><div class="help-step-num">2</div><div class="help-step-body">Zeigt häufigste Themen, emotionale Indikatoren, Altersverteilung und saisonale Referenzen.</div></div>
                <div class="help-step"><div class="help-step-num">3</div><div class="help-step-body">Button <strong>PDF-Export</strong> öffnet eine druckoptimierte Ansicht für Vorstandsberichte.</div></div>
                <p class="fw-semibold small text-muted text-uppercase mb-2 mt-3" style="letter-spacing:.05em;">Status-Workflow</p>
                <div class="route-row"><span class="badge bg-secondary me-1">Neu</span><span class="route-desc">→ eingehend, noch unbearbeitet</span></div>
                <div class="route-row"><span class="badge bg-warning text-dark me-1">In Bearbeitung</span><span class="route-desc">→ übernommen</span></div>
                <div class="route-row"><span class="badge bg-info me-1">Beantwortet</span><span class="route-desc">→ E-Mail versandt</span></div>
                <div class="route-row"><span class="badge bg-success me-1">Abgeschlossen</span><span class="route-desc">→ archiviert</span></div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Reporting -->
    <?php if (hasModule('reporting')): ?>
    <div class="help-module-card">
        <div class="help-module-header">
            <div class="help-module-icon" style="background:rgba(255,193,7,.1);color:#ffc107;">
                <i class="bi bi-bar-chart-line-fill"></i>
            </div>
            <div>
                <div class="help-module-name">Reporting</div>
                <div class="help-module-tagline">Kennzahlen, Grafiken, Interpretation und STS-GOB-Auswertungen</div>
            </div>
        </div>
        <div class="row g-4">
            <div class="col-md-6">
                <p class="fw-semibold small text-muted text-uppercase mb-2" style="letter-spacing:.05em;">Kennzahlen abrufen</p>
                <div class="help-step"><div class="help-step-num">1</div><div class="help-step-body">Im Kalender-Widget den gewünschten Tag anklicken (heute vorausgewählt).</div></div>
                <div class="help-step"><div class="help-step-num">2</div><div class="help-step-body">Im Feld <strong>Anzahl</strong> den Zeitraum eingeben: <code class="inline">0</code> = genau dieser Tag, <code class="inline">7</code> = 7 Tage, <code class="inline">5w</code> = 5 Wochen, <code class="inline">2m</code> = 2 Monate, <code class="inline">3j</code> = 3 Jahre.</div></div>
                <div class="help-step"><div class="help-step-num">3</div><div class="help-step-body">Pfeile <strong>‹ ›</strong> neben dem Kalender verschieben den Zeitraum um jeweils eine Periode.</div></div>
                <div class="help-step"><div class="help-step-num">4</div><div class="help-step-body"><strong>Auswerten</strong> lädt Mitglieder, Spenden und Bestellungen für den gewählten Zeitraum.</div></div>
                <div class="help-step"><div class="help-step-num">5</div><div class="help-step-body">Auf eine KPI-Zeile klicken → Detailliste der Einzeldatensätze öffnet sich.</div></div>
            </div>
            <div class="col-md-6">
                <p class="fw-semibold small text-muted text-uppercase mb-2" style="letter-spacing:.05em;">Grafiken &amp; Interpretation</p>
                <div class="help-step"><div class="help-step-num">1</div><div class="help-step-body">Tab <strong>Grafiken</strong>: Zeitreihen für Mitglieder, Spenden und Bestellungen als Balken-/Liniendiagramme.</div></div>
                <div class="help-step"><div class="help-step-num">2</div><div class="help-step-body">Tab <strong>Interpretation</strong>: automatisch generierte Insights, Wochentag- und Monatsverteilungen.</div></div>
                <div class="help-step"><div class="help-step-num">3</div><div class="help-step-body">Tab <strong>STS-GOB</strong>: Navision-Export-Status suchen und Einzeltransaktionen prüfen.</div></div>
                <div class="help-tip"><i class="bi bi-geo-alt me-1"></i>Button <strong>Auf Karte anzeigen</strong> zeigt die geographische Verteilung der Mitglieder in der Kennzahlen-Ansicht.</div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- FundraisingBox -->
    <?php if (hasModule('fundraisingbox')): ?>
    <div class="help-module-card">
        <div class="help-module-header">
            <div class="help-module-icon" style="background:rgba(13,202,240,.1);color:#0dcaf0;">
                <i class="bi bi-cash-coin"></i>
            </div>
            <div class="flex-grow-1">
                <div class="help-module-name">FundraisingBox</div>
                <div class="help-module-tagline">Transaktionen synchronisieren, Spenden und Mitgliedschaften abgleichen</div>
            </div>
            <button class="btn btn-outline-secondary btn-sm ms-3 flex-shrink-0"
                    onclick="document.querySelector('[data-pane=doku]').click()"
                    title="Technische Dokumentation öffnen">
                <i class="bi bi-file-earmark-text me-1"></i>Systemdoku
            </button>
        </div>
        <div class="row g-4">
            <div class="col-md-6">
                <div class="help-step"><div class="help-step-num">1</div><div class="help-step-body">Über <strong>Sync starten</strong> werden neue Transaktionen aus der FundraisingBox-API abgerufen.</div></div>
                <div class="help-step"><div class="help-step-num">2</div><div class="help-step-body">Jede Transaktion wird mit dem Mitgliedsdatensatz abgeglichen (E-Mail-Matching).</div></div>
                <div class="help-step"><div class="help-step-num">3</div><div class="help-step-body">Nicht zugeordnete Transaktionen werden gesondert angezeigt und können manuell verknüpft werden.</div></div>
            </div>
            <div class="col-md-6">
                <div class="help-warn"><i class="bi bi-exclamation-triangle me-1"></i>Der Sync überschreibt keine bestehenden Mitgliedsdaten — er legt nur neue Einträge an oder aktualisiert Felder, die noch leer sind.</div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Bestellungen -->
    <?php if (hasModule('bestellungen')): ?>
    <div class="help-module-card">
        <div class="help-module-header">
            <div class="help-module-icon" style="background:rgba(234,88,12,.08);color:#ea580c;">
                <i class="bi bi-cart-fill"></i>
            </div>
            <div>
                <div class="help-module-name">Bestellungen</div>
                <div class="help-module-tagline">KIS-Bestellungen einsehen und Navision-Übertragungsstatus prüfen (schreibgeschützt)</div>
            </div>
        </div>
        <div class="row g-4">
            <div class="col-md-6">
                <p class="fw-semibold small text-muted text-uppercase mb-2" style="letter-spacing:.05em;">Bestellung suchen</p>
                <div class="help-step"><div class="help-step-num">1</div><div class="help-step-body">Über die Kachel <strong>Bestellungen</strong> oder <strong>KIS → Bestellungen</strong> in der Navigation öffnen.</div></div>
                <div class="help-step"><div class="help-step-num">2</div><div class="help-step-body">Suchfeld: sucht in Name, E-Mail, Identifikation, Ort, PLZ, Medium und Mitglieds-Nr. gleichzeitig.</div></div>
                <div class="help-step"><div class="help-step-num">3</div><div class="help-step-body">Spaltenköpfe (ID, Name, E-Mail, Betrag, Zahlungsart, Medium, Datum) sind klickbar zum Sortieren.</div></div>
                <div class="help-step"><div class="help-step-num">4</div><div class="help-step-body">Zeile anklicken oder <strong>Details</strong> → Detailansicht mit allen Feldern und vollständigem Übertragungsprotokoll.</div></div>
            </div>
            <div class="col-md-6">
                <p class="fw-semibold small text-muted text-uppercase mb-2" style="letter-spacing:.05em;">Navision-Status</p>
                <div class="route-row"><span class="badge bg-warning text-dark me-1">pending</span><span class="route-desc">Übertragung ausstehend</span></div>
                <div class="route-row"><span class="badge bg-success me-1">success / ok</span><span class="route-desc">Erfolgreich an Navision übermittelt</span></div>
                <div class="route-row"><span class="badge bg-danger me-1">error / failed</span><span class="route-desc">Übertragung fehlgeschlagen — Fehlermeldung + HTTP-Code in der Detailansicht</span></div>
                <div class="route-row"><span class="badge bg-secondary me-1">—</span><span class="route-desc">Noch kein Übertragungsversuch</span></div>
                <div class="help-tip mt-2"><i class="bi bi-list-ol me-1"></i>Die Detailansicht zeigt die <strong>komplette Übertragungshistorie</strong> (alle Versuche mit HTTP-Code, Zeitstempel und Server-Antwort).</div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Manuelle Bestellung (Besteller) -->
    <?php if (hasModule('bestellungen')): ?>
    <div class="help-module-card">
        <div class="help-module-header">
            <div class="help-module-icon" style="background:rgba(16,185,129,.10);color:#059669;">
                <i class="bi bi-bag-check-fill"></i>
            </div>
            <div>
                <div class="help-module-name">Manuelle Bestellung (Besteller)</div>
                <div class="help-module-tagline">Artikel für Mitglieder erfassen, prüfen und direkt absenden</div>
            </div>
        </div>
        <div class="row g-4">
            <div class="col-md-6">
                <p class="fw-semibold small text-muted text-uppercase mb-2" style="letter-spacing:.05em;">Was ist möglich?</p>
                <div class="help-step"><div class="help-step-num">1</div><div class="help-step-body">Mitglied per Mitgliedsnummer prüfen und Stammdaten automatisch laden.</div></div>
                <div class="help-step"><div class="help-step-num">2</div><div class="help-step-body">Beliebig viele Artikel in den Warenkorb legen und Mengen pro Artikel anpassen.</div></div>
                <div class="help-step"><div class="help-step-num">3</div><div class="help-step-body">Favoriten markieren (Stern) und dadurch häufige Artikel oben in der Liste anzeigen.</div></div>
                <div class="help-step"><div class="help-step-num">4</div><div class="help-step-body">Positionen per CSV-Import vorbefüllen und vor dem Senden im Warenkorb prüfen.</div></div>
                <div class="help-step"><div class="help-step-num">5</div><div class="help-step-body">Mit <strong>Neue Bestellung</strong> den kompletten Vorgang zurücksetzen (Mitglied, Warenkorb, Formular).</div></div>
            </div>
            <div class="col-md-6">
                <p class="fw-semibold small text-muted text-uppercase mb-2" style="letter-spacing:.05em;">Was passiert wann?</p>
                <div class="help-step"><div class="help-step-num">1</div><div class="help-step-body">Nach dem Login als <strong>Besteller</strong> öffnet sich direkt die Seite <strong>Manuelle Bestellung</strong> ohne weitere Navigation.</div></div>
                <div class="help-step"><div class="help-step-num">2</div><div class="help-step-body">Beim Hinzufügen eines Artikels wird die Position sofort im Warenkorb angezeigt und in die Gesamtsumme eingerechnet.</div></div>
                <div class="help-step"><div class="help-step-num">3</div><div class="help-step-body">Ohne aktivierte Checkbox <strong>Bestellbestätigung per Mail senden</strong> wird nur die Bestellung verarbeitet.</div></div>
                <div class="help-step"><div class="help-step-num">4</div><div class="help-step-body">Mit aktivierter Checkbox wird zusätzlich eine Bestellbestätigung an die hinterlegte E-Mail-Adresse versendet.</div></div>
                <div class="help-tip mt-2"><i class="bi bi-info-circle me-1"></i>Die Checkbox für die Bestellbestätigung ist standardmäßig deaktiviert und muss je Bestellung bewusst gesetzt werden.</div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- KIS -->
    <?php if (hasModule('kis')): ?>
    <div class="help-module-card">
        <div class="help-module-header">
            <div class="help-module-icon" style="background:rgba(220,38,38,.08);color:#dc2626;">
                <i class="bi bi-database-fill"></i>
            </div>
            <div>
                <div class="help-module-name">KIS</div>
                <div class="help-module-tagline">Mitgliederliste aus dem KIS-System einsehen und durchsuchen (schreibgeschützt)</div>
            </div>
        </div>
        <div class="row g-4">
            <div class="col-md-6">
                <p class="fw-semibold small text-muted text-uppercase mb-2" style="letter-spacing:.05em;">Mitglied suchen</p>
                <div class="help-step"><div class="help-step-num">1</div><div class="help-step-body">Über die Kachel <strong>KIS</strong> auf der Startseite oder den Nav-Eintrag <strong>KIS → Mitgliederliste</strong> öffnen.</div></div>
                <div class="help-step"><div class="help-step-num">2</div><div class="help-step-body">Suchfeld oben rechts: sucht gleichzeitig in Mitglieds-Nr., Name, Vorname, Nachname, E-Mail, Stadt und PLZ.</div></div>
                <div class="help-step"><div class="help-step-num">3</div><div class="help-step-body">Spaltenköpfe anklicken, um die Liste auf- oder absteigend zu sortieren.</div></div>
                <div class="help-step"><div class="help-step-num">4</div><div class="help-step-body">Zeile anklicken oder <strong>Details</strong> → vollständige Datensatzansicht mit allen Feldern.</div></div>
            </div>
            <div class="col-md-6">
                <p class="fw-semibold small text-muted text-uppercase mb-2" style="letter-spacing:.05em;">Hinweise</p>
                <div class="help-warn"><i class="bi bi-lock me-1"></i>Die KIS-Daten sind <strong>schreibgeschützt</strong>. Änderungen müssen direkt im KIS-System vorgenommen werden.</div>
                <div class="help-tip mt-2"><i class="bi bi-cursor me-1"></i>Rechtsklick auf eine E-Mail-Adresse in der KIS-Liste → Kontextmenü mit <strong>Mitglied bearbeiten</strong> (öffnet Datensatz im DHS-System) und <strong>Mitglieds-Historie</strong>.</div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Benutzerverwaltung -->
    <?php if (isAdmin()): ?>
    <div class="help-module-card">
        <div class="help-module-header">
            <div class="help-module-icon" style="background:rgba(15,23,42,.07);color:#0f172a;">
                <i class="bi bi-shield-person-fill"></i>
            </div>
            <div>
                <div class="help-module-name">Benutzerverwaltung</div>
                <div class="help-module-tagline">Backend-Nutzer anlegen, Rollen zuweisen, Sperren verwalten</div>
            </div>
        </div>
        <div class="row g-4">
            <div class="col-md-6">
                <p class="fw-semibold small text-muted text-uppercase mb-2" style="letter-spacing:.05em;">Neuen Nutzer anlegen</p>
                <div class="help-step"><div class="help-step-num">1</div><div class="help-step-body"><strong>Neuer Benutzer</strong> anklicken, Benutzername + Passwort + E-Mail eingeben.</div></div>
                <div class="help-step"><div class="help-step-num">2</div><div class="help-step-body">Rolle wählen: <strong>Admin</strong> (voller Zugriff) oder <strong>Operator</strong> (nur freigegebene Module).</div></div>
                <div class="help-step"><div class="help-step-num">3</div><div class="help-step-body">Bei Operator-Rolle die erlaubten Module anhaken: <strong>Mitglieder</strong> (inkl. Historie), <strong>Sprechstunde</strong>, <strong>Reporting</strong>, <strong>FundraisingBox</strong>, <strong>KIS</strong>, <strong>Bestellungen</strong>.</div></div>
            </div>
            <div class="col-md-6">
                <p class="fw-semibold small text-muted text-uppercase mb-2" style="letter-spacing:.05em;">Login-Sperren</p>
                <div class="help-step"><div class="help-step-num">1</div><div class="help-step-body">Nach 3 Fehlversuchen: automatische Sperre für <strong>5 Minuten</strong> + E-Mail-Benachrichtigung.</div></div>
                <div class="help-step"><div class="help-step-num">2</div><div class="help-step-body">Nach weiteren 3 Fehlversuchen: Sperre für <strong>24 Stunden</strong>.</div></div>
                <div class="help-step"><div class="help-step-num">3</div><div class="help-step-body">Gesperrte Nutzer erscheinen in der Liste mit einem gelben <i class="bi bi-lock-fill"></i>-Badge. Über <strong>Entsperren</strong> kann die Sperre manuell aufgehoben werden.</div></div>
                <div class="help-tip"><i class="bi bi-envelope me-1"></i>Bei jeder Sperre geht eine E-Mail mit dem vollständigen Protokoll der Fehlversuche an den Administrator.</div>
            </div>
        </div>
    </div>

    <div class="help-module-card">
        <div class="help-module-header">
            <div class="help-module-icon" style="background:rgba(22,163,74,.1);color:#16a34a;">
                <i class="bi bi-clock-history"></i>
            </div>
            <div>
                <div class="help-module-name">CRON-Status</div>
                <div class="help-module-tagline">Automatische Hintergrundprozesse überwachen und Logs auswerten</div>
            </div>
        </div>
        <div class="row g-4">
            <div class="col-md-6">
                <div class="help-step"><div class="help-step-num">1</div><div class="help-step-body">Tab <strong>Job-Übersicht</strong>: alle konfigurierten Cron-Jobs mit Status, letztem Lauf und Notiz auf einen Blick.</div></div>
                <div class="help-step"><div class="help-step-num">2</div><div class="help-step-body">Zeilen mit Status WARN, ERROR, STALE oder MISSING sind anklickbar → relevante Log-Ausschnitte erscheinen in einem Modal.</div></div>
                <div class="help-step"><div class="help-step-num">3</div><div class="help-step-body">Tab <strong>Aggregiertes Log</strong>: durchsuchbares Gesamtprotokoll aller Jobs der letzten 24 Stunden (15 MB+, server-seitig paginiert).</div></div>
            </div>
            <div class="col-md-6">
                <p class="fw-semibold small text-muted text-uppercase mb-2" style="letter-spacing:.05em;">Status-Bedeutung</p>
                <div class="route-row"><span class="badge bg-success me-1">OK</span><span class="route-desc">Lauf aktuell, keine Fehler-Marker</span></div>
                <div class="route-row"><span class="badge bg-warning text-dark me-1">WARN</span><span class="route-desc">Fehler-Keywords in letzten 50 Log-Zeilen</span></div>
                <div class="route-row"><span class="badge bg-danger me-1">ERROR</span><span class="route-desc">.error-Datei gefüllt</span></div>
                <div class="route-row"><span class="badge bg-secondary me-1">STALE</span><span class="route-desc">Kein Lauf in den letzten 24 Stunden</span></div>
                <div class="route-row"><span class="badge bg-dark me-1">MISSING</span><span class="route-desc">Logfile existiert nicht</span></div>
            </div>
        </div>
    </div>
    <?php endif; ?>

</div><!-- /pane-user -->


<!-- ═══════════════════════════════════════════════════════════
     PANE 2: FAQ
     ═══════════════════════════════════════════════════════════ -->
<div class="help-pane" id="pane-faq">
    <div style="max-width:720px;">

    <?php
    $faqs = [
        ['Wie setze ich das Passwort eines Mitglieds zurück?',
         'Mitglied öffnen → <strong>Bearbeiten</strong> → Feld <em>Passwort</em> neu befüllen → Speichern. Alternativ über <strong>Zugangsdaten senden</strong> eine E-Mail mit einem Magic-Link verschicken, der 72 Stunden gültig ist und nur einmal verwendet werden kann.'],
        ['Was bedeutet der Normal-/Experte-Modus beim Anlegen?',
         'Im Normal-Modus werden nur die wichtigsten Pflichtfelder angezeigt (ID, Name, Adresse, E-Mail, Passwort). Im Experte-Modus sind alle zusätzlichen Felder wie Benutzername, User-ID, Rolle, Quelle, Neue Adresse und Historie sichtbar. Die Präferenz wird im Browser gespeichert.'],
        ['Warum erhalte ich eine Duplikat-Warnung beim Anlegen?',
         'Das System prüft vor dem Speichern, ob ein Mitglied mit derselben E-Mail-Adresse oder ID bereits existiert. Bei einem Fund erscheint ein Bestätigungsdialog mit dem gefundenen Datensatz. Sie können trotzdem fortfahren oder abbrechen.'],
        ['Wie lange sind Magic-Links gültig?',
         'Magic-Links in den Zugangsdaten-E-Mails sind <strong>72 Stunden</strong> gültig und können nur <strong>einmal</strong> verwendet werden. Nach dem ersten Login wird der Link automatisch entwertet.'],
        ['Was passiert bei einer Login-Sperre?',
         'Nach 3 Fehlversuchen wird der Benutzer für 5 Minuten gesperrt (Stufe 1). Nach 3 weiteren Fehlversuchen folgt eine 24-Stunden-Sperre (Stufe 2). Bei jeder Sperre erhält der Administrator eine E-Mail mit dem vollständigen Protokoll der Anmeldeversuche inkl. IP-Adressen.'],
        ['Kann ich Sprechstunden-Anfragen mehreren Personen zuweisen?',
         'Derzeit wird eine Anfrage übernommen sobald sie jemand auf <em>In Bearbeitung</em> setzt. Eine explizite Mehrfachzuweisung ist nicht vorgesehen. Der Name des bearbeitenden Nutzers wird intern gespeichert.'],
        ['Warum zeigt der CRON-Status „STALE"?',
         'STALE bedeutet, dass die Log-Datei des Jobs seit mehr als 24 Stunden nicht mehr beschrieben wurde — der Job lief also in dieser Zeit nicht. Mögliche Ursachen: Cron-Daemon hängt, falscher Crontab-Eintrag, oder der Job läuft unter einem anderen User.'],
        ['Wie werden die Monatsangaben in der Sprechstunden-Analyse ermittelt?',
         'Alle Anfragen wurden als Bulk-Import angelegt (Datum 26.01.2026) — echte Eingangsdaten sind nicht verfügbar. Die Analyse sucht deshalb nach expliziten Monats-/Jahreszeiten-Nennungen im Fragetext selbst (z. B. „letzten Sommer", „Weihnachten").'],
        ['Wie exportiere ich die Sprechstunden-Analyse als PDF?',
         'Im Tab <strong>Analyse</strong> der Sprechstunde auf <strong>PDF-Export</strong> klicken. Es öffnet sich eine druckoptimierte Seite in einem neuen Tab. Dort <strong>Drucken / Als PDF speichern</strong> wählen und im Browser-Druckdialog als Ziel „Als PDF speichern" auswählen.'],
        ['Was ist der Unterschied zwischen Admin- und Operator-Rolle?',
         '<strong>Admin</strong> hat vollen Zugriff auf alle Module und Systemfunktionen (Benutzerverwaltung, CRON-Status). <strong>Operator</strong> sieht nur die Module, die ihm explizit freigeschaltet wurden. Bestehende Sessions ohne explizite Rolle werden rückwärtskompatibel als Admin behandelt.'],
        ['Was zeigt die Mitglieds-Historie genau?',
         'Die Historie durchsucht alle 167 Navision-Snapshot-Tabellen (<code class="inline">mitgliederliste-0</code> bis <code class="inline">mitgliederliste-166</code>) nach einer E-Mail-Adresse und baut daraus eine Zeitlinie. Jede Tabelle entspricht einem Exportzeitpunkt. Sichtbar sind: der initiale Zustand beim ersten Fund, alle Feldänderungen (alt → neu) zwischen Snapshots sowie Snapshots, in denen das Mitglied nicht vorhanden war. Felder wie UID, Timestamps und Token werden bewusst ausgeblendet.'],
        ['Was ist das KIS-System und warum sind die Daten schreibgeschützt?',
         'KIS ist ein eigenständiges System auf einem separaten Datenbankserver (HostEurope). Das Backend hat dort nur Leserechte — die Tabelle <code class="inline">mitgliederliste</code> wird direkt abgefragt. Änderungen müssen im KIS-System selbst vorgenommen werden. Der Datensatz-Schema entspricht dem der Navision-Snapshot-Tabellen (Navision-Feldnamen wie <code class="inline">No_</code>, <code class="inline">First Name</code>, <code class="inline">E-Mail</code>).'],
    ];
    foreach ($faqs as $i => $faq): ?>
    <div class="help-faq-item">
        <button class="help-faq-q" data-faq="<?= $i ?>">
            <span><?= $faq[0] ?></span>
            <i class="bi bi-chevron-down faq-arrow"></i>
        </button>
        <div class="help-faq-a" id="faq-a-<?= $i ?>"><?= $faq[1] ?></div>
    </div>
    <?php endforeach; ?>

    </div>
</div><!-- /pane-faq -->


<!-- ═══════════════════════════════════════════════════════════
     PANE 3: EXPERTENMODUS (nur Admin)
     ═══════════════════════════════════════════════════════════ -->
<?php if (isAdmin()): ?>
<div class="help-pane" id="pane-expert">

    <!-- Überblick -->
    <div class="expert-section">
        <div class="expert-section-title"><i class="bi bi-diagram-3"></i> Architektur-Überblick</div>
        <p class="small text-muted mb-3">Monolithisches PHP-Admin-Panel ohne Framework und ohne Build-Schritt. Alle Business-Logik liegt in einzelnen PHP-Dateien, Routing erfolgt über <code class="inline">$_GET['action']</code>.</p>
        <div class="row g-3">
            <div class="col-md-4">
                <div class="p-3 rounded border" style="background:#f8fafc;">
                    <div class="fw-bold small mb-2 text-muted text-uppercase" style="letter-spacing:.05em;">Backend</div>
                    <div class="small">PHP 8.1+ · Vanilla · kein Composer<br>PDO / MySQL · Prepared Statements<br>Session-Auth · CSRF-Token<br>SMTP-Mailer (custom, TLS/SSL)</div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="p-3 rounded border" style="background:#f8fafc;">
                    <div class="fw-bold small mb-2 text-muted text-uppercase" style="letter-spacing:.05em;">Frontend</div>
                    <div class="small">Bootstrap 5.3.3 (CDN)<br>Bootstrap Icons 1.11.3 (CDN)<br>Chart.js 4.5.1 (CDN, nur Reporting)<br>Leaflet 1.9.4 (CDN, nur Reporting)<br>Kein NPM, kein Bundler</div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="p-3 rounded border" style="background:#f8fafc;">
                    <div class="fw-bold small mb-2 text-muted text-uppercase" style="letter-spacing:.05em;">Infrastruktur</div>
                    <div class="small">MySQL/MariaDB via PDO<br>.env-Datei (hierarchisch mergend)<br>Cron-basierte Hintergrundprozesse<br>Logrotation via cron_report.php<br>SMTP-Versand (TLS/SSL)</div>
                </div>
            </div>
        </div>
    </div>

    <!-- Dateistruktur -->
    <div class="expert-section">
        <div class="expert-section-title"><i class="bi bi-folder2-open"></i> Dateistruktur</div>
        <div class="expert-file-tree">
            <div>📄 <span class="file-name">index.php</span> <span class="file-desc">~1750 Zeilen — Routing, alle Mitglieder-Handler und Views, Login, Home, Dashboard</span></div>
            <div>📄 <span class="file-name">config.php</span> <span class="file-desc">PDO-Setup, Session, CSRF, .env-Loader, Flash-Messages, Brute-Force-Schutz, CRON-Summary</span></div>
            <div>📄 <span class="file-name">layout.php</span> <span class="file-desc">layoutStart() / layoutEnd() — HTML-Wrapper, Sidebar-Navigation, globale Styles</span></div>
            <div>📄 <span class="file-name">mailer.php</span> <span class="file-desc">SmtpMailer-Klasse — eigene SMTP-Implementierung mit TLS/SSL, kein PHPMailer</span></div>
            <div>📄 <span class="file-name">sprechstunde.php</span> <span class="file-desc">Beratungsanfragen — CRUD, Status-Workflow, E-Mail-Antwort, Upload, Analyse, PDF-Export</span></div>
            <div>📄 <span class="file-name">reporting.php</span> <span class="file-desc">Reporting-Frontend — KPI-Picker, Grafiken (Chart.js), Karte (Leaflet), Newsletter, STS-GOB</span></div>
            <div>📄 <span class="file-name">reporting_api.php</span> <span class="file-desc">JSON-API für Reporting — Routen: kpis, chart, analysis, map, newsletter, stsgob, order</span></div>
            <div>📄 <span class="file-name">fundraisingbox.php</span> <span class="file-desc">FundraisingBox-Frontend — Transaktionsliste, Sync-UI, Abgleich</span></div>
            <div>📄 <span class="file-name">fundraisingbox_api.php</span> <span class="file-desc">FundraisingBox-API-Proxy und Sync-Logik</span></div>
            <div>📄 <span class="file-name">history.php</span> <span class="file-desc">Mitglieds-Historie — durchsucht 167 mitgliederliste-N-Snapshots, Zeitlinie mit Diff-Ansicht, Index-Verwaltung</span></div>
            <div>📄 <span class="file-name">kis.php</span> <span class="file-desc">KIS-Mitgliederliste — schreibgeschützte Ansicht der KIS-Datenbank (externer Server), Liste + Detailansicht</span></div>
            <div>📄 <span class="file-name">bestellungen.php</span> <span class="file-desc">KIS-Bestellungen — Tabelle z2 mit Navision-Übertragungsstatus aus orderstatus, Liste + Detailansicht</span></div>
            <div>📄 <span class="file-name">users.php</span> <span class="file-desc">Backend-Benutzerverwaltung — CRUD, Rollen, Module, Lockout-Reset, Magic-Link</span></div>
            <div>📄 <span class="file-name">cron.php</span> <span class="file-desc">CRON-Monitor — jobs.log-Viewer, aggregated.log mit Suche und Pagination, Modal-Details</span></div>
            <div>📄 <span class="file-name">help.php</span> <span class="file-desc">Diese Seite — Benutzerhandbuch, FAQ, technische Dokumentation</span></div>
            <div>📄 <span class="file-name">setup.php</span> <span class="file-desc">Einmalige Initialisierung — legt backend_user-Tabelle und ersten Admin an</span></div>
            <div>📄 <span class="file-name">.env</span> <span class="file-desc">Secrets — DB-Credentials, SMTP, Admin-Hash, CRON_LOG_DIR (nicht im Repo)</span></div>
            <div class="mt-2">📄 <span class="file-name">cron_report.php</span> <span class="file-desc" style="color:#9ca3af;">(auf Server) Generiert jobs.log + aggregated.log, Logrotation, läuft per Cron alle 5 min</span></div>
        </div>
    </div>

    <!-- Routing -->
    <div class="expert-section">
        <div class="expert-section-title"><i class="bi bi-signpost-split"></i> Routing-Schema</div>
        <div class="row g-3">
            <div class="col-md-6">
                <div class="small fw-semibold text-muted mb-2">index.php · <code class="inline">?action=</code></div>
                <div class="route-row"><span class="expert-badge eb-get">GET</span><span class="route-path">login / logout</span></div>
                <div class="route-row"><span class="expert-badge eb-get">GET</span><span class="route-path">home · dashboard · list · search</span></div>
                <div class="route-row"><span class="expert-badge eb-get">GET</span><span class="route-path">view · create · edit · export</span></div>
                <div class="route-row"><span class="expert-badge eb-post">POST</span><span class="route-path">create · edit · delete</span></div>
                <div class="route-row"><span class="expert-badge eb-get">AJAX</span><span class="route-path">check_email · check_id · check_duplicate</span></div>
                <div class="route-row"><span class="expert-badge eb-get">GET</span><span class="route-path">autologin</span><span class="route-desc ms-1">(public, Token-validiert)</span></div>
                <div class="small fw-semibold text-muted mb-2 mt-3">sprechstunde.php · <code class="inline">?action=</code></div>
                <div class="route-row"><span class="expert-badge eb-get">GET</span><span class="route-path">list · view · activity · analyse · analyse_export</span></div>
                <div class="route-row"><span class="expert-badge eb-post">POST</span><span class="route-path">set_status · save_draft · send_email · upload · delete_file</span></div>
            </div>
            <div class="col-md-6">
                <div class="small fw-semibold text-muted mb-2">reporting_api.php · <code class="inline">?route=</code></div>
                <div class="route-row"><span class="expert-badge eb-get">GET</span><span class="route-path">kpis</span><span class="route-desc ms-1">from, to → members/donations/orders</span></div>
                <div class="route-row"><span class="expert-badge eb-get">GET</span><span class="route-path">chart</span><span class="route-desc ms-1">Zeitreihe für Diagramme</span></div>
                <div class="route-row"><span class="expert-badge eb-get">GET</span><span class="route-path">analysis</span><span class="route-desc ms-1">Insights, Wochentag, Monat</span></div>
                <div class="route-row"><span class="expert-badge eb-get">GET</span><span class="route-path">map</span><span class="route-desc ms-1">Geo-Koordinaten für Leaflet</span></div>
                <div class="route-row"><span class="expert-badge eb-get">GET</span><span class="route-path">newsletter · order · stsgob · stsgob_detail</span></div>
                <div class="route-row"><span class="expert-badge eb-post">POST</span><span class="route-path">newsletter_send</span></div>
                <div class="small fw-semibold text-muted mb-2 mt-3">users.php · <code class="inline">?action=</code></div>
                <div class="route-row"><span class="expert-badge eb-get">GET</span><span class="route-path">list · create · edit · send_creds</span></div>
                <div class="route-row"><span class="expert-badge eb-post">POST</span><span class="route-path">create · edit · delete · unlock_user</span></div>
            </div>
        </div>
    </div>

    <!-- Datenbank -->
    <div class="expert-section">
        <div class="expert-section-title"><i class="bi bi-database"></i> Datenbank-Schema (Kerntabellen)</div>
        <div class="row g-3">
            <div class="col-md-6">
                <div class="db-table-name"><i class="bi bi-table me-1 text-primary"></i>user <span class="text-muted fw-normal">(DHSADAPTER_STAGE @ app01-live)</span></div>
                <div class="db-col">uid <span>AUTO_INCREMENT PK</span></div>
                <div class="db-col">id <span>Mitglieds-ID</span></div>
                <div class="db-col">firstname, lastname, name, salutation, title</div>
                <div class="db-col">email, username, userid, password <span>(gehashed)</span></div>
                <div class="db-col">street, streetno, zipcode, city, country</div>
                <div class="db-col">streetneu, housenumberneu, zipcodeneu, cityneu, countryneu <span>(neue Adresse)</span></div>
                <div class="db-col">status, role, newsletter, source, protected_user</div>
                <div class="db-col">history, timestamp, access_token, onetimetoken</div>

                <div class="db-table-name mt-3"><i class="bi bi-table me-1 text-success"></i>consultation</div>
                <div class="db-col">id, consultationuuid, userid, birthdate, height, weight</div>
                <div class="db-col">title, issue, question <span>TEXT</span></div>
                <div class="db-col">status <span>new|in_progress|answered|completed</span></div>
                <div class="db-col">assigned_to, taken_at, completed_at, duration_seconds</div>
                <div class="db-col">mail_sent, fileuuidsstring, created_at, updated_at</div>

                <div class="db-table-name mt-3"><i class="bi bi-table me-1 text-success"></i>consultation_reply</div>
                <div class="db-col">id, consultation_id <span>FK</span></div>
                <div class="db-col">reply_text <span>TEXT</span></div>
                <div class="db-col">draft_saved_at, sent_at, sent_by</div>
            </div>
            <div class="col-md-6">
                <div class="db-table-name"><i class="bi bi-table me-1 text-warning"></i>backend_user</div>
                <div class="db-col">id, username, password_hash, email</div>
                <div class="db-col">role <span>admin|operator</span></div>
                <div class="db-col">modules <span>JSON-Array erlaubter Module</span></div>
                <div class="db-col">is_active, created_at, updated_at</div>

                <div class="db-table-name mt-3"><i class="bi bi-table me-1 text-warning"></i>backend_autologin_tokens</div>
                <div class="db-col">id, token <span>UNIQUE, 64 Hex-Zeichen</span></div>
                <div class="db-col">user_id <span>FK → backend_user</span></div>
                <div class="db-col">expires_at <span>NOW() + 72h</span></div>
                <div class="db-col">used_at <span>NULL = noch gültig, Single-Use</span></div>
                <div class="db-col">created_at</div>

                <div class="db-table-name mt-3"><i class="bi bi-table me-1 text-danger"></i>login_attempts</div>
                <div class="db-col">id, username, ip_address, user_agent</div>
                <div class="db-col">attempted_at <span>TIMESTAMP</span></div>

                <div class="db-table-name mt-3"><i class="bi bi-table me-1 text-danger"></i>login_lockouts</div>
                <div class="db-col">username <span>PK</span></div>
                <div class="db-col">locked_until <span>DATETIME</span></div>
                <div class="db-col">level <span>1 = 5min · 2 = 24h</span></div>
                <div class="db-col">lock_started, updated_at</div>
            </div>
        </div>
    </div>

    <!-- Sicherheit -->
    <div class="expert-section">
        <div class="expert-section-title"><i class="bi bi-shield-lock"></i> Sicherheitsmodell</div>
        <div class="row g-3">
            <div class="col-md-6">
                <div class="security-item"><i class="bi bi-check-circle-fill security-icon"></i><div class="security-body"><strong>CSRF-Schutz</strong> — Alle POST-Requests prüfen <code class="inline">$_POST['csrf_token']</code> via <code class="inline">hash_equals()</code>. Token wird pro Session erzeugt (<code class="inline">bin2hex(random_bytes(32))</code>).</div></div>
                <div class="security-item"><i class="bi bi-check-circle-fill security-icon"></i><div class="security-body"><strong>XSS-Schutz</strong> — Alle Ausgaben laufen durch <code class="inline">e()</code> (<code class="inline">htmlspecialchars</code>, ENT_QUOTES, UTF-8). JSON in &lt;script&gt;-Tags verwendet <code class="inline">JSON_HEX_TAG</code>.</div></div>
                <div class="security-item"><i class="bi bi-check-circle-fill security-icon"></i><div class="security-body"><strong>SQL-Injection</strong> — Ausschließlich PDO Prepared Statements. <code class="inline">PDO::ATTR_EMULATE_PREPARES = false</code> erzwingt echte Parameter-Bindung.</div></div>
                <div class="security-item"><i class="bi bi-check-circle-fill security-icon"></i><div class="security-body"><strong>Passwörter</strong> — Gespeichert als <code class="inline">password_hash()</code>-Hashes (bcrypt). Admin-Passwort aus <code class="inline">.env</code> als Hash.</div></div>
            </div>
            <div class="col-md-6">
                <div class="security-item"><i class="bi bi-check-circle-fill security-icon"></i><div class="security-body"><strong>Session-Auth</strong> — <code class="inline">requireLogin()</code> / <code class="inline">requireModule()</code> vor jedem Handler. Session-Daten: <code class="inline">admin_logged_in</code>, <code class="inline">admin_role</code>, <code class="inline">admin_modules</code>.</div></div>
                <div class="security-item"><i class="bi bi-check-circle-fill security-icon"></i><div class="security-body"><strong>Brute-Force-Schutz</strong> — 3 Fehlversuche → 5-Min-Sperre (Stufe 1). Weitere 3 → 24h-Sperre (Stufe 2). Zähler resettet sich bei neuem Lock-Start.</div></div>
                <div class="security-item"><i class="bi bi-check-circle-fill security-icon"></i><div class="security-body"><strong>Magic-Links</strong> — 72h TTL, Single-Use (<code class="inline">used_at IS NULL</code>), JOIN mit <code class="inline">is_active = 1</code> bei Validierung. Token = <code class="inline">bin2hex(random_bytes(32))</code>.</div></div>
                <div class="security-item"><i class="bi bi-check-circle-fill security-icon"></i><div class="security-body"><strong>Shell-Kommandos</strong> — Nur in <code class="inline">cron.php</code> für Log-Lesen. Eingaben werden durch Whitelist-Regex validiert, bevor sie in <code class="inline">shell_exec()</code> verwendet werden.</div></div>
            </div>
        </div>
    </div>

    <!-- .env Variablen -->
    <div class="expert-section">
        <div class="expert-section-title"><i class="bi bi-key"></i> .env-Konfiguration</div>
        <p class="small text-muted mb-3">Zwei .env-Dateien werden gemergt: lokale <code class="inline">.env</code> als Basis, übergeordnete (Parent-Dir) überschreibt bei Konflikten. Projekt-spezifische Keys wie <code class="inline">CRON_LOG_DIR</code> bleiben erhalten.</p>
        <dl class="expert-kv">
            <dt>DB_ORIGIN</dt><dd>Schlüsselkürzel für DB-Host-Auswahl (z. B. <code class="inline">lokal</code> oder <code class="inline">live</code>)</dd>
            <dt>DB_HOST_{ORIGIN}</dt><dd>Datenbank-Hostname</dd>
            <dt>DB_PORT_{ORIGIN}</dt><dd>Port (Standard: 3306)</dd>
            <dt>DB_NAME_{ORIGIN}</dt><dd>Datenbankname (z. B. DHSADAPTER_STAGE)</dd>
            <dt>DB_USER_{ORIGIN}</dt><dd>Datenbank-Benutzer</dd>
            <dt>DB_PASS_{ORIGIN}</dt><dd>Datenbank-Passwort</dd>
            <dt>SMTP_HOST</dt><dd>SMTP-Servername</dd>
            <dt>SMTP_PORT</dt><dd>587 (STARTTLS) oder 465 (SSL)</dd>
            <dt>SMTP_USER</dt><dd>SMTP-Benutzername / Absender-Adresse</dd>
            <dt>SMTP_PASS</dt><dd>SMTP-Passwort</dd>
            <dt>SMTP_FROM</dt><dd>Absender-Name im E-Mail-Header</dd>
            <dt>ADMIN_HASH</dt><dd>bcrypt-Hash des Admin-Passworts (aus <code class="inline">password_hash()</code>)</dd>
            <dt>CRON_LOG_DIR</dt><dd>Pfad zum Verzeichnis mit jobs.log und aggregated.log</dd>
            <dt>DB_HOST_kis</dt><dd>Hostname des KIS-Datenbankservers</dd>
            <dt>DB_NAME_kis</dt><dd>KIS-Datenbankname</dd>
            <dt>DB_USER_kis / DB_PASS_kis</dt><dd>KIS-Zugangsdaten (Leserechte)</dd>
        </dl>
    </div>

    <!-- Cron-Setup -->
    <div class="expert-section">
        <div class="expert-section-title"><i class="bi bi-terminal"></i> CRON-Setup</div>
        <p class="small text-muted mb-2">Empfohlener Crontab-Eintrag für den Report-Generator:</p>
        <div style="background:#0d1117;color:#e6edf3;font-family:monospace;font-size:.8rem;padding:1rem 1.2rem;border-radius:8px;line-height:1.7;overflow-x:auto;">
            <span style="color:#8b949e;"># Cron-Report alle 5 Minuten generieren</span><br>
            */5 * * * * /usr/bin/php /data/app/vhosts/adapter/_/topics/cron_report/cron_report.php<br>
            &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&gt;&gt; /data/app/vhosts/adapter/_/logs/_report/cron_report.runlog 2&gt;&amp;1
        </div>
        <p class="small text-muted mt-3 mb-2">Der Report-Generator erzeugt:</p>
        <dl class="expert-kv">
            <dt>jobs.log</dt><dd>~3 KB · Tabelle aller Jobs mit Status, Schedule, Last-Run, Notiz</dd>
            <dt>aggregated.log</dt><dd>15 MB+ · Chronologisch gemergte Zeilen aller Job-Logs (letzte 24h)</dd>
            <dt>*.1 … *.5</dt><dd>Rotierte Snapshots (logrotate-Style, ROTATE_KEEP = 5)</dd>
        </dl>
        <div class="help-warn mt-2"><i class="bi bi-exclamation-triangle me-1"></i><strong>Bekanntes Issue (behoben):</strong> <code class="inline">preg_split('/\R/u', ...)</code> in <code class="inline">tailLines()</code> gab <code class="inline">false</code> zurück bei Logs mit ungültigen UTF-8-Sequenzen. Fix: <code class="inline">/u</code>-Flag entfernt, Fallback <code class="inline">?: []</code> ergänzt.</div>
    </div>

    <!-- Schlüsselmuster -->
    <div class="expert-section">
        <div class="expert-section-title"><i class="bi bi-puzzle"></i> Wichtige Code-Muster</div>
        <div class="row g-3">
            <div class="col-md-6">
                <div class="small fw-semibold mb-2">getPostData() in index.php</div>
                <div class="small text-muted">Extrahiert und trimmt alle 25 POST-Felder des Mitglieder-Formulars in einem Schritt. Basis für Create und Edit.</div>
                <div class="small fw-semibold mb-2 mt-3">Auto-Korrektur leerer Token</div>
                <div class="small text-muted">Beim Edit werden leere <code class="inline">access_token</code> / <code class="inline">onetimetoken</code> automatisch auf den in <code class="inline">DEFAULT_MEMBER_CREDENTIAL</code> konfigurierten Initialwert gesetzt.</div>
                <div class="small fw-semibold mb-2 mt-3">Duplikat-Erkennung (3-stufig)</div>
                <div class="small text-muted">1. JS-Live-Preview beim Tippen → 2. Server-Check vor Submit → 3. Bestätigungsflow mit Detailanzeige des Duplikats.</div>
            </div>
            <div class="col-md-6">
                <div class="small fw-semibold mb-2">Großes Log-Handling (cron.php)</div>
                <div class="small text-muted"><code class="inline">shell_exec('grep -F ... | head -n 500')</code> für Suche — nie die gesamte Datei laden. <code class="inline">wc -l</code> für Zeilenanzahl, <code class="inline">tail | head</code> für Pagination.</div>
                <div class="small fw-semibold mb-2 mt-3">Konsistente Job-Farben</div>
                <div class="small text-muted"><code class="inline">abs(crc32($jobName)) % count($palette)</code> → stabiler Farbindex pro Job-Name, ohne Zustandsspeicherung.</div>
                <div class="small fw-semibold mb-2 mt-3">Keyword-Analyse (sprechstunde.php)</div>
                <div class="small text-muted">Einzelne SQL-Query mit <code class="inline">SUM(question LIKE '%kw%')</code> für alle 12 Monate. OR-Cluster via <code class="inline">ssClusterCount()</code> / <code class="inline">ssLike()</code>.</div>
            </div>
        </div>
    </div>

</div><!-- /pane-expert -->
<?php endif; ?>

<!-- ═══════════════════════════════════════════════════════════
     PANE 4: SYSTEMDOKU
     ═══════════════════════════════════════════════════════════ -->
<?php if (hasModule('fundraisingbox')): ?>
<div class="help-pane" id="pane-doku">

    <!-- Dokument-Liste -->
    <div class="help-module-card mb-3" style="padding:1rem 1.4rem;">
        <div class="help-module-header mb-0" style="border:none;padding:0;">
            <div class="help-module-icon" style="background:rgba(13,202,240,.1);color:#0dcaf0;">
                <i class="bi bi-file-earmark-text-fill"></i>
            </div>
            <div class="flex-grow-1">
                <div class="help-module-name">FRB Mailer Proxy</div>
                <div class="help-module-tagline">
                    Ablauf · Parameter · Mailing · Redirects · Logging · Troubleshooting
                    <span class="ms-2 text-muted" style="font-size:.75rem;">Stand: 29.04.2026</span>
                </div>
            </div>
            <a href="help/admin_technische_dokumentation_frb_mailer.html"
               target="_blank"
               class="btn btn-outline-secondary btn-sm ms-3 flex-shrink-0">
                <i class="bi bi-box-arrow-up-right me-1"></i>Neues Tab
            </a>
        </div>
    </div>

    <!-- Inline-Iframe -->
    <iframe
        src="help/admin_technische_dokumentation_frb_mailer.html"
        id="doku-iframe"
        style="width:100%; height:calc(100vh - 295px); min-height:520px;
               border:1px solid #e5e7eb; border-radius:10px; display:block;
               background:#f7f8fa;"
        title="FRB Mailer Proxy — Technische Dokumentation"
        loading="lazy">
    </iframe>

</div>
<?php endif; ?>

<script>
(function () {
    // Tab-Switching
    const btns  = document.querySelectorAll('.help-tab-btn');
    const panes = document.querySelectorAll('.help-pane');
    const LSKEY = 'helpActiveTab';

    function activateTab(id) {
        btns.forEach(b  => b.classList.toggle('active',  b.dataset.pane === id));
        panes.forEach(p => p.classList.toggle('active', p.id === 'pane-' + id));
        try { localStorage.setItem(LSKEY, id); } catch(e) {}
    }

    btns.forEach(btn => btn.addEventListener('click', () => activateTab(btn.dataset.pane)));

    // Restore last tab
    try {
        const last = localStorage.getItem(LSKEY);
        if (last && document.getElementById('pane-' + last)) activateTab(last);
    } catch(e) {}

    // FAQ accordion
    document.querySelectorAll('.help-faq-q').forEach(btn => {
        btn.addEventListener('click', function() {
            const id  = this.dataset.faq;
            const ans = document.getElementById('faq-a-' + id);
            const open = ans.style.display === 'block';
            // close all
            document.querySelectorAll('.help-faq-a').forEach(a => a.style.display = 'none');
            document.querySelectorAll('.help-faq-q').forEach(b => b.classList.remove('open'));
            if (!open) {
                ans.style.display = 'block';
                this.classList.add('open');
            }
        });
    });
})();
</script>

<?php layoutEnd(); ?>
