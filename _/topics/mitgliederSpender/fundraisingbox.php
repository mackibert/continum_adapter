<?php
require_once __DIR__ . '/config.php';
requireModule('fundraisingbox');

// ── Admin-Layout-Modus ────────────────────────────────────────────────────────
if (!isset($_GET['frame'])) {
    require_once __DIR__ . '/layout.php';
    layoutStart('FundraisingBox', 'fundraisingbox', 'fundraisingbox');
    ?>
    <div style="margin: -1.5rem -2rem 0; display:flex; flex-direction:column;">
        <iframe
            id="frb-iframe"
            src="fundraisingbox.php?frame=1"
            style="width:100%; border:none; display:block;"
            title="FundraisingBox Dashboard"
            allowfullscreen>
        </iframe>
    </div>
    <?php
    layoutEnd('
        (function(){
            const iframe = document.getElementById("frb-iframe");
            function resize() {
                const top = iframe.getBoundingClientRect().top + window.scrollY;
                iframe.style.height = (window.innerHeight - top) + "px";
            }
            resize();
            window.addEventListener("load",   resize);
            window.addEventListener("resize", resize);
        })();
    ');
    exit;
}

// ── Frame-Modus (?frame=1) — eigenständige SPA ────────────────────────────────
?><!DOCTYPE html>
<html lang="de">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>FundraisingBox</title>
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
  <style>
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background: #f5f7fa; color: #333; font-size: 14px; }
    .container { max-width: 1400px; margin: 0 auto; padding: 16px 20px 40px; }

    /* Tabs */
    .tabs { display: flex; gap: 4px; margin-bottom: 20px; border-bottom: 2px solid #dee2e6; padding-bottom: 0; }
    .tab { padding: 10px 18px; background: transparent; border: none; border-bottom: 3px solid transparent; cursor: pointer; font-size: 14px; font-weight: 500; color: #666; margin-bottom: -2px; transition: color .15s, border-color .15s; }
    .tab.active { color: #C8001A; border-bottom-color: #C8001A; font-weight: 600; }
    .tab:hover:not(.active) { color: #333; }

    /* Panels */
    .panel { display: none; }
    .panel.active { display: block; }

    /* Forms */
    .form-row { display: flex; gap: 10px; align-items: flex-end; flex-wrap: wrap; margin-bottom: 14px; }
    .form-group { display: flex; flex-direction: column; gap: 4px; }
    .form-group label { font-size: 11px; font-weight: 600; color: #888; text-transform: uppercase; letter-spacing: 0.5px; }
    input[type="text"], input[type="date"], input[type="email"], input[type="number"] {
      padding: 7px 11px; border: 1px solid #ccc; border-radius: 5px; font-size: 13px; min-width: 160px; background: #fff;
    }
    input:focus { outline: none; border-color: #C8001A; box-shadow: 0 0 0 2px rgba(200,0,26,.12); }

    /* Buttons */
    .btn { padding: 7px 16px; border: none; border-radius: 5px; cursor: pointer; font-size: 13px; font-weight: 500; transition: background .15s, opacity .15s; }
    .btn-primary { background: #C8001A; color: #fff; }
    .btn-primary:hover { background: #a8001a; }
    .btn-success { background: #198754; color: #fff; }
    .btn-success:hover { background: #146c43; }
    .btn-warning { background: #fd7e14; color: #fff; }
    .btn-warning:hover { background: #e8650a; }
    .btn-secondary { background: #6c757d; color: #fff; }
    .btn-secondary:hover { background: #5a6268; }
    .btn-sm { padding: 4px 10px; font-size: 12px; }
    .btn:disabled { opacity: 0.55; cursor: not-allowed; }

    /* Section */
    .section-title { font-size: 15px; font-weight: 600; color: #2c3e50; margin-bottom: 14px; padding-bottom: 8px; border-bottom: 1px solid #eee; }

    /* Status */
    .status { padding: 10px 14px; border-radius: 5px; margin-bottom: 14px; font-size: 13px; display: none; }
    .status.info    { display: block; background: #e8f4fd; color: #1a6a9a; border: 1px solid #aed6f1; }
    .status.success { display: block; background: #e8f8f0; color: #155724; border: 1px solid #a9dfbf; }
    .status.error   { display: block; background: #fce8ea; color: #7b1020; border: 1px solid #f5a5ab; }
    .status.loading { display: block; background: #fef9e7; color: #856404; border: 1px solid #f9e79f; }

    /* Table */
    .table-wrap { overflow-x: auto; margin-top: 12px; }
    table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
    th { background: #f8f9fa; padding: 9px 11px; text-align: left; font-weight: 600; color: #555; border-bottom: 2px solid #dee2e6; white-space: nowrap; }
    td { padding: 7px 11px; border-bottom: 1px solid #f0f0f0; }
    tr:hover td { background: #fafafa; }
    .empty { text-align: center; padding: 36px; color: #aaa; font-size: 13px; }

    /* Badge */
    .badge { display: inline-block; padding: 2px 7px; border-radius: 10px; font-size: 10px; font-weight: 700; }
    .badge-recurring { background: #ede7f6; color: #5e35b1; }
    .badge-single    { background: #e8f5e9; color: #2e7d32; }

    /* Stats */
    .stats { display: flex; gap: 12px; margin-bottom: 16px; flex-wrap: wrap; }
    .stat-card { background: #fff; border: 1px solid #e9ecef; border-radius: 8px; padding: 14px 18px; flex: 1; min-width: 120px; }
    .stat-card .number { font-size: 26px; font-weight: 700; color: #C8001A; }
    .stat-card .label  { font-size: 11px; color: #888; text-transform: uppercase; margin-top: 3px; }

    /* Modal */
    .modal-overlay { display: none; position: fixed; inset: 0; background: rgba(0,0,0,.42); z-index: 200; justify-content: center; align-items: center; }
    .modal-overlay.active { display: flex; }
    .modal { background: #fff; border-radius: 8px; padding: 22px; max-width: 700px; width: 90%; max-height: 80vh; overflow-y: auto; position: relative; }
    .modal h3 { margin-bottom: 14px; font-size: 16px; color: #C8001A; }
    .modal-close { position: absolute; top: 10px; right: 14px; background: none; border: none; font-size: 22px; cursor: pointer; color: #aaa; line-height: 1; }
    .detail-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 6px 18px; }
    .detail-grid dt { font-weight: 600; color: #777; font-size: 11px; text-transform: uppercase; }
    .detail-grid dd { margin-bottom: 6px; font-size: 13px; word-break: break-word; }

    /* Reconcile */
    .reconcile-hint { color: #666; font-size: 13px; margin-bottom: 14px; line-height: 1.6; }
    .progress-bar-wrap { background: #e9ecef; border-radius: 4px; height: 7px; margin-top: 6px; overflow: hidden; }
    .progress-bar { background: #198754; height: 100%; transition: width .3s; }
    tr.clickable { cursor: pointer; }
    tr.clickable:hover td { background: #fef0f1; }
    tr.selected td { background: #fde8ea !important; }

    /* Drawer */
    .detail-drawer { display: none; position: fixed; top: 0; right: 0; height: 100vh; width: 520px; max-width: 95vw; background: #fff; box-shadow: -4px 0 20px rgba(0,0,0,.14); z-index: 300; overflow-y: auto; flex-direction: column; }
    .detail-drawer.open { display: flex; }
    .drawer-header { display: flex; align-items: center; justify-content: space-between; padding: 14px 18px; border-bottom: 1px solid #eee; position: sticky; top: 0; background: #fff; z-index: 1; }
    .drawer-header h3 { font-size: 14px; font-weight: 600; color: #C8001A; }
    .drawer-close { background: none; border: none; font-size: 20px; cursor: pointer; color: #aaa; }
    .drawer-body { padding: 18px; flex: 1; }
    .detail-block { margin-bottom: 22px; }
    .detail-block-title { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .6px; color: #888; margin-bottom: 8px; padding-bottom: 5px; border-bottom: 1px solid #eee; display: flex; align-items: center; gap: 8px; }
    .dot { width: 8px; height: 8px; border-radius: 50%; display: inline-block; }
    .dot-transaction { background: #C8001A; }
    .dot-frbobject   { background: #198754; }
    .dot-user        { background: #6f42c1; }
    .dot-person      { background: #fd7e14; }
    .dot-missing     { background: #aaa; }
    .kv-table { width: 100%; font-size: 12px; border-collapse: collapse; }
    .kv-table tr:hover td { background: #f9f9f9; }
    .kv-table td:first-child { width: 38%; font-weight: 600; color: #777; padding: 3px 6px 3px 0; vertical-align: top; }
    .kv-table td:last-child  { color: #333; padding: 3px 0; word-break: break-all; }
    .missing-block { background: #fdf3f2; border: 1px dashed #e74c3c; border-radius: 5px; padding: 12px 14px; color: #b02a37; font-size: 12px; }
    .drawer-email-badge { background: #fef0f1; color: #C8001A; border: 1px solid #f5c2c7; border-radius: 4px; padding: 5px 10px; font-size: 12px; margin-bottom: 14px; font-family: monospace; }
    .drawer-tid-label { font-family: monospace; font-size: 12px; color: #888; }

    /* ── Loading Overlay ── */
    .frb-overlay { display: none; position: fixed; inset: 0; background: rgba(15,15,25,.65); z-index: 900; align-items: center; justify-content: center; backdrop-filter: blur(3px); }
    .frb-overlay.active { display: flex; }
    .frb-ov-card {
      background: #fff; border-radius: 16px; padding: 36px 32px 28px; width: 500px; max-width: 93vw;
      text-align: center; box-shadow: 0 20px 60px rgba(0,0,0,.28); position: relative;
      animation: ov-in .18s ease;
    }
    @keyframes ov-in { from { opacity:0; transform:scale(.96) translateY(8px); } to { opacity:1; transform:none; } }
    .frb-ov-icon { width: 76px; height: 76px; margin: 0 auto 22px; display: flex; align-items: center; justify-content: center; }
    /* Spinner */
    .ov-spinner { width: 64px; height: 64px; border-radius: 50%; border: 6px solid #f0f0f0; border-top-color: #C8001A; animation: ov-spin .72s linear infinite; }
    @keyframes ov-spin { to { transform: rotate(360deg); } }
    /* State circles */
    .ov-circle { width: 64px; height: 64px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 28px; font-weight: 700; color: #fff; animation: ov-pop .25s cubic-bezier(.34,1.56,.64,1); }
    @keyframes ov-pop { from { transform: scale(0); } to { transform: scale(1); } }
    .ov-circle.success { background: #16a34a; }
    .ov-circle.error   { background: #dc2626; }
    /* Title / message */
    .frb-ov-title { font-size: 17px; font-weight: 700; color: #111827; margin-bottom: 6px; }
    .frb-ov-msg   { font-size: 13px; color: #6b7280; min-height: 20px; margin-bottom: 16px; }
    /* Step log */
    .frb-ov-steps { text-align: left; max-height: 200px; overflow-y: auto; border-top: 1px solid #f3f4f6; padding-top: 12px; margin-bottom: 12px; display: none; }
    .ov-step { display: flex; align-items: flex-start; gap: 9px; font-size: 12.5px; color: #374151; padding: 3px 0; animation: ov-fadein .2s ease; }
    @keyframes ov-fadein { from { opacity:0; transform:translateY(4px); } to { opacity:1; transform:none; } }
    .ov-step-ic { width: 18px; height: 18px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 10px; font-weight: 800; flex-shrink: 0; margin-top: 1px; }
    .ov-step.done  .ov-step-ic { background: #dcfce7; color: #16a34a; }
    .ov-step.error .ov-step-ic { background: #fef2f2; color: #dc2626; }
    .ov-step.info  .ov-step-ic { background: #eff6ff; color: #2563eb; }
    .ov-step.warn  .ov-step-ic { background: #fefce8; color: #ca8a04; }
    /* Timer + close */
    .frb-ov-timer { font-size: 11px; color: #9ca3af; margin-top: 4px; height: 16px; }
    .frb-ov-close { margin-top: 18px; display: none; }

    /* ── Lokale Daten Panel ── */
    .lo-search-bar { display:flex; gap:8px; align-items:flex-end; flex-wrap:wrap; background:#fff; border:1px solid #e9ecef; border-radius:8px; padding:14px 16px; margin-bottom:14px; }
    .lo-search-bar input[type="text"] { flex:1; min-width:200px; }
    .lo-chart-wrap { background:#fff; border:1px solid #e9ecef; border-radius:8px; padding:18px 20px; margin-bottom:14px; }
    .lo-chart-title { font-size:12px; font-weight:700; text-transform:uppercase; letter-spacing:.5px; color:#888; margin-bottom:12px; }
    .lo-chart-inner { position:relative; height:200px; }
    .lo-type-badge { display:inline-block; background:#fee2e2; color:#991b1b; border-radius:4px; padding:.1rem .35rem; font-size:.72rem; font-weight:700; white-space:nowrap; }
    .lo-pagination { display:flex; gap:6px; align-items:center; margin-top:12px; font-size:12px; color:#666; }
    .lo-pagination button { padding:4px 10px; border:1px solid #dee2e6; border-radius:4px; background:#fff; cursor:pointer; font-size:12px; }
    .lo-pagination button:hover:not(:disabled) { background:#f8f9fa; }
    .lo-pagination button:disabled { opacity:.45; cursor:not-allowed; }
    .lo-pagination .lo-pg-info { padding:0 6px; }
  </style>
</head>
<body>

<div class="container">

<div class="tabs">
  <button class="tab active" data-tab="sync">Sync</button>
  <button class="tab" data-tab="tx">Transaktionen</button>
  <button class="tab" data-tab="search">Suche</button>
  <button class="tab" data-tab="local">Lokale Daten</button>
  <button class="tab" data-tab="adapter">Adapter DB</button>
  <button class="tab" data-tab="reconcile">Abgleich</button>
  <button class="tab" data-tab="frb-user">FRB → User</button>
</div>

<!-- ─── SYNC ──────────────────────────────────────── -->
<div id="tab-sync" class="panel active">
  <div class="section-title">Daten von FundraisingBox synchronisieren</div>
  <div class="form-row" style="margin-bottom:8px;">
    <button class="btn btn-success" onclick="loadSyncTab()" id="btn-sync-recent">Aktualisieren</button>
    <button class="btn btn-warning" onclick="syncAll()">Alles synchronisieren</button>
  </div>
  <div class="form-row" style="align-items:flex-end;gap:10px;">
    <div class="form-group">
      <label>Datensätze pro Seite</label>
      <input type="number" id="sync-perpage" value="20" min="1" max="200" style="width:90px;">
    </div>
    <div class="form-group">
      <label>Seiten pro Ladevorgang</label>
      <input type="number" id="sync-pages" value="1" min="1" max="10" style="width:80px;">
    </div>
    <button class="btn btn-primary" onclick="syncPage(true)">Laden</button>
    <button class="btn btn-secondary" id="btn-load-more" onclick="syncPage(false)" style="display:none;">Weitere Daten laden</button>
  </div>
  <div id="sync-status" class="status"></div>
  <div id="sync-result"></div>
</div>

<!-- ─── SUCHE ─────────────────────────────────────── -->
<div id="tab-search" class="panel">
  <div class="section-title">FundraisingBox API durchsuchen</div>
  <div class="form-row">
    <div class="form-group"><label>E-Mail-Adresse</label><input type="email" id="search-email" placeholder="max@beispiel.de"></div>
    <button class="btn btn-primary" onclick="searchByEmail()">Personen suchen</button>
    <button class="btn btn-success" onclick="searchTransactionsByEmail()">Transaktionen suchen</button>
  </div>
  <div class="form-row" style="margin-top:6px;">
    <div class="form-group"><label>Transaktions-ID</label><input type="text" id="search-tid" placeholder="z.B. 123456"></div>
    <button class="btn btn-primary" onclick="searchByTransactionId()">Transaktion abrufen</button>
  </div>
  <div class="form-row" style="margin-top:6px;">
    <div class="form-group"><label>FRB-Token</label><input type="text" id="search-token" placeholder="Token aus FRB"></div>
    <button class="btn btn-primary" onclick="searchByToken()">Per Token abrufen</button>
  </div>
  <div id="search-status" class="status"></div>
  <div id="search-result"></div>
</div>

<!-- ─── TRANSAKTIONEN ─────────────────────────────── -->
<div id="tab-tx" class="panel">
  <!-- Datumsbereich aus der FRB-API laden -->
  <div class="section-title">Transaktionen aus FundraisingBox laden (Datumsbereich)</div>
  <div class="lo-search-bar">
    <div class="form-group"><label>Von</label><input type="date" id="tx-load-from"></div>
    <div class="form-group"><label>Bis</label><input type="date" id="tx-load-to"></div>
    <div style="display:flex;align-items:flex-end;">
      <button class="btn btn-success" onclick="txLoadRange()">Laden</button>
    </div>
  </div>
  <div id="tx-load-status" class="status"></div>

  <!-- Lokale Suche über die geladenen Transaktionen -->
  <div class="section-title" style="margin-top:18px;">Transaktionen durchsuchen (lokal)</div>
  <div class="lo-search-bar">
    <div class="form-group"><label>Von</label><input type="date" id="tx-from"></div>
    <div class="form-group"><label>Bis</label><input type="date" id="tx-to"></div>
    <div class="form-group" style="flex:1;min-width:180px;"><label>E-Mail</label><input type="text" id="tx-email" placeholder="Teil der E-Mail"></div>
    <div class="form-group" style="flex:1;min-width:160px;"><label>Nachname</label><input type="text" id="tx-lastname" placeholder="Teil des Nachnamens"></div>
    <div class="form-group" style="flex:1;min-width:170px;"><label>Quelle</label><input type="text" id="tx-source" placeholder="z. B. direkte_spende_dshf"></div>
    <div style="display:flex;gap:6px;align-items:flex-end;">
      <button class="btn btn-primary" onclick="txSearch(1)">Suchen</button>
      <button class="btn btn-secondary btn-sm" onclick="txClear()" title="Zurücksetzen">✕</button>
    </div>
  </div>
  <div id="tx-status" class="status"></div>
  <div id="tx-table-wrap" style="display:none;">
    <div class="table-wrap">
      <table id="tx-table">
        <thead>
          <tr>
            <th>Erstellt</th>
            <th>Name</th>
            <th>E-Mail</th>
            <th>Betrag</th>
            <th>Rhythmus</th>
            <th>Quelle</th>
            <th>Trans.-ID</th>
          </tr>
        </thead>
        <tbody id="tx-tbody"></tbody>
      </table>
    </div>
    <div class="lo-pagination" id="tx-pagination"></div>
  </div>
</div>

<!-- ─── LOKALE DATEN ──────────────────────────────── -->
<div id="tab-local" class="panel">
  <div class="section-title">Lokale Daten — frbobject</div>

  <!-- Suchleiste -->
  <div class="lo-search-bar">
    <div class="form-group" style="flex:1;min-width:200px;">
      <label>Volltextsuche</label>
      <input type="text" id="lo-q" placeholder="E-Mail, Name, Transaktions-ID, Typ, Stadt …">
    </div>
    <div class="form-group"><label>Von</label><input type="date" id="lo-from"></div>
    <div class="form-group"><label>Bis</label><input type="date" id="lo-to"></div>
    <div style="display:flex;gap:6px;align-items:flex-end;">
      <button class="btn btn-primary" onclick="loadLocalObjects(1)">Suchen</button>
      <button class="btn btn-secondary btn-sm" onclick="clearLocalObjects()" title="Zurücksetzen">✕</button>
    </div>
  </div>

  <!-- Chart -->
  <div class="lo-chart-wrap" id="lo-chart-wrap" style="display:none;">
    <div class="lo-chart-title">Verteilung nach Typ (fb_type_id)<span id="lo-chart-title-hint" style="color:#C8001A;font-weight:400"></span></div>
    <div class="lo-chart-inner"><canvas id="lo-type-chart"></canvas></div>
  </div>

  <div id="lo-status" class="status"></div>

  <!-- Tabelle -->
  <div id="lo-table-wrap" style="display:none;">
    <div class="table-wrap">
      <table id="lo-table">
        <thead>
          <tr>
            <th>Typ</th>
            <th>E-Mail</th>
            <th>Name</th>
            <th>Betrag</th>
            <th>Rhythmus</th>
            <th>Quelle</th>
            <th>Erstellt</th>
            <th>Trans.-ID</th>
          </tr>
        </thead>
        <tbody id="lo-tbody"></tbody>
      </table>
    </div>
    <div class="lo-pagination" id="lo-pagination"></div>
  </div>
</div>

<!-- ─── ADAPTER DB ────────────────────────────────── -->
<div id="tab-adapter" class="panel">
  <div class="section-title">Adapter-Datenbank (user + frbobject)</div>
  <div id="adapter-import-stats" class="stats" style="display:none;"></div>
  <div class="form-row">
    <div class="form-group"><label>E-Mail</label><input type="email" id="adapter-email" placeholder="max@beispiel.de"></div>
    <div class="form-group"><label>Name</label><input type="text" id="adapter-name" placeholder="Nachname oder Vorname"></div>
    <div class="form-group"><label>Mitglieds-ID</label><input type="text" id="adapter-id" placeholder="z.B. 1053183"></div>
    <button class="btn btn-primary" onclick="searchAdapterUsers()">User suchen</button>
    <button class="btn btn-success" onclick="searchAdapterFrb()">FRB-Objekte suchen</button>
  </div>
  <div id="adapter-status" class="status"></div>
  <div id="adapter-result"></div>
</div>

<!-- ─── ABGLEICH ─────────────────────────────────── -->
<div id="tab-reconcile" class="panel">
  <div class="section-title">Abgleich: transactions ↔ frbobjects</div>
  <p class="reconcile-hint">
    Prüft, welche Einträge aus der lokalen <strong>transactions</strong>-Tabelle (FRB API)
    noch keinen passenden Eintrag in der Adapter-<strong>frbobject</strong>-Tabelle haben.
  </p>
  <div class="form-row">
    <button class="btn btn-primary" onclick="loadReconcile()">Abgleich laden</button>
    <button class="btn btn-warning" id="btn-sync-latest" onclick="syncLatestAndReload()">Neue Daten holen</button>
    <button class="btn btn-success" id="btn-import-all" onclick="importAllMissing()" disabled>Alle fehlenden übernehmen</button>
  </div>
  <div id="reconcile-status" class="status"></div>
  <div id="reconcile-stats" class="stats" style="display:none;"></div>
  <div id="reconcile-result"></div>
</div>

<!-- ─── FRB → USER ABGLEICH ───────────────────────────────────────────────── -->
<div id="tab-frb-user" class="panel">
  <div class="section-title">Abgleich: frbobject → user (E-Mail nicht in user)</div>
  <div class="form-row" style="align-items:flex-end;gap:10px;">
    <div class="form-group">
      <label>Zeitraum (Wochen)</label>
      <input type="number" id="frbu-weeks" value="4" min="1" max="52" style="width:90px;">
    </div>
    <button class="btn btn-primary" onclick="loadFrbNotInUser()">Abgleich laden</button>
  </div>
  <div id="frbu-status" class="status"></div>
  <div id="frbu-stats" class="stats" style="display:none;"></div>
  <div id="frbu-result"></div>
</div>

</div><!-- /container -->

<!-- Detail Modal -->
<div class="modal-overlay" id="detail-modal">
  <div class="modal">
    <button class="modal-close" onclick="closeModal()">&times;</button>
    <h3 id="modal-title">Details</h3>
    <div id="modal-body"></div>
  </div>
</div>

<!-- Reconcile Detail Drawer -->
<div id="reconcile-drawer" class="detail-drawer">
  <div class="drawer-header">
    <h3>Transaction <span id="drawer-tid" class="drawer-tid-label"></span></h3>
    <button type="button" class="drawer-close" onclick="closeDrawer()">×</button>
  </div>
  <div class="drawer-body" id="drawer-body"></div>
</div>

<!-- ── Loading Overlay ── -->
<div id="frb-overlay" class="frb-overlay">
  <div class="frb-ov-card">
    <div class="frb-ov-icon" id="ov-icon">
      <div class="ov-spinner"></div>
    </div>
    <div class="frb-ov-title" id="ov-title">Bitte warten…</div>
    <div class="frb-ov-msg"   id="ov-msg"></div>
    <div class="frb-ov-steps" id="ov-steps"></div>
    <div class="frb-ov-timer" id="ov-timer"></div>
    <button class="btn btn-secondary frb-ov-close" id="ov-close" onclick="FrbOverlay.hide()">Schließen</button>
  </div>
</div>

<script>
// ─── API helper ───────────────────────────────────────────────────────────────
const BASE = 'fundraisingbox_api.php';

async function apiFetch(route, params = {}, method = 'GET') {
  const url = new URL(BASE, location.href);
  url.searchParams.set('route', route);
  Object.entries(params).forEach(([k, v]) => {
    if (v !== null && v !== undefined && v !== '') url.searchParams.set(k, String(v));
  });
  const opts = { method };
  if (method === 'POST') opts.headers = { 'Content-Type': 'application/json' };
  const res  = await fetch(url.toString(), opts);
  const data = await res.json().catch(() => null);
  if (!res.ok) {
    const msg = data?.error || data?.message || `HTTP ${res.status}: ${res.statusText}`;
    throw new Error(msg);
  }
  return data;
}

// ─── Tabs ─────────────────────────────────────────────────────────────────────
document.querySelectorAll('.tab').forEach(tab => {
  tab.addEventListener('click', () => {
    document.querySelectorAll('.tab').forEach(t => t.classList.remove('active'));
    document.querySelectorAll('.panel').forEach(p => p.classList.remove('active'));
    tab.classList.add('active');
    document.getElementById('tab-' + tab.dataset.tab).classList.add('active');
  });
});

// ─── Status helpers ───────────────────────────────────────────────────────────
function setStatus(id, type, msg) { const el = document.getElementById(id); el.className = 'status ' + type; el.textContent = msg; }
function clearStatus(id) { const el = document.getElementById(id); el.className = 'status'; el.textContent = ''; }
function escapeHtml(str) {
  if (str == null) return '-';
  return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
}

// ─── Transaktionen: Datumsbereich laden + lokale Suche ────────────────────────
const TX_LIMIT = 50;
let txPage = 1;

async function txLoadRange() {
  const from = document.getElementById('tx-load-from').value;
  const to   = document.getElementById('tx-load-to').value;
  if (!from || !to) { setStatus('tx-load-status', 'error', 'Bitte Von- und Bis-Datum angeben.'); return; }
  setStatus('tx-load-status', 'info', 'Lade Transaktionen ' + from + ' – ' + to + ' …');
  try {
    const r = await apiFetch('frb_sync_daterange', { from, to, maxPages: 50 });
    setStatus('tx-load-status', 'success',
      (r.message || 'Geladen') + ' — ' + (r.synced ?? 0) + ' gespeichert/aktualisiert, ' + (r.skipped ?? 0) + ' übersprungen.');
    document.getElementById('tx-from').value = from;
    document.getElementById('tx-to').value   = to;
    txSearch(1);
  } catch (e) {
    setStatus('tx-load-status', 'error', 'Fehler beim Laden: ' + e.message);
  }
}

async function txSearch(page) {
  txPage = page || 1;
  const params = {
    from:     document.getElementById('tx-from').value,
    to:       document.getElementById('tx-to').value,
    email:    document.getElementById('tx-email').value.trim(),
    lastName: document.getElementById('tx-lastname').value.trim(),
    source:   document.getElementById('tx-source').value.trim(),
    page:     txPage - 1,           // Route ist 0-basiert
    limit:    TX_LIMIT,
  };
  setStatus('tx-status', 'info', 'Suche …');
  try {
    const r = await apiFetch('frb_local_transactions', params);
    txRender(r.data || [], r.total || 0);
    setStatus('tx-status', 'success', (r.total || 0) + ' Treffer.');
  } catch (e) {
    setStatus('tx-status', 'error', 'Fehler: ' + e.message);
    document.getElementById('tx-table-wrap').style.display = 'none';
  }
}

function txRender(rows, total) {
  const wrap = document.getElementById('tx-table-wrap');
  const tb   = document.getElementById('tx-tbody');
  if (!rows.length) { wrap.style.display = 'none'; document.getElementById('tx-pagination').innerHTML = ''; return; }
  tb.innerHTML = rows.map(r => {
    const name = [r.first_name, r.last_name].filter(v => v && v !== '-').map(escapeHtml).join(' ') || '–';
    const amount = (r.amount && r.amount !== '-') ? escapeHtml(r.amount) + ' €' : '–';
    return `<tr>
      <td style="white-space:nowrap">${escapeHtml(r.created_at || '–')}</td>
      <td>${name}</td>
      <td style="font-family:monospace;font-size:11px">${escapeHtml(r.email || '–')}</td>
      <td style="text-align:right;font-weight:600">${amount}</td>
      <td>${escapeHtml(r.rhythm || '–')}</td>
      <td style="font-size:11px">${escapeHtml(r.source_name || '–')}</td>
      <td style="font-family:monospace;font-size:10px;color:#999">${escapeHtml(r.transaction_id || '–')}</td>
    </tr>`;
  }).join('');
  wrap.style.display = '';
  const pages = Math.max(1, Math.ceil(total / TX_LIMIT));
  const pg = document.getElementById('tx-pagination');
  if (pages <= 1) { pg.innerHTML = ''; return; }
  pg.innerHTML =
    `<button class="btn btn-secondary btn-sm" ${txPage <= 1 ? 'disabled' : ''} onclick="txSearch(${txPage - 1})">‹</button>`
    + `<span style="margin:0 10px">Seite ${txPage} / ${pages}</span>`
    + `<button class="btn btn-secondary btn-sm" ${txPage >= pages ? 'disabled' : ''} onclick="txSearch(${txPage + 1})">›</button>`;
}

function txClear() {
  ['tx-from','tx-to','tx-email','tx-lastname','tx-source'].forEach(id => { document.getElementById(id).value = ''; });
  document.getElementById('tx-table-wrap').style.display = 'none';
  clearStatus('tx-status');
}

// ─── Loading Overlay ──────────────────────────────────────────────────────────
const FrbOverlay = {
  _tick: null,
  _t0: 0,

  show(title, msg = '') {
    this._t0 = Date.now();
    document.getElementById('ov-icon').innerHTML  = '<div class="ov-spinner"></div>';
    document.getElementById('ov-title').textContent = title;
    document.getElementById('ov-msg').textContent   = msg;
    const steps = document.getElementById('ov-steps');
    steps.innerHTML = '';
    steps.style.display = 'none';
    document.getElementById('ov-timer').textContent = '';
    document.getElementById('ov-close').style.display = 'none';
    document.getElementById('frb-overlay').classList.add('active');
    clearInterval(this._tick);
    this._tick = setInterval(() => {
      const s = Math.floor((Date.now() - this._t0) / 1000);
      document.getElementById('ov-timer').textContent = s + 's';
    }, 1000);
  },

  update(msg) {
    document.getElementById('ov-msg').textContent = msg;
  },

  step(text, type = 'done') {
    const icons = { done: '✓', error: '✕', info: 'i', warn: '!' };
    const steps = document.getElementById('ov-steps');
    steps.style.display = 'block';
    const el = document.createElement('div');
    el.className = 'ov-step ' + type;
    el.innerHTML = `<span class="ov-step-ic">${icons[type] ?? 'i'}</span><span>${escapeHtml(text)}</span>`;
    steps.appendChild(el);
    steps.scrollTop = steps.scrollHeight;
  },

  success(title, msg = '') {
    clearInterval(this._tick);
    document.getElementById('ov-icon').innerHTML = '<div class="ov-circle success">✓</div>';
    document.getElementById('ov-title').textContent = title;
    if (msg) document.getElementById('ov-msg').textContent = msg;
    document.getElementById('ov-timer').textContent = '';
    setTimeout(() => this.hide(), 2600);
  },

  error(title, msg = '') {
    clearInterval(this._tick);
    document.getElementById('ov-icon').innerHTML = '<div class="ov-circle error">✕</div>';
    document.getElementById('ov-title').textContent = title;
    if (msg) document.getElementById('ov-msg').textContent = msg;
    document.getElementById('ov-timer').textContent = '';
    document.getElementById('ov-close').style.display = 'inline-block';
  },

  hide() {
    clearInterval(this._tick);
    document.getElementById('frb-overlay').classList.remove('active');
  }
};

// ─── SYNC ─────────────────────────────────────────────────────────────────────
async function syncRecent(limit = 10) {
  const btn = document.getElementById('btn-sync-recent');
  btn.disabled = true;
  FrbOverlay.show(`Letzte ${limit} Transaktionen laden`, 'Verbinde mit FundraisingBox API…');
  try {
    const d = await apiFetch('frb_sync_recent', { limit });
    FrbOverlay.step(`${d.fetched} Transaktionen abgerufen`, 'done');
    if (d.created > 0) FrbOverlay.step(`${d.created} neu gespeichert`, 'done');
    if (d.updated > 0) FrbOverlay.step(`${d.updated} bereits bekannt, aktualisiert`, 'info');
    FrbOverlay.success('Synchronisation abgeschlossen', `${d.created} neu · ${d.updated} aktualisiert`);
    setStatus('sync-status', 'success', `${d.message} — ${d.created} neu, ${d.updated} aktualisiert`);
    loadAdapterStatus();
  } catch (e) {
    FrbOverlay.error('Synchronisation fehlgeschlagen', e.message);
    setStatus('sync-status', 'error', 'Fehler: ' + e.message);
  } finally { btn.disabled = false; }
}

// ─── Seitenbasierter Sync ────────────────────────────────────────────────────
let _frbSyncPage = 0;

async function syncPage(reset = true) {
  if (reset) _frbSyncPage = 0;

  const perPage  = Math.max(1,  Math.min(200, parseInt(document.getElementById('sync-perpage').value) || 20));
  const pages    = Math.max(1,  Math.min(10,  parseInt(document.getElementById('sync-pages').value)   || 1));
  const btnMore  = document.getElementById('btn-load-more');
  const statusEl = document.getElementById('sync-status');

  btnMore.style.display = 'none';
  btnMore.disabled      = true;
  statusEl.className    = 'status loading';
  statusEl.textContent  = `Lade Seite ${_frbSyncPage + 1}–${_frbSyncPage + pages} von FRB-API (${perPage} Datensätze/Seite)…`;

  try {
    const d = await apiFetch('frb_sync_page', { page: _frbSyncPage, perPage, pages });
    _frbSyncPage += pages;

    // Anzeige aus lokaler DB (alle bisher geladenen)
    const showLimit = Math.min(_frbSyncPage * perPage, 500);
    const local     = await apiFetch('frb_local_transactions', { limit: showLimit });
    renderTransactions(local.data || [], 'sync-result');

    const parts = [];
    if ((d.created ?? 0) > 0) parts.push(`${d.created} neu`);
    if ((d.updated ?? 0) > 0) parts.push(`${d.updated} aktualisiert`);
    statusEl.className  = 'status success';
    statusEl.textContent = `${d.fetched} abgerufen${parts.length ? ' (' + parts.join(', ') + ')' : ''}`
      + ` — gesamt ${local.total} lokal · Seite ${_frbSyncPage} geladen`;

    if (d.hasMore) {
      btnMore.textContent   = `Weitere ${perPage * pages} laden (ab Seite ${_frbSyncPage + 1})`;
      btnMore.style.display = '';
      btnMore.disabled      = false;
    }
    loadAdapterStatus();
  } catch (e) {
    statusEl.className   = 'status error';
    statusEl.textContent = 'Fehler: ' + e.message;
  }
}

async function syncAll() {
  if (!confirm('Alle Transaktionen synchronisieren? Das kann länger dauern.')) return;
  FrbOverlay.show('Vollständiger Sync', 'Rufe alle Transaktionen ab (bis zu 50 Seiten à 200)…');
  try {
    FrbOverlay.step('Sync gestartet — bitte warten', 'info');
    const d = await apiFetch('frb_sync_all', { maxPages: 50 });
    if (d.created != null) {
      FrbOverlay.step(`${d.created} neue Transaktionen gespeichert`, d.created > 0 ? 'done' : 'info');
      FrbOverlay.step(`${d.updated} bereits bekannte aktualisiert`, 'info');
    }
    const detail = d.created != null ? `${d.created} neu · ${d.updated} aktualisiert` : `${d.synced} synchronisiert`;
    FrbOverlay.success('Vollständiger Sync abgeschlossen', detail);
    setStatus('sync-status', 'success', `${d.message} — ${detail}`);
    loadAdapterStatus();
  } catch (e) {
    FrbOverlay.error('Sync fehlgeschlagen', e.message);
    setStatus('sync-status', 'error', 'Fehler: ' + e.message);
  }
}

// ─── SEARCH ───────────────────────────────────────────────────────────────────
async function searchByEmail() {
  const email = document.getElementById('search-email').value.trim();
  if (!email) { setStatus('search-status', 'error', 'Bitte E-Mail eingeben'); return; }
  FrbOverlay.show('Personen suchen', email);
  try {
    const d = await apiFetch('frb_sync_persons', { email });
    FrbOverlay.step(d.message, 'done');
    FrbOverlay.success('Personen geladen', d.message);
    setStatus('search-status', 'success', d.message);
    renderPersons(d.data || [], 'search-result');
  } catch (e) {
    FrbOverlay.error('Suche fehlgeschlagen', e.message);
    setStatus('search-status', 'error', 'Fehler: ' + e.message);
  }
}

async function searchTransactionsByEmail() {
  const email = document.getElementById('search-email').value.trim();
  if (!email) { setStatus('search-status', 'error', 'Bitte E-Mail eingeben'); return; }
  FrbOverlay.show('Transaktionen suchen', email);
  try {
    const d = await apiFetch('frb_local_transactions', { email, limit: 200 });
    if (d.total === 0) {
      FrbOverlay.step('Keine lokalen Transaktionen vorhanden', 'warn');
      FrbOverlay.success('Suche abgeschlossen', 'Keine Treffer — erst synchronisieren?');
      setStatus('search-status', 'info', 'Keine lokalen Transaktionen — erst synchronisieren?');
    } else {
      FrbOverlay.step(`${d.total} Transaktion(en) gefunden`, 'done');
      FrbOverlay.success('Suche abgeschlossen', `${d.total} Transaktion(en)`);
      setStatus('search-status', 'success', `${d.total} Transaktion(en) gefunden`);
    }
    renderTransactions(d.data || [], 'search-result');
  } catch (e) {
    FrbOverlay.error('Suche fehlgeschlagen', e.message);
    setStatus('search-status', 'error', 'Fehler: ' + e.message);
  }
}

async function searchByTransactionId() {
  const tid = document.getElementById('search-tid').value.trim();
  if (!tid) { setStatus('search-status', 'error', 'Bitte Transaktions-ID eingeben'); return; }
  FrbOverlay.show('Transaktion abrufen', `ID: ${tid}`);
  try {
    const d = await apiFetch('frb_sync_transaction', { id: tid });
    if (d.error) {
      FrbOverlay.error('Nicht gefunden', d.error);
      setStatus('search-status', 'error', d.error);
      return;
    }
    FrbOverlay.step('Transaktion von FRB API abgerufen', 'done');
    FrbOverlay.step('Lokal gespeichert', 'done');
    FrbOverlay.success('Transaktion gefunden', `ID ${d.transaction_id}`);
    setStatus('search-status', 'success', 'Transaktion gefunden und gespeichert');
    renderTransactions([d], 'search-result');
  } catch (e) {
    FrbOverlay.error('Abruf fehlgeschlagen', e.message);
    setStatus('search-status', 'error', 'Fehler: ' + e.message);
  }
}

async function searchByToken() {
  const token = document.getElementById('search-token').value.trim();
  if (!token) { setStatus('search-status', 'error', 'Bitte Token eingeben'); return; }
  FrbOverlay.show('Per Token abrufen', token);
  try {
    const d = await apiFetch('frb_sync_token', { token });
    if (d.error) {
      FrbOverlay.error('Nicht gefunden', d.error);
      setStatus('search-status', 'error', d.error);
      return;
    }
    FrbOverlay.step('Transaktion via Token gefunden', 'done');
    FrbOverlay.step('Lokal gespeichert', 'done');
    FrbOverlay.success('Transaktion geladen', `ID ${d.transaction_id}`);
    setStatus('search-status', 'success', 'Transaktion gefunden und gespeichert');
    renderTransactions([d], 'search-result');
  } catch (e) {
    FrbOverlay.error('Abruf fehlgeschlagen', e.message);
    setStatus('search-status', 'error', 'Fehler: ' + e.message);
  }
}

// ─── LOCAL OBJECTS (frbobject) ────────────────────────────────────────────────
let _loPage = 1;
let _loChart = null;

async function loadLocalObjects(page) {
  _loPage = page || 1;
  const q    = document.getElementById('lo-q').value.trim();
  const from = document.getElementById('lo-from').value;
  const to   = document.getElementById('lo-to').value;
  const params = { page: _loPage, perPage: 50 };
  if (q)              params.q    = q;
  if (_loActiveType)  params.type = _loActiveType;
  if (from) params.from = from;
  if (to)   params.to   = to;

  setStatus('lo-status', 'loading', 'Suche in frbobject…');
  document.getElementById('lo-table-wrap').style.display = 'none';
  document.getElementById('lo-chart-wrap').style.display = 'none';

  try {
    const d = await apiFetch('frb_local_objects', params);
    setStatus('lo-status', 'success', `${d.total} Eintrag/Einträge gefunden (Seite ${d.page}/${d.pages || 1})`);
    renderLocalObjects(d.data || [], d.total, d.page, d.pages || 1, d.perPage || 50);
    renderLocalChart(d.chart || []);
  } catch (e) {
    setStatus('lo-status', 'error', 'Fehler: ' + e.message);
  }
}

function clearLocalObjects() {
  document.getElementById('lo-q').value = '';
  _loActiveType = null;
  document.getElementById('lo-chart-title-hint').textContent = '';
  document.getElementById('lo-tbody').innerHTML = '';
  document.getElementById('lo-table-wrap').style.display = 'none';
  document.getElementById('lo-chart-wrap').style.display = 'none';
  document.getElementById('lo-pagination').innerHTML = '';
  setStatus('lo-status', '', '');
  document.getElementById('lo-status').style.display = 'none';
}

function renderLocalObjects(rows, total, page, pages, perPage) {
  const tbody  = document.getElementById('lo-tbody');
  const wrap   = document.getElementById('lo-table-wrap');
  const pgWrap = document.getElementById('lo-pagination');
  if (!rows.length) { tbody.innerHTML = '<tr><td colspan="8" class="empty">Keine Ergebnisse</td></tr>'; wrap.style.display = 'block'; pgWrap.innerHTML = ''; return; }

  tbody.innerHTML = rows.map(r => {
    const typeBadge = r.fb_type_id
      ? `<span class="lo-type-badge">${escapeHtml(r.fb_type_id)}</span>`
      : '<span style="color:#ccc">–</span>';
    const name = [r.first_name, r.last_name].filter(Boolean).map(escapeHtml).join(' ') || '–';
    const date = r.created_at ? escapeHtml(r.created_at.slice(0,10)) : '–';
    return `<tr class="clickable" onclick='openLocalObjectDrawer(${JSON.stringify(r)})'>
      <td>${typeBadge}</td>
      <td style="font-family:monospace;font-size:11px">${escapeHtml(r.email||'–')}</td>
      <td>${name}</td>
      <td style="text-align:right;font-weight:600">${r.amount ? escapeHtml(r.amount)+' €' : '–'}</td>
      <td>${escapeHtml(r.rhythm||'–')}</td>
      <td style="font-size:11px">${escapeHtml(r.source_name||'–')}</td>
      <td>${date}</td>
      <td style="font-family:monospace;font-size:10px;color:#999">${escapeHtml(r.transaction_id||'–')}</td>
    </tr>`;
  }).join('');
  wrap.style.display = 'block';

  // Pagination
  const from = (page - 1) * perPage + 1;
  const to   = Math.min(page * perPage, total);
  pgWrap.innerHTML = `
    <button onclick="loadLocalObjects(${page-1})" ${page<=1?'disabled':''}>‹ Zurück</button>
    <span class="lo-pg-info">${from}–${to} von ${total}</span>
    <button onclick="loadLocalObjects(${page+1})" ${page>=pages?'disabled':''}>Weiter ›</button>`;
}

let _loActiveType = null;

function renderLocalChart(chartData) {
  const wrap = document.getElementById('lo-chart-wrap');
  if (!chartData.length) { wrap.style.display = 'none'; return; }
  wrap.style.display = 'block';

  if (_loChart) { _loChart.destroy(); _loChart = null; }

  const labels  = chartData.map(r => r.type);
  const values  = chartData.map(r => parseInt(r.cnt, 10));
  const palette = ['#C8001A','#e85d04','#f48c06','#2d6a4f','#1d3557','#6f42c1','#0d6efd','#198754','#fd7e14','#dc3545','#6c757d','#20c997'];
  const baseColors = labels.map((_, i) => palette[i % palette.length]);

  const canvas = document.getElementById('lo-type-chart');
  _loChart = new Chart(canvas, {
    type: 'bar',
    data: { labels, datasets: [{ data: values, backgroundColor: baseColors, borderRadius: 5, borderSkipped: false }] },
    options: {
      indexAxis: 'y',
      responsive: true,
      maintainAspectRatio: false,
      cursor: 'pointer',
      plugins: {
        legend: { display: false },
        tooltip: { callbacks: { label: ctx => ` ${ctx.raw} Einträge — klicken zum Filtern` } }
      },
      scales: {
        x: { grid: { color: '#f0f0f0' }, ticks: { font: { size: 11 } } },
        y: { ticks: { font: { size: 11 } } }
      },
      onClick(_, elements) {
        if (!elements.length) return;
        const clicked = labels[elements[0].index];
        if (_loActiveType === clicked) {
          _loActiveType = null;
          _loChart.data.datasets[0].backgroundColor = baseColors;
          _loChart.update();
          document.getElementById('lo-chart-title-hint').textContent = '';
        } else {
          _loActiveType = clicked;
          _loChart.data.datasets[0].backgroundColor = baseColors.map((c, i) =>
            labels[i] === clicked ? c : c + '33'
          );
          _loChart.update();
          document.getElementById('lo-chart-title-hint').textContent =
            ` — Filter: "${clicked}" (nochmal klicken zum Zurücksetzen)`;
        }
        loadLocalObjects(1);
      }
    }
  });
  canvas.style.cursor = 'pointer';

  const h = Math.max(160, chartData.length * 30 + 40);
  canvas.parentElement.style.height = h + 'px';
}

function openLocalObjectDrawer(obj) {
  // Reuse the existing drawer mechanism via a synthetic reconcile-detail-like view
  const skip = new Set(['raw_json','id','_rowid']);
  let html = '<div style="margin-bottom:12px;">';
  if (obj.email) html += `<div class="drawer-email-badge">✉ ${escapeHtml(obj.email)}</div>`;
  html += '</div><div class="detail-block"><div class="detail-block-title"><span class="dot dot-frbobject"></span>frbobject — Alle Felder</div><table class="kv-table"><tbody>';
  for (const [k, v] of Object.entries(obj)) {
    if (skip.has(k) || v === null || v === undefined || v === '' || v === '-') continue;
    const vStr = String(v);
    const vHtml = k === 'fb_type_id'
      ? `<span style="background:#fee2e2;color:#991b1b;border-radius:4px;padding:.1rem .35rem;font-weight:700">${escapeHtml(vStr)}</span>`
      : escapeHtml(vStr);
    html += `<tr><td>${escapeHtml(k)}</td><td>${vHtml}</td></tr>`;
  }
  html += '</tbody></table></div>';
  document.getElementById('drawer-tid').textContent = obj.transaction_id || '';
  document.getElementById('drawer-body').innerHTML = html;
  document.getElementById('reconcile-drawer').classList.add('open');
}

// ─── Render helpers ───────────────────────────────────────────────────────────
function isMembershipTx(r) {
  return (r.mitglied && r.mitglied.trim() !== '')
      || (r.source_name && r.source_name.toLowerCase().includes('mitglied'));
}

function renderTransactions(rows, targetId) {
  const el = document.getElementById(targetId);
  if (!rows.length) { el.innerHTML = '<div class="empty">Keine Ergebnisse</div>'; return; }
  let html = '<div class="table-wrap"><table><thead><tr><th>Datum</th><th>ID</th><th>Name</th><th>E-Mail</th><th>Betrag</th><th>Quelle</th><th>Typ</th><th></th></tr></thead><tbody>';
  for (const r of rows) {
    const badge    = r.by_recurring
      ? '<span class="badge badge-recurring">Wiederkehrend</span>'
      : '<span class="badge badge-single">Einmalig</span>';
    const tid      = JSON.stringify(r.transaction_id);
    const rJson    = JSON.stringify(r).replace(/'/g, "&#39;");
    const isMember = isMembershipTx(r);
    const impBtn   = isMember
      ? `<button class="btn btn-sm btn-success frb-import-btn" style="margin-left:4px"
             onclick='importUserFromTransaction(${tid}, this)'>Import</button>`
      : '';
    html += `<tr data-tx-email="${escapeHtml((r.email || '').toLowerCase())}"
                 data-tx-membership="${isMember ? '1' : '0'}">
      <td>${escapeHtml(r.created_at)}</td>
      <td>${escapeHtml(r.transaction_id)}</td>
      <td>${escapeHtml(r.first_name)} ${escapeHtml(r.last_name)}</td>
      <td>${escapeHtml(r.email)}</td>
      <td style="text-align:right;font-weight:600;">${escapeHtml(r.amount)} €</td>
      <td>${escapeHtml(r.source_name)}</td>
      <td>${badge}</td>
      <td style="white-space:nowrap">
        <button class="btn btn-sm btn-primary" onclick='showDetail(${rJson})'>Details</button>${impBtn}<span class="frb-enrich-info"></span>
      </td>
    </tr>`;
  }
  el.innerHTML = html + '</tbody></table></div>';
  enrichTransactionRows(rows, targetId);
}

async function enrichTransactionRows(rows, targetId) {
  const withEmail = rows.filter(r => r.email);
  if (!withEmail.length) return;
  try {
    const res  = await fetch(BASE + '?route=frb_enrich_rows', {
      method:  'POST',
      headers: { 'Content-Type': 'application/json' },
      body:    JSON.stringify(withEmail.map(r => ({ email: r.email }))),
    });
    const data = await res.json().catch(() => null);
    if (!data) return;

    const container = document.getElementById(targetId);
    if (!container) return;

    container.querySelectorAll('tr[data-tx-email]').forEach(function (tr) {
      const email    = tr.dataset.txEmail;
      const isMember = tr.dataset.txMembership === '1';
      const info     = data[email] || {};
      const infoSpan = tr.querySelector('.frb-enrich-info');
      if (!infoSpan) return;

      // Membership: User-Status verarbeiten
      if (isMember) {
        if (info.in_user) {
          // Import-Button durch Badge ersetzen
          const btn = tr.querySelector('.frb-import-btn');
          if (btn) {
            const badge = document.createElement('span');
            badge.className = 'badge bg-secondary ms-1';
            badge.textContent = 'Vorhanden';
            badge.title = 'User bereits in der Datenbank';
            btn.replaceWith(badge);
          }
          infoSpan.insertAdjacentHTML('beforeend',
            '<span class="badge bg-success ms-1" title="User vorhanden">✓ User</span>');
        } else {
          infoSpan.insertAdjacentHTML('beforeend',
            '<span class="badge bg-warning text-dark ms-1" title="Kein User-Eintrag">? User</span>');
        }
      }

      // Mail-Badge
      if (info.mail_sent) {
        const d = info.mail_sent.slice(0, 10);
        infoSpan.insertAdjacentHTML('beforeend',
          `<span class="badge bg-info text-dark ms-1" title="Mail gesendet: ${escapeHtml(info.mail_sent)}">✉ ${d}</span>`);
      }
    });
  } catch (e) {
    console.warn('[FRB Enrich]', e);
  }
}

async function importUserFromTransaction(transactionId, btn) {
  btn.disabled = true;
  btn.textContent = '…';
  try {
    const fd = new FormData();
    fd.append('transactionId', transactionId);
    const res  = await fetch(BASE + '?route=import_user_from_transaction', { method: 'POST', body: fd });
    const text = await res.text();
    let data = null;
    try { data = JSON.parse(text); } catch (_) {}
    console.log('[FRB Import transaction]', res.status, data ?? text);
    if (!res.ok) {
      const msg = data?.error || data?.message || text.slice(0, 200) || `HTTP ${res.status}`;
      btn.textContent = 'Fehler';
      btn.title = msg;
      btn.classList.replace('btn-success', 'btn-warning');
      btn.disabled = false;
      return;
    }
    if (data?.ok) {
      btn.textContent = 'Importiert ✓';
      btn.classList.replace('btn-success', 'btn-secondary');
      btn.title = `UID ${data.uid} — ${data.name}`;
    } else if (data?.reason === 'already_exists') {
      btn.textContent = 'Vorhanden';
      btn.classList.replace('btn-success', 'btn-secondary');
      btn.title = data.message ?? data.error ?? '';
    } else {
      btn.textContent = data?.message ?? data?.error ?? 'Nicht möglich';
      btn.classList.replace('btn-success', 'btn-warning');
      btn.disabled = false;
    }
  } catch (e) {
    console.error('[FRB Import transaction]', e);
    btn.textContent = 'Fehler';
    btn.title = e.message;
    btn.classList.replace('btn-success', 'btn-warning');
    btn.disabled = false;
  }
}

function renderPersons(rows, targetId) {
  const el = document.getElementById(targetId);
  if (!rows.length) { el.innerHTML = '<div class="empty">Keine Ergebnisse</div>'; return; }
  let html = '<div class="table-wrap"><table><thead><tr><th>Name</th><th>E-Mail</th><th>Adresse</th><th>PLZ/Ort</th><th>Telefon</th><th>Geburtstag</th><th></th></tr></thead><tbody>';
  for (const r of rows) {
    html += `<tr>
      <td>${escapeHtml(r.salutation)} ${escapeHtml(r.title)} ${escapeHtml(r.first_name)} ${escapeHtml(r.last_name)}</td>
      <td>${escapeHtml(r.email)}</td>
      <td>${escapeHtml(r.address)}</td>
      <td>${escapeHtml(r.post_code)} ${escapeHtml(r.city)}</td>
      <td>${escapeHtml(r.phone)}</td>
      <td>${escapeHtml(r.birthday)}</td>
      <td><button class="btn btn-sm btn-primary" onclick='showDetail(${JSON.stringify(r).replace(/'/g,"&#39;")})'>Details</button></td>
    </tr>`;
  }
  el.innerHTML = html + '</tbody></table></div>';
}

// ─── Detail Modal ─────────────────────────────────────────────────────────────
function showDetail(obj) {
  document.getElementById('modal-title').textContent = obj.transaction_id
    ? `Transaktion ${obj.transaction_id}`
    : `Person: ${obj.first_name || ''} ${obj.last_name || ''}`;
  const skip = ['raw_json', 'id', '_rowid'];
  let html = '<dl class="detail-grid">';
  for (const [key, val] of Object.entries(obj)) {
    if (skip.includes(key)) continue;
    html += `<dt>${escapeHtml(key)}</dt><dd>${escapeHtml(val)}</dd>`;
  }
  document.getElementById('modal-body').innerHTML = html + '</dl>';
  document.getElementById('detail-modal').classList.add('active');
}

function closeModal() { document.getElementById('detail-modal').classList.remove('active'); }
document.getElementById('detail-modal').addEventListener('click', e => { if (e.target === e.currentTarget) closeModal(); });
document.addEventListener('keydown', e => { if (e.key === 'Escape') { closeModal(); closeDrawer(); } });

// ─── ADAPTER DB ───────────────────────────────────────────────────────────────
async function loadAdapterStatus() {
  try {
    const d = await apiFetch('import_status');
    const el = document.getElementById('adapter-import-stats');
    el.style.display = 'flex';
    el.innerHTML = `
      <div class="stat-card"><div class="number">${d.users}</div><div class="label">Users importiert</div></div>
      <div class="stat-card"><div class="number">${d.frbobjects}</div><div class="label">FRB-Objekte importiert</div></div>`;
  } catch (e) { /* ignore */ }
}

async function searchAdapterUsers() {
  const email = document.getElementById('adapter-email').value.trim();
  const name  = document.getElementById('adapter-name').value.trim();
  const id    = document.getElementById('adapter-id').value.trim();
  if (!email && !name && !id) { setStatus('adapter-status', 'error', 'Mindestens ein Suchfeld ausfüllen'); return; }
  const params = {};
  if (email) params.email = email;
  if (name)  params.name  = name;
  if (id)    params.id    = id;
  setStatus('adapter-status', 'loading', 'Suche Users…');
  try {
    const d = await apiFetch('import_users', params);
    setStatus('adapter-status', 'success', `${d.total} User gefunden`);
    renderAdapterUsers(d.data || [], 'adapter-result');
  } catch (e) { setStatus('adapter-status', 'error', 'Fehler: ' + e.message); }
}

async function searchAdapterFrb() {
  const email = document.getElementById('adapter-email').value.trim();
  const id    = document.getElementById('adapter-id').value.trim();
  if (!email && !id) { setStatus('adapter-status', 'error', 'E-Mail oder ID eingeben'); return; }
  const params = {};
  if (email) params.email = email;
  if (id)    params.transactionId = id;
  setStatus('adapter-status', 'loading', 'Suche FRB-Objekte…');
  try {
    const d = await apiFetch('import_frbobjects', params);
    setStatus('adapter-status', 'success', `${d.total} FRB-Objekt(e) gefunden`);
    renderAdapterFrb(d.data || [], 'adapter-result');
  } catch (e) { setStatus('adapter-status', 'error', 'Fehler: ' + e.message); }
}

function renderAdapterUsers(rows, targetId) {
  const el = document.getElementById(targetId);
  if (!rows.length) { el.innerHTML = '<div class="empty">Keine Ergebnisse</div>'; return; }
  let html = '<div class="table-wrap"><table><thead><tr><th>ID</th><th>Anrede</th><th>Name</th><th>E-Mail</th><th>Straße</th><th>PLZ/Ort</th><th>Status</th><th>Quelle</th><th></th></tr></thead><tbody>';
  for (const r of rows) {
    html += `<tr>
      <td>${escapeHtml(r.id)}</td>
      <td>${escapeHtml(r.salutation)} ${escapeHtml(r.title)}</td>
      <td>${escapeHtml(r.firstname)} ${escapeHtml(r.lastname)}</td>
      <td>${escapeHtml(r.email)}</td>
      <td>${escapeHtml(r.street)} ${escapeHtml(r.streetno)}</td>
      <td>${escapeHtml(r.zipcode)} ${escapeHtml(r.city)}</td>
      <td>${escapeHtml(r.status)}</td>
      <td>${escapeHtml(r.source)}</td>
      <td><button class="btn btn-sm btn-primary" onclick='showDetail(${JSON.stringify(r).replace(/'/g,"&#39;")})'>Details</button></td>
    </tr>`;
  }
  el.innerHTML = html + '</tbody></table></div>';
}

function renderAdapterFrb(rows, targetId) {
  const el = document.getElementById(targetId);
  if (!rows.length) { el.innerHTML = '<div class="empty">Keine Ergebnisse</div>'; return; }
  let html = '<div class="table-wrap"><table><thead><tr><th>Datum</th><th>Trans-ID</th><th>Name</th><th>E-Mail</th><th>Betrag</th><th>Quelle</th><th>Quittung</th><th></th></tr></thead><tbody>';
  for (const r of rows) {
    const tid    = JSON.stringify(r.transaction_id);
    const rJson  = JSON.stringify(r).replace(/'/g, "&#39;");
    const impBtn = isMembershipTx(r)
      ? `<button class="btn btn-sm btn-success" style="margin-left:4px"
             onclick='importUserFromFrbObject(${tid}, this)'>Import</button>`
      : '';
    html += `<tr>
      <td>${escapeHtml(r.timestamp)}</td>
      <td>${escapeHtml(r.transaction_id)}</td>
      <td>${escapeHtml(r.first_name)} ${escapeHtml(r.last_name)}</td>
      <td>${escapeHtml(r.email)}</td>
      <td style="text-align:right;font-weight:600;">${escapeHtml(r.amount)} €</td>
      <td>${escapeHtml(r.source_name)}</td>
      <td>${escapeHtml(r.receipt_status)}</td>
      <td style="white-space:nowrap">
        <button class="btn btn-sm btn-primary" onclick='showDetail(${rJson})'>Details</button>${impBtn}
      </td>
    </tr>`;
  }
  el.innerHTML = html + '</tbody></table></div>';
}

async function importUserFromFrbObject(transactionId, btn) {
  btn.disabled = true;
  btn.textContent = '…';
  try {
    const fd = new FormData();
    fd.append('transactionId', transactionId);
    const res  = await fetch(BASE + '?route=import_user_from_frbobject', { method: 'POST', body: fd });
    const text = await res.text();
    let data = null;
    try { data = JSON.parse(text); } catch (_) {}
    console.log('[FRB Import frbobject]', res.status, data ?? text);
    if (!res.ok) {
      const msg = data?.error || data?.message || text.slice(0, 200) || `HTTP ${res.status}`;
      btn.textContent = 'Fehler';
      btn.title = msg;
      btn.classList.replace('btn-success', 'btn-warning');
      btn.disabled = false;
      return;
    }
    if (data?.ok) {
      btn.textContent = 'Importiert ✓';
      btn.classList.replace('btn-success', 'btn-secondary');
      btn.title = `UID ${data.uid} — ${data.name}`;
    } else if (data?.reason === 'already_exists') {
      btn.textContent = 'Vorhanden';
      btn.classList.replace('btn-success', 'btn-secondary');
      btn.title = data.message ?? data.error ?? '';
    } else {
      btn.textContent = data?.message ?? data?.error ?? 'Nicht möglich';
      btn.classList.replace('btn-success', 'btn-warning');
      btn.disabled = false;
    }
  } catch (e) {
    console.error('[FRB Import frbobject]', e);
    btn.textContent = 'Fehler';
    btn.title = e.message;
    btn.classList.replace('btn-success', 'btn-warning');
    btn.disabled = false;
  }
}

// ─── ABGLEICH ─────────────────────────────────────────────────────────────────
async function loadReconcile() {
  setStatus('reconcile-status', 'loading', 'Abgleich wird geladen…');
  document.getElementById('btn-import-all').disabled = true;
  document.getElementById('reconcile-result').innerHTML = '';
  document.getElementById('reconcile-stats').style.display = 'none';
  try {
    const d = await apiFetch('import_reconcile');
    const pct = d.total > 0 ? Math.round(((d.total - d.missing) / d.total) * 100) : 100;
    setStatus('reconcile-status', d.missing === 0 ? 'success' : 'info',
      d.missing === 0
        ? `Alle ${d.total} Transaktionen sind in frbobjects vorhanden.`
        : `${d.missing} von ${d.total} Transaktionen fehlen in frbobjects.`
    );
    const statsEl = document.getElementById('reconcile-stats');
    statsEl.style.display = 'flex';
    statsEl.innerHTML = `
      <div class="stat-card"><div class="number">${d.total}</div><div class="label">Transaktionen gesamt</div></div>
      <div class="stat-card"><div class="number" style="color:#198754;">${d.matched}</div><div class="label">In frbobjects</div></div>
      <div class="stat-card"><div class="number" style="color:#C8001A;">${d.missing}</div><div class="label">Fehlend</div></div>
      <div class="stat-card" style="flex:2;">
        <div class="label">Abdeckung</div>
        <div class="number">${pct}%</div>
        <div class="progress-bar-wrap"><div class="progress-bar" style="width:${pct}%"></div></div>
      </div>`;
    if (d.missing > 0) {
      document.getElementById('btn-import-all').disabled = false;
      renderReconcileTable(d.rows);
    } else {
      document.getElementById('reconcile-result').innerHTML = '<div class="empty">Alle Transaktionen sind in frbobjects vorhanden.</div>';
    }
  } catch (e) { setStatus('reconcile-status', 'error', 'Fehler: ' + e.message); }
}

function renderReconcileTable(rows) {
  let html = '<div class="table-wrap"><table><thead><tr><th>Transaction-ID</th><th>Name</th><th>E-Mail</th><th>Datum</th><th></th></tr></thead><tbody>';
  for (const r of rows) {
    const tid     = escapeHtml(r.transaction_id);
    const jsonTid = JSON.stringify(r.transaction_id);
    html += `<tr id="reconcile-row-${tid}" class="clickable" onclick="openReconcileDetail(${jsonTid}, this)">
      <td>${tid}</td>
      <td>${escapeHtml(r.first_name)} ${escapeHtml(r.last_name)}</td>
      <td>${escapeHtml(r.email)}</td>
      <td>${escapeHtml(r.created_at)}</td>
      <td onclick="event.stopPropagation()">
        <button type="button" class="btn btn-sm btn-success" onclick="createFrbFromTransaction(${jsonTid}, this)">Übernehmen</button>
      </td>
    </tr>`;
  }
  document.getElementById('reconcile-result').innerHTML = html + '</tbody></table></div>';
}

async function createFrbFromTransaction(transactionId, btn) {
  btn.disabled = true; btn.textContent = '…';
  try {
    const d = await apiFetch('import_reconcile_create', { transactionId }, 'POST');
    if (d.created) {
      btn.textContent = 'Übernommen';
      btn.classList.replace('btn-success', 'btn-secondary');
      const row = document.getElementById('reconcile-row-' + transactionId);
      if (row) row.style.opacity = '0.45';
    } else {
      btn.textContent = 'Bereits vorhanden';
      btn.disabled = false;
    }
  } catch (e) { btn.textContent = 'Fehler'; btn.disabled = false; }
}

async function importAllMissing() {
  if (!confirm('Alle fehlenden Transaktionen in frbobjects übernehmen?')) return;
  const btn = document.getElementById('btn-import-all');
  btn.disabled = true;
  FrbOverlay.show('Fehlende übernehmen', 'Lade Liste fehlender Transaktionen…');
  try {
    const reconcile = await apiFetch('import_reconcile');
    const total = reconcile.rows.length;
    FrbOverlay.step(`${total} fehlende Transaktionen gefunden`, 'info');
    FrbOverlay.update(`Verarbeite 0 / ${total}…`);
    let created = 0;
    for (let i = 0; i < reconcile.rows.length; i++) {
      const r   = reconcile.rows[i];
      const res = await apiFetch('import_reconcile_create', { transactionId: r.transaction_id }, 'POST');
      if (res.created) {
        created++;
        FrbOverlay.step(`Übernommen: ${r.transaction_id}`, 'done');
      }
      FrbOverlay.update(`Verarbeite ${i + 1} / ${total}…`);
    }
    FrbOverlay.step(`${created} von ${total} übernommen`, created === total ? 'done' : 'warn');
    FrbOverlay.success('Import abgeschlossen', `${created} Transaktionen übernommen`);
    setStatus('reconcile-status', 'success', `Fertig: ${created} Transaktionen übernommen.`);
    await loadReconcile();
  } catch (e) {
    FrbOverlay.error('Import fehlgeschlagen', e.message);
    setStatus('reconcile-status', 'error', 'Fehler: ' + e.message);
    btn.disabled = false;
  }
}

async function syncLatestAndReload() {
  const btn = document.getElementById('btn-sync-latest');
  btn.disabled = true; btn.textContent = 'Synchronisiere…';
  FrbOverlay.show('Neue Daten holen', 'Bestimme letzten bekannten Zeitstempel…');
  try {
    FrbOverlay.update('Rufe neueste Transaktionen von FRB API ab…');
    const d = await apiFetch('import_sync_latest');
    FrbOverlay.step(`Zeitraum: ${d.from} – ${d.to}`, 'info');
    if (d.created != null) {
      FrbOverlay.step(`${d.created} neue Transaktionen`, d.created > 0 ? 'done' : 'info');
      FrbOverlay.step(`${d.updated} bekannte aktualisiert`, 'info');
    } else {
      FrbOverlay.step(`${d.synced} Transaktionen verarbeitet`, 'done');
    }
    FrbOverlay.update('Lade Abgleich…');
    setStatus('reconcile-status', 'success', `Sync (${d.from} – ${d.to}): ${d.synced ?? ((d.created ?? 0) + (d.updated ?? 0))} verarbeitet.`);
    await loadReconcile();
    FrbOverlay.success('Abgleich aktualisiert');
  } catch (e) {
    FrbOverlay.error('Sync fehlgeschlagen', e.message);
    setStatus('reconcile-status', 'error', 'Sync-Fehler: ' + e.message);
  } finally { btn.disabled = false; btn.textContent = 'Neue Daten holen'; }
}

// ─── RECONCILE DETAIL DRAWER ──────────────────────────────────────────────────
const drawer = document.getElementById('reconcile-drawer');

function closeDrawer() {
  drawer.classList.remove('open');
  document.querySelectorAll('tr.selected').forEach(r => r.classList.remove('selected'));
}

async function openReconcileDetail(transactionId, rowEl) {
  document.querySelectorAll('tr.selected').forEach(r => r.classList.remove('selected'));
  rowEl.classList.add('selected');
  drawer.classList.add('open');
  document.getElementById('drawer-tid').textContent = transactionId;
  document.getElementById('drawer-body').innerHTML = '<div class="empty">Lade…</div>';
  try {
    const d = await apiFetch('import_reconcile_detail', { transactionId });
    document.getElementById('drawer-body').innerHTML = buildDrawerContent(d);
  } catch (e) {
    document.getElementById('drawer-body').innerHTML = `<div class="status error" style="display:block">Fehler: ${escapeHtml(e.message)}</div>`;
  }
}

function buildDrawerContent({ transaction, transactions, frbobjects, users, persons }) {
  const skip = new Set(['raw_json', 'id', '_rowid']);
  const fmt  = v => (v === null || v === undefined || v === '' || v === '-')
    ? '<span style="color:#ddd">–</span>' : escapeHtml(String(v));

  function kvRows(obj) {
    let html = '';
    for (const [k, v] of Object.entries(obj)) {
      if (skip.has(k) || v === null || v === undefined || v === '' || v === '-') continue;
      const vHtml = (k === 'fb_type_id')
        ? `<span style="background:#fee2e2;color:#991b1b;border-radius:4px;padding:.1rem .35rem;font-weight:700">${escapeHtml(String(v))}</span>`
        : fmt(v);
      html += `<tr><td>${escapeHtml(k)}</td><td>${vHtml}</td></tr>`;
    }
    return html;
  }

  function singleBlock(obj, title, dotClass) {
    if (!obj) return `<div class="detail-block"><div class="detail-block-title"><span class="dot dot-missing"></span>${title}</div><div class="missing-block">⚠ Kein Eintrag vorhanden</div></div>`;
    return `<div class="detail-block"><div class="detail-block-title"><span class="dot ${dotClass}"></span>${title}</div><table class="kv-table"><tbody>${kvRows(obj)}</tbody></table></div>`;
  }

  function multiBlock(arr, title, dotClass, labelFn) {
    if (!arr || arr.length === 0) return `<div class="detail-block"><div class="detail-block-title"><span class="dot dot-missing"></span>${title}</div><div class="missing-block">⚠ Kein Eintrag vorhanden</div></div>`;
    return arr.map((obj, i) => `<div class="detail-block"><div class="detail-block-title"><span class="dot ${dotClass}"></span>${title} ${arr.length > 1 ? `#${i + 1} — ${escapeHtml(labelFn(obj))}` : ''}</div><table class="kv-table"><tbody>${kvRows(obj)}</tbody></table></div>`).join('');
  }

  const email = transaction?.email ?? '';
  return `<div class="drawer-email-badge">${escapeHtml(email)}</div>`
    + singleBlock(transaction,   'Angeklickte Transaction',   'dot-transaction')
    + multiBlock(transactions,   'Alle Transactions',         'dot-transaction', o => o.created_at ?? o.transaction_id)
    + multiBlock(frbobjects,     'FRB-Objects (Adapter DB)',  'dot-frbobject',   o => o.created_at ?? o.transaction_id)
    + multiBlock(users,          'Users (Adapter DB)',        'dot-user',        o => o.email ?? '')
    + multiBlock(persons,        'Persons (FRB-API)',         'dot-person',      o => o.person_id ?? '');
}

// ─── FRB → USER ABGLEICH ─────────────────────────────────────────────────────
async function loadFrbNotInUser() {
  const weeks = Math.max(1, Math.min(52, parseInt(document.getElementById('frbu-weeks').value) || 4));
  setStatus('frbu-status', 'loading', `Lade frbobject der letzten ${weeks} Wochen und gleiche mit user ab…`);
  document.getElementById('frbu-stats').style.display = 'none';
  document.getElementById('frbu-result').innerHTML = '';
  try {
    const d = await apiFetch('frb_not_in_user', { weeks });
    const total = d.total ?? 0;
    setStatus('frbu-status', total > 0 ? 'info' : 'success',
      total > 0
        ? `${total} frbobject-Einträge (ab ${d.from}) ohne passenden user-Datensatz`
        : `Alle frbobject-Einträge (ab ${d.from}) haben einen user-Datensatz.`
    );
    const statsEl = document.getElementById('frbu-stats');
    statsEl.style.display = 'flex';
    const membership = (d.data || []).filter(r => isMembershipTx(r)).length;
    statsEl.innerHTML = `
      <div class="stat-card"><div class="number">${total}</div><div class="label">Ohne User-Eintrag</div></div>
      <div class="stat-card"><div class="number" style="color:#198754">${membership}</div><div class="label">davon Mitgliedschaft</div></div>
      <div class="stat-card"><div class="number" style="color:#6c757d">${total - membership}</div><div class="label">Sonstige</div></div>`;
    renderFrbNotInUser(d.data || [], 'frbu-result');
  } catch (e) {
    setStatus('frbu-status', 'error', 'Fehler: ' + e.message);
  }
}

function renderFrbNotInUser(rows, targetId) {
  const el = document.getElementById(targetId);
  if (!rows.length) { el.innerHTML = '<div class="empty">Keine Ergebnisse</div>'; return; }

  // Suchfeld
  const searchId = 'frbu-search-' + Date.now();
  let html = `
    <div style="margin-bottom:10px;display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
      <input type="search" id="${searchId}" placeholder="Suchen…"
             style="padding:6px 10px;border:1px solid #ccc;border-radius:5px;font-size:12px;min-width:220px;">
      <span style="font-size:12px;color:#888;" id="${searchId}-count">${rows.length} Einträge</span>
    </div>`;

  html += `<div class="table-wrap"><table>
    <thead><tr>
      <th>Datum</th><th>Trans-ID</th><th>Name</th><th>E-Mail</th>
      <th>Quelle</th><th>Mitglied</th><th style="text-align:right">Betrag</th><th></th>
    </tr></thead><tbody id="${searchId}-tbody">`;

  for (const r of rows) {
    const tid     = JSON.stringify(r.transaction_id);
    const rJson   = JSON.stringify(r).replace(/'/g, "&#39;");
    const impBtn  = isMembershipTx(r)
      ? `<button class="btn btn-sm btn-success" style="margin-left:4px"
             onclick='importUserFromFrbObject(${tid}, this)'>Import</button>`
      : '';
    const mitgliedBadge = r.mitglied && r.mitglied.trim()
      ? `<span style="background:#d1e7dd;color:#0a3622;border-radius:4px;padding:1px 6px;font-size:10px;font-weight:700">${escapeHtml(r.mitglied)}</span>`
      : '<span style="color:#ccc">–</span>';
    const searchData = [r.email, r.first_name, r.last_name, r.transaction_id, r.source_name, r.mitglied]
      .map(v => (v || '').toLowerCase()).join(' ');

    html += `<tr data-search="${escapeHtml(searchData)}">
      <td style="white-space:nowrap">${escapeHtml((r.created_at || r.timestamp || '').slice(0,10))}</td>
      <td style="font-family:monospace;font-size:11px">${escapeHtml(r.transaction_id || '–')}</td>
      <td>${escapeHtml(r.first_name || '')} ${escapeHtml(r.last_name || '')}</td>
      <td style="font-family:monospace;font-size:11px">${escapeHtml(r.email || '–')}</td>
      <td style="font-size:11px">${escapeHtml(r.source_name || '–')}</td>
      <td>${mitgliedBadge}</td>
      <td style="text-align:right;font-weight:600">${r.amount ? escapeHtml(r.amount) + ' €' : '–'}</td>
      <td style="white-space:nowrap">
        <button class="btn btn-sm btn-primary" onclick='showDetail(${rJson})'>Details</button>${impBtn}
      </td>
    </tr>`;
  }
  html += '</tbody></table></div>';
  el.innerHTML = html;

  // Live-Suche
  const inp  = document.getElementById(searchId);
  const tbody = document.getElementById(searchId + '-tbody');
  const cnt  = document.getElementById(searchId + '-count');
  inp.addEventListener('input', function () {
    const q = inp.value.toLowerCase();
    let visible = 0;
    tbody.querySelectorAll('tr').forEach(function (tr) {
      const show = q === '' || tr.dataset.search.includes(q);
      tr.style.display = show ? '' : 'none';
      if (show) visible++;
    });
    cnt.textContent = visible + ' Einträge';
  });
}

// ─── Init ─────────────────────────────────────────────────────────────────────

async function loadSyncTab() {
  const resultEl = document.getElementById('sync-result');
  const statusEl = document.getElementById('sync-status');

  // Phase 1: Lokale DB — sofort anzeigen
  statusEl.className   = 'status loading';
  statusEl.textContent = 'Lade lokale Transaktionen…';
  resultEl.innerHTML   = '<div style="text-align:center;padding:20px;color:#aaa;font-size:13px;">Lade…</div>';

  let localTotal = 0;
  try {
    const local = await apiFetch('frb_local_transactions', { limit: 20 });
    localTotal  = local.total ?? 0;
    renderTransactions(local.data || [], 'sync-result');
    statusEl.className   = 'status info';
    statusEl.textContent = `${localTotal} lokale Transaktionen — aktualisiere im Hintergrund von FRB-API…`;
  } catch (e) {
    statusEl.className   = 'status error';
    statusEl.textContent = 'Fehler beim Laden lokaler Daten: ' + e.message;
    return;
  }

  // Phase 2: Hintergrund-Sync von FRB-API (50 neueste), kein Overlay
  try {
    const d     = await apiFetch('frb_sync_recent', { limit: 50 });
    const fresh = await apiFetch('frb_local_transactions', { limit: 20 });
    renderTransactions(fresh.data || [], 'sync-result');
    const parts = [];
    if ((d.created ?? 0) > 0) parts.push(`${d.created} neu`);
    if ((d.updated ?? 0) > 0) parts.push(`${d.updated} aktualisiert`);
    statusEl.className   = 'status success';
    statusEl.textContent = parts.length
      ? `FRB-API: ${parts.join(' · ')} — ${fresh.total ?? localTotal} Transaktionen gesamt`
      : `FRB-API: Alles aktuell — ${fresh.total ?? localTotal} Transaktionen`;
  } catch (e) {
    statusEl.className   = 'status error';
    statusEl.textContent = `FRB-API nicht erreichbar — zeige lokale Daten (${localTotal} Einträge). ${e.message}`;
  }
}

(function init() {
  const today    = new Date().toISOString().slice(0, 10);
  const monthAgo = new Date(Date.now() - 30 * 86400000).toISOString().slice(0, 10);
  document.getElementById('lo-from').value = monthAgo;
  document.getElementById('lo-to').value   = today;

  // Enter-Key in Volltextsuche
  document.getElementById('lo-q').addEventListener('keydown', e => {
    if (e.key === 'Enter') loadLocalObjects(1);
  });

  loadAdapterStatus();
  loadSyncTab();
})();
</script>
</body>
</html>
