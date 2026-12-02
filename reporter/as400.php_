<?php
require_once __DIR__ . '/config.php';
requireLogin();
require_once __DIR__ . '/layout.php';

layoutStart('AS/400', 'as400', 'as400');
?>
<style>
body { background:#050805; }
.main-content { background:#050805; color:#8dff8d; }
.top-bar {
    border-bottom-color:#163b16;
    color:#8dff8d;
}
.top-bar h1,
.top-bar .h1,
.top-bar h2,
.top-bar .h2 { color:#8dff8d; font-family:"Courier New", ui-monospace, monospace; }
.as400-shell {
    min-height:calc(100vh - 125px);
    border:2px solid #64d464;
    background:#001500;
    color:#8dff8d;
    font-family:"Courier New", ui-monospace, monospace;
    font-size:15px;
    line-height:1.35;
    box-shadow:0 0 0 4px #001500, 0 0 26px rgba(100,212,100,.18);
    display:flex;
    flex-direction:column;
}
.as400-bar {
    display:grid;
    grid-template-columns:1fr auto 1fr;
    gap:1rem;
    padding:.55rem .75rem;
    border-bottom:1px solid #2c7d2c;
    background:#042404;
    color:#baffba;
    text-transform:uppercase;
}
.as400-right { text-align:right; }
.as400-screen { padding:1rem; flex:1; display:grid; gap:.9rem; grid-template-columns:310px minmax(0,1fr); }
.as400-box {
    border:1px solid #2c7d2c;
    background:#001c00;
    min-width:0;
}
.as400-box-title {
    padding:.35rem .6rem;
    border-bottom:1px solid #2c7d2c;
    background:#063006;
    color:#d9ffd9;
    text-transform:uppercase;
    letter-spacing:.02em;
}
.as400-menu { list-style:none; margin:0; padding:.6rem 0; }
.as400-menu li {
    display:grid;
    grid-template-columns:42px 1fr;
    padding:.23rem .7rem;
    cursor:pointer;
}
.as400-menu li:hover,
.as400-menu li.active { background:#8dff8d; color:#001500; }
.as400-menu .num { color:#eaff7c; }
.as400-menu li:hover .num,
.as400-menu li.active .num { color:#001500; }
.as400-panel { padding:.75rem; }
.as400-kpis {
    display:grid;
    grid-template-columns:repeat(4,minmax(0,1fr));
    gap:.7rem;
    margin-bottom:.9rem;
}
.as400-kpi {
    border:1px solid #2c7d2c;
    padding:.55rem .65rem;
    background:#001000;
}
.as400-kpi .label { color:#6fdc6f; font-size:.78rem; text-transform:uppercase; }
.as400-kpi .value { color:#eaff7c; font-size:1.45rem; font-weight:700; }
.as400-table-wrap { overflow:auto; border:1px solid #2c7d2c; }
.as400-table { width:100%; border-collapse:collapse; min-width:720px; }
.as400-table th,
.as400-table td { padding:.28rem .5rem; border-bottom:1px solid #164f16; white-space:nowrap; }
.as400-table th {
    color:#001500;
    background:#8dff8d;
    text-transform:uppercase;
    font-weight:700;
}
.as400-table tr:hover td { background:#063006; color:#d9ffd9; }
.as400-tag { color:#001500; background:#eaff7c; padding:.05rem .35rem; font-weight:700; }
.as400-tag.ok { background:#8dff8d; }
.as400-tag.hold { background:#ffd66b; }
.as400-tag.err { background:#ff8d8d; }
.as400-footer {
    border-top:1px solid #2c7d2c;
    background:#042404;
    padding:.55rem .75rem;
}
.as400-command {
    display:grid;
    grid-template-columns:auto 1fr auto;
    align-items:center;
    gap:.5rem;
}
.as400-command input {
    border:0;
    outline:0;
    color:#d9ffd9;
    background:#001500;
    font:inherit;
    border-bottom:1px solid #64d464;
    padding:.1rem .35rem;
}
.as400-command button {
    border:1px solid #64d464;
    background:#001500;
    color:#8dff8d;
    font:inherit;
    padding:.1rem .65rem;
}
.as400-command button:hover { background:#8dff8d; color:#001500; }
.as400-keys {
    display:flex;
    gap:1rem;
    flex-wrap:wrap;
    margin-top:.45rem;
    color:#eaff7c;
    font-size:.86rem;
}
.as400-msg { min-height:1.35em; color:#baffba; }
.as400-cursor::after {
    content:"";
    display:inline-block;
    width:.65em;
    height:1em;
    margin-left:.2em;
    background:#8dff8d;
    animation:as400blink 1s steps(1) infinite;
    vertical-align:-.15em;
}
@keyframes as400blink { 50% { opacity:0; } }
@media (max-width: 1100px) {
    .as400-screen { grid-template-columns:1fr; }
    .as400-kpis { grid-template-columns:repeat(2,minmax(0,1fr)); }
}
@media (max-width: 600px) {
    .as400-bar { grid-template-columns:1fr; }
    .as400-right { text-align:left; }
    .as400-kpis { grid-template-columns:1fr; }
}
</style>

<div class="as400-shell" role="application" aria-label="AS/400">
    <div class="as400-bar">
        <div>System . . . . . : DHSADMIN</div>
        <div>AS/400 MAIN MENU</div>
        <div class="as400-right">User . . . . . : <?= e($_SESSION['admin_user'] ?? $_SESSION['admin_username'] ?? 'ADMIN') ?></div>
    </div>

    <div class="as400-screen">
        <div class="as400-box">
            <div class="as400-box-title">Auswahl</div>
            <ul class="as400-menu" id="as400Menu">
                <li class="active" data-screen="status"><span class="num">1</span><span>Status anzeigen</span></li>
                <li data-screen="jobs"><span class="num">2</span><span>Job-Warteschlange</span></li>
                <li data-screen="files"><span class="num">3</span><span>Dateien anzeigen</span></li>
                <li data-screen="users"><span class="num">4</span><span>Benutzer-Sitzungen</span></li>
                <li data-screen="messages"><span class="num">5</span><span>Nachrichten</span></li>
                <li data-screen="help"><span class="num">90</span><span>Hilfe</span></li>
                <li data-screen="signoff"><span class="num">99</span><span>Abmelden</span></li>
            </ul>
        </div>

        <div class="as400-box">
            <div class="as400-box-title" id="screenTitle">Status anzeigen</div>
            <div class="as400-panel">
                <div class="as400-kpis">
                    <div class="as400-kpi"><div class="label">Subsystem</div><div class="value" id="kpiSubsystem">QBATCH</div></div>
                    <div class="as400-kpi"><div class="label">Jobs</div><div class="value" id="kpiJobs">024</div></div>
                    <div class="as400-kpi"><div class="label">CPU</div><div class="value" id="kpiCpu">12%</div></div>
                    <div class="as400-kpi"><div class="label">Status</div><div class="value" id="kpiStatus">OK</div></div>
                </div>
                <div class="as400-msg" id="as400Message">Bereit<span class="as400-cursor"></span></div>
                <div class="as400-table-wrap mt-3">
                    <table class="as400-table" id="as400Table"></table>
                </div>
            </div>
        </div>
    </div>

    <div class="as400-footer">
        <div class="as400-command">
            <span>Auswahl oder Befehl ===&gt;</span>
            <input id="as400Command" autocomplete="off" spellcheck="false" autofocus>
            <button type="button" id="as400Enter">Enter</button>
        </div>
        <div class="as400-keys">
            <span>F3=Exit</span><span>F5=Aktualisieren</span><span>F9=Abrufen</span><span>F12=Zur&uuml;ck</span>
        </div>
    </div>
</div>

<script>
(function () {
  const screens = {
    status: {
      title: 'Status anzeigen',
      kpis: ['QBATCH', '024', '12%', 'OK'],
      message: 'Systemstatus normal',
      columns: ['OPT', 'BEREICH', 'STATUS', 'LETZTER LAUF', 'HINWEIS'],
      rows: [
        ['5', 'Newsletter Proxy', 'OK', '26.08.2026 07:15', 'CSV und Forwarding aktiv'],
        ['5', 'Mailer', 'OK', '26.08.2026 07:02', 'Queue leer'],
        ['5', 'BC Sync', 'HOLD', '25.08.2026 23:40', 'Manuelle Pruefung'],
        ['5', 'SSL Monitor', 'OK', '26.08.2026 06:10', 'Zertifikate im Blick']
      ]
    },
    jobs: {
      title: 'Job-Warteschlange',
      kpis: ['QINTER', '011', '08%', 'RUN'],
      message: 'Aktive Jobs in Subsystem QINTER',
      columns: ['OPT', 'JOB', 'BENUTZER', 'TYP', 'STATUS', 'LAUFZEIT'],
      rows: [
        ['2', 'NLPROXY01', 'ADAPTER', 'BATCH', 'RUN', '00:04:12'],
        ['2', 'MAILPOLL', 'SYSTEM', 'BATCH', 'WAIT', '00:00:00'],
        ['2', 'CRONSTAT', 'ADMIN', 'BATCH', 'OUTQ', '00:00:03'],
        ['2', 'DHSADMIN', '<?= e($_SESSION['admin_user'] ?? $_SESSION['admin_username'] ?? 'ADMIN') ?>', 'INTER', 'RUN', '00:12:44']
      ]
    },
    files: {
      title: 'Dateien anzeigen',
      kpis: ['QGPL', '008', '03%', 'OK'],
      message: 'Bibliothek DHSADMIN',
      columns: ['OPT', 'DATEI', 'ART', 'SAETZE', 'GROESSE', 'GEAENDERT'],
      rows: [
        ['5', 'NEWSLETTER.CSV', 'PF-DTA', '3165', '420 KB', '25.08.2026'],
        ['5', 'TRANSACTIONS.LOG', 'PF-SRC', '1877', '890 KB', '25.08.2026'],
        ['5', 'USERS', 'TABLE', '****', '****', '26.08.2026'],
        ['5', 'MAILER', 'TABLE', '****', '****', '26.08.2026']
      ]
    },
    users: {
      title: 'Benutzer-Sitzungen',
      kpis: ['QINTER', '003', '05%', 'OK'],
      message: 'Angemeldete Sitzungen',
      columns: ['OPT', 'BENUTZER', 'ROLLE', 'MODUL', 'SEIT', 'STATUS'],
      rows: [
        ['5', 'ADMIN', 'ADMIN', 'AS/400', '08:00', 'AKTIV'],
        ['5', 'REPORT', 'USER', 'Reporting', '07:42', 'AKTIV'],
        ['5', 'BESTELL', 'BESTELLER', 'Bestellung', '06:55', 'WAIT']
      ]
    },
    messages: {
      title: 'Nachrichten',
      kpis: ['QSYSOPR', '006', '01%', 'MSG'],
      message: 'Nachrichtenwarteschlange QSYSOPR',
      columns: ['OPT', 'ZEIT', 'ID', 'SEV', 'TEXT'],
      rows: [
        ['5', '07:15:03', 'DHS0001', '00', 'Newsletter Proxy verarbeitet'],
        ['5', '07:18:44', 'DHS0100', '10', 'HTTP 400 Eintraege pruefen'],
        ['5', '07:33:21', 'DHS0002', '00', 'Tagesstatus aktualisiert']
      ]
    },
    help: {
      title: 'Hilfe',
      kpis: ['HELP', '090', '00%', 'TXT'],
      message: 'Befehle: 1, 2, 3, 4, 5, 90, 99, CLS, WRKACTJOB, DSPLIB, SIGNOFF',
      columns: ['BEFEHL', 'AKTION', 'ENTSPRICHT'],
      rows: [
        ['WRKACTJOB', 'Aktive Jobs anzeigen', 'Auswahl 2'],
        ['DSPLIB', 'Dateien anzeigen', 'Auswahl 3'],
        ['DSPMSG', 'Nachrichten anzeigen', 'Auswahl 5'],
        ['CLS', 'Anzeige neu zeichnen', 'F5']
      ]
    },
    signoff: {
      title: 'Abmelden',
      kpis: ['SIGNOFF', '099', '00%', 'END'],
      message: 'Sitzung kann ueber F3 oder das Hauptmenue beendet werden',
      columns: ['OPTION', 'ZIEL'],
      rows: [
        ['F3', 'Startseite'],
        ['SIGNOFF', 'Abmelden']
      ]
    }
  };

  const commandMap = {
    '1': 'status',
    '2': 'jobs',
    '3': 'files',
    '4': 'users',
    '5': 'messages',
    '90': 'help',
    '99': 'signoff',
    'WRKACTJOB': 'jobs',
    'DSPLIB': 'files',
    'DSPMSG': 'messages',
    'HELP': 'help'
  };

  const table = document.getElementById('as400Table');
  const title = document.getElementById('screenTitle');
  const msg = document.getElementById('as400Message');
  const cmd = document.getElementById('as400Command');
  const enter = document.getElementById('as400Enter');
  const kpis = [
    document.getElementById('kpiSubsystem'),
    document.getElementById('kpiJobs'),
    document.getElementById('kpiCpu'),
    document.getElementById('kpiStatus')
  ];

  function render(name) {
    const screen = screens[name] || screens.status;
    title.textContent = screen.title;
    screen.kpis.forEach((value, idx) => { kpis[idx].textContent = value; });
    msg.innerHTML = esc(screen.message) + '<span class="as400-cursor"></span>';
    table.innerHTML =
      '<thead><tr>' + screen.columns.map(c => '<th>' + esc(c) + '</th>').join('') + '</tr></thead>' +
      '<tbody>' + screen.rows.map(row => '<tr>' + row.map((cell, idx) => renderCell(cell, idx)).join('') + '</tr>').join('') + '</tbody>';
    document.querySelectorAll('#as400Menu li').forEach(item => item.classList.toggle('active', item.dataset.screen === name));
  }

  function renderCell(cell, idx) {
    const value = String(cell);
    if (idx > 0 && ['OK', 'RUN', 'AKTIV'].includes(value)) return '<td><span class="as400-tag ok">' + esc(value) + '</span></td>';
    if (idx > 0 && ['HOLD', 'WAIT', 'OUTQ', 'MSG'].includes(value)) return '<td><span class="as400-tag hold">' + esc(value) + '</span></td>';
    if (idx > 0 && ['ERR', 'ERROR', 'END'].includes(value)) return '<td><span class="as400-tag err">' + esc(value) + '</span></td>';
    return '<td>' + esc(value) + '</td>';
  }

  function runCommand() {
    const raw = cmd.value.trim();
    const key = raw.toUpperCase();
    cmd.value = '';
    if (key === '') return;
    if (key === 'CLS') { render('status'); return; }
    if (key === 'SIGNOFF') { window.location.href = 'index.php?action=logout'; return; }
    const target = commandMap[key];
    if (target === 'signoff') {
      render('signoff');
      return;
    }
    if (target) {
      render(target);
      return;
    }
    msg.innerHTML = 'Befehl nicht gefunden: ' + esc(raw) + '<span class="as400-cursor"></span>';
  }

  function esc(value) {
    return String(value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  document.querySelectorAll('#as400Menu li').forEach(item => item.addEventListener('click', () => render(item.dataset.screen)));
  enter.addEventListener('click', runCommand);
  cmd.addEventListener('keydown', event => {
    if (event.key === 'Enter') runCommand();
    if (event.key === 'F3') window.location.href = 'index.php?action=home';
    if (event.key === 'F5') render(document.querySelector('#as400Menu li.active')?.dataset.screen || 'status');
    if (event.key === 'F12') render('status');
  });
  render('status');
})();
</script>
<?php layoutEnd(); ?>
