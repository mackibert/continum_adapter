<?php
require_once __DIR__ . '/config.php';
requireModule('reporting');
require_once __DIR__ . '/layout.php';
layoutStart('Reporting', 'reporting', 'reporting');
?>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<style>
:root {
  --rpt-red: #C8001A;
  --rpt-red-light: #e0001e;
  --rpt-red-dim: rgba(200,0,26,.12);
  --rpt-orange: #ff8c00;
  --rpt-blue: #1e64c8;
  --rpt-surface: #ffffff;
  --rpt-border: #e2e4e8;
  --rpt-text: #1a1d23;
  --rpt-muted: #6b7280;
  --rpt-radius: 10px;
  --rpt-shadow: 0 1px 4px rgba(0,0,0,.07), 0 2px 12px rgba(0,0,0,.05);
}

/* ── Full-bleed tab bar ──────────────────────────────────────── */
.rpt-tab-wrap { margin: 0 -2rem 1.75rem; border-top: 1px solid #e9ecef; }
.rpt-tabs { display: flex; background: var(--rpt-red); }
.rpt-tab-btn {
  flex: 1; padding: .75rem 1rem; border: none; background: transparent;
  color: rgba(255,255,255,.7); font-size: .88rem; font-weight: 600;
  cursor: pointer; border-bottom: 3px solid transparent;
  transition: color .15s, border-color .15s, background .15s;
  font-family: var(--dhs-font);
}
.rpt-tab-btn.active { color: #fff; border-bottom-color: #fff; background: rgba(0,0,0,.1); }
.rpt-tab-btn:hover:not(.active) { color: rgba(255,255,255,.9); }

/* ── Tab panes ──────────────────────────────────────────────── */
.rpt-pane { display: block; }
.rpt-pane.hidden { display: none !important; }
.rpt-main { max-width: 900px; }

/* ── Cards ──────────────────────────────────────────────────── */
.rpt-card {
  background: var(--rpt-surface); border-radius: var(--rpt-radius);
  border: 1px solid var(--rpt-border); box-shadow: var(--rpt-shadow);
  margin-bottom: .75rem; overflow: hidden;
}
.rpt-card-header {
  padding: .7rem 1rem .4rem; font-size: .75rem; font-weight: 700;
  color: var(--rpt-muted); text-transform: uppercase; letter-spacing: .06em;
  font-family: var(--dhs-font);
}
.rpt-card-subheader { padding: .6rem 1rem .3rem; font-size: .78rem; font-weight: 600; color: var(--rpt-muted); }
.rpt-chart-wrap { padding: .5rem .75rem .75rem; }
.rpt-date-form { padding: 0 1rem 1rem; }
.rpt-chart-controls { display: flex; flex-wrap: wrap; gap: .9rem 1.4rem; padding: 0 1rem 1rem; font-size: .85rem; }
.rpt-chart-controls label { display: flex; align-items: center; gap: .4rem; cursor: pointer; white-space: nowrap; }
.rpt-chart-controls input { width: 15px; height: 15px; accent-color: var(--rpt-red); }
.rpt-chart-card-header { display: flex; align-items: center; justify-content: space-between; }
.rpt-chart-actions { display: flex; gap: .35rem; text-transform: none; letter-spacing: normal; }
.rpt-chart-export-btn {
  border: 1px solid var(--rpt-border); background: var(--rpt-surface); color: var(--rpt-muted);
  border-radius: 6px; font-size: .68rem; font-weight: 700; padding: .15rem .5rem; cursor: pointer;
  transition: background .12s, color .12s, border-color .12s;
}
.rpt-chart-export-btn:hover { background: var(--rpt-red-dim); color: var(--rpt-red); border-color: var(--rpt-red); }
.chart-trend-note { padding: 0 .75rem .75rem; margin: 0; font-size: .78rem; color: var(--rpt-muted); }
.rpt-date-row { display: grid; grid-template-columns: 1fr 1fr; gap: .5rem; margin-bottom: .75rem; }
.rpt-field { margin-bottom: .9rem; }
.rpt-field label {
  display: block; font-size: .78rem; font-weight: 600; color: var(--rpt-muted);
  margin-bottom: .3rem; text-transform: uppercase; letter-spacing: .05em;
  font-family: var(--dhs-font);
}
.rpt-field input {
  width: 100%; padding: .55rem .75rem; border: 1.5px solid var(--rpt-border);
  border-radius: var(--rpt-radius); font-size: .9rem; background: var(--rpt-surface);
  color: var(--rpt-text); transition: border-color .15s;
}
.rpt-field input:focus { outline: none; border-color: var(--rpt-red); box-shadow: 0 0 0 3px var(--rpt-red-dim); }

/* ── KPI date picker ────────────────────────────────────────── */
.kpi-picker-outer {
  display: flex; align-items: stretch; gap: .5rem; padding: 0 1rem 1rem;
}
.kpi-step-btn {
  flex-shrink: 0; width: 34px; border: 1.5px solid var(--rpt-border);
  border-radius: var(--rpt-radius); background: var(--rpt-surface);
  color: var(--rpt-muted); cursor: pointer; font-size: 1.1rem;
  display: flex; align-items: center; justify-content: center;
  transition: background .12s, border-color .12s, color .12s;
}
.kpi-step-btn:hover { background: var(--rpt-red-dim); border-color: var(--rpt-red); color: var(--rpt-red); }
.kpi-picker-wrap {
  display: flex; align-items: flex-start; gap: 1.1rem;
  flex: 1; flex-wrap: wrap;
}
.kpi-cal { flex: 1; min-width: 190px; max-width: 240px; }
.kpi-cal-nav {
  display: flex; justify-content: space-between; align-items: center;
  margin-bottom: .45rem;
}
.kpi-cal-nav-title {
  font-size: .8rem; font-weight: 700; color: var(--rpt-text);
  font-family: var(--dhs-font); letter-spacing: .02em;
}
.kpi-cal-nav-btn {
  width: 26px; height: 26px; border: none; background: transparent;
  border-radius: 50%; cursor: pointer; color: var(--rpt-muted);
  display: flex; align-items: center; justify-content: center; font-size: .85rem;
  transition: background .12s;
}
.kpi-cal-nav-btn:hover { background: var(--rpt-red-dim); color: var(--rpt-red); }
.kpi-cal-grid { display: grid; grid-template-columns: repeat(7, 1fr); gap: 2px; }
.kpi-cal-head {
  font-size: 9px; text-align: center; font-weight: 700; color: var(--rpt-muted);
  text-transform: uppercase; padding: 2px 0 4px; letter-spacing: .03em;
}
.kpi-cal-head.weekend { color: var(--rpt-red); }
.kpi-cal-day {
  font-size: .78rem; text-align: center; padding: 4px 2px; border-radius: 5px;
  cursor: pointer; color: var(--rpt-text); border: 1.5px solid transparent;
  transition: background .1s, border-color .1s; line-height: 1.5;
  font-weight: 500; user-select: none;
}
.kpi-cal-day:hover:not(.empty) { background: var(--rpt-red-dim); }
.kpi-cal-day.empty { cursor: default; }
.kpi-cal-day.today { border-color: var(--rpt-red); color: var(--rpt-red); font-weight: 700; }
.kpi-cal-day.selected {
  background: var(--rpt-red) !important; color: #fff !important;
  border-color: var(--rpt-red) !important; font-weight: 700;
}
.kpi-cal-day.weekend:not(.selected) { color: #b45309; }
/* range highlight between from-anchor and selected */
.kpi-cal-day.in-range { background: var(--rpt-red-dim); border-radius: 0; }
.kpi-cal-day.range-start { border-radius: 5px 0 0 5px; }
.kpi-cal-day.range-end   { border-radius: 0 5px 5px 0; }

/* ── Duration input beside calendar ──────────────────────────── */
.kpi-range-aside {
  display: flex; flex-direction: column; gap: .6rem;
  min-width: 130px; flex-shrink: 0; padding-top: 2px;
}
.kpi-range-aside label {
  font-size: .75rem; font-weight: 700; color: var(--rpt-muted);
  text-transform: uppercase; letter-spacing: .05em;
  font-family: var(--dhs-font);
}
.kpi-range-input-wrap { position: relative; }
.kpi-range-input {
  width: 100%; padding: .5rem .7rem; border: 1.5px solid var(--rpt-border);
  border-radius: var(--rpt-radius); font-size: 1rem; font-weight: 600;
  color: var(--rpt-text); background: var(--rpt-surface); transition: border-color .15s;
  font-family: var(--dhs-font);
}
.kpi-range-input:focus { outline: none; border-color: var(--rpt-red); box-shadow: 0 0 0 3px var(--rpt-red-dim); }
.kpi-range-hint { font-size: .73rem; color: var(--rpt-muted); line-height: 1.55; }
.kpi-range-hint code {
  background: #f1f5f9; padding: 1px 4px; border-radius: 3px;
  font-size: .71rem; color: var(--rpt-red); font-weight: 600;
}
.kpi-selected-label {
  font-size: .75rem; color: var(--rpt-muted); margin-top: .1rem;
  font-style: italic;
}
#kpi-selected-display { font-weight: 600; color: var(--rpt-text); }

/* ── Buttons ────────────────────────────────────────────────── */
.rpt-btn-primary {
  display: inline-flex; align-items: center; justify-content: center; gap: .4em;
  padding: .65rem 1.2rem; border: none; border-radius: var(--rpt-radius);
  background: var(--rpt-red); color: #fff; font-size: .9rem; font-weight: 600;
  cursor: pointer; transition: background .15s; width: 100%; font-family: var(--dhs-font);
}
.rpt-btn-primary:hover { background: var(--rpt-red-light); }
.rpt-btn-primary:disabled { opacity: .55; cursor: default; }
.rpt-btn-outline {
  display: inline-flex; align-items: center; justify-content: center; gap: .4em;
  padding: .6rem 1.2rem; border: 1.5px solid var(--rpt-red); border-radius: var(--rpt-radius);
  background: transparent; color: var(--rpt-red); font-size: .9rem; font-weight: 600;
  cursor: pointer; transition: background .15s; width: 100%; font-family: var(--dhs-font);
}
.rpt-btn-outline:hover { background: var(--rpt-red-dim); }
.rpt-btn-icon {
  display: inline-flex; align-items: center; justify-content: center;
  width: 36px; height: 36px; border: none; border-radius: 50%;
  background: rgba(0,0,0,.08); color: var(--rpt-muted); cursor: pointer; flex-shrink: 0;
}
.rpt-btn-icon:hover { background: rgba(0,0,0,.13); }
.rpt-error { color: #dc2626; font-size: .85rem; margin-top: .4rem; min-height: 1.2em; }

/* ── KPI rows ───────────────────────────────────────────────── */
.rpt-kpi-card { background: var(--rpt-surface); border-radius: var(--rpt-radius); border: 1px solid var(--rpt-border); box-shadow: var(--rpt-shadow); margin-bottom: .75rem; overflow: hidden; }
.rpt-kpi-row {
  display: flex; align-items: center; gap: .75rem; width: 100%;
  padding: 1rem; border: none; background: transparent; text-align: left;
  cursor: pointer; transition: background .12s;
}
.rpt-kpi-row:hover { background: #f8f9fb; }
.rpt-kpi-icon { flex-shrink: 0; width: 38px; height: 38px; border-radius: 10px; display: flex; align-items: center; justify-content: center; }
.members-row  .rpt-kpi-icon { background: #fde8ec; color: var(--rpt-red); }
.donations-row .rpt-kpi-icon { background: #fff3e0; color: var(--rpt-orange); }
.dshf-row     .rpt-kpi-icon { background: #f1e9fb; color: #6f42c1; }
.orders-row   .rpt-kpi-icon { background: #e8f0fc; color: var(--rpt-blue); }
.rpt-kpi-info { flex: 1; min-width: 0; }
.rpt-kpi-label { font-size: .9rem; font-weight: 600; color: var(--rpt-text); font-family: var(--dhs-font); }
.rpt-kpi-sub { font-size: .78rem; color: var(--rpt-muted); margin-top: .1rem; }
.rpt-kpi-value { font-size: 1.05rem; font-weight: 700; white-space: nowrap; font-family: var(--dhs-font); }
.members-row  .rpt-kpi-value { color: var(--rpt-red); }
.donations-row .rpt-kpi-value { color: var(--rpt-orange); }
.dshf-row     .rpt-kpi-value { color: #6f42c1; }
.orders-row   .rpt-kpi-value { color: var(--rpt-blue); }
.rpt-kpi-arrow { color: var(--rpt-border); font-size: 1.3rem; }
.rpt-kpi-divider { height: 1px; background: var(--rpt-border); margin: 0 1rem; }
.period-note { display: block; text-align: center; font-size: .78rem; color: var(--rpt-muted); margin-top: .5rem; }

/* ── Period toggle ──────────────────────────────────────────── */
.period-toggle { display: flex; border-radius: var(--rpt-radius); overflow: hidden; border: 1.5px solid var(--rpt-red); margin-bottom: .75rem; }
.period-btn { flex: 1; padding: .55rem .5rem; border: none; background: transparent; color: var(--rpt-red); font-size: .85rem; font-weight: 600; cursor: pointer; transition: background .12s, color .12s; font-family: var(--dhs-font); }
.period-btn.active { background: var(--rpt-red); color: #fff; }

/* ── Analysis ───────────────────────────────────────────────── */
.analysis-section { margin-bottom: 1.25rem; }
.section-header { display: flex; align-items: center; gap: .5rem; padding: .6rem .25rem; font-size: 1rem; font-weight: 700; margin-bottom: .5rem; font-family: var(--dhs-font); }
.members-header   { color: var(--rpt-red); }
.donations-header { color: var(--rpt-orange); }
.orders-header    { color: var(--rpt-blue); }
.newsletter-header { color: #2d7d46; }
.nl-form { display: flex; gap: .5rem; flex-wrap: wrap; margin-bottom: .75rem; }
.nl-form input { flex: 1 1 160px; padding: .45rem .6rem; border: 1px solid var(--rpt-border); border-radius: 6px; font-size: .9rem; }
.nl-table { width: 100%; border-collapse: collapse; font-size: .88rem; margin-top: .5rem; }
.nl-table th { text-align: left; padding: .4rem .6rem; background: #f3f4f6; border-bottom: 2px solid var(--rpt-border); font-weight: 600; }
.nl-table td { padding: .4rem .6rem; border-bottom: 1px solid var(--rpt-border); }
.btn-icon-danger { background: none; border: none; color: var(--rpt-red); cursor: pointer; font-size: 1rem; padding: 0 .25rem; }
.insight-card { background: #fafbfc; }
.insight-list { list-style: none; padding: .75rem 1rem; }
.insight-list li { padding: .35rem 0; font-size: .88rem; line-height: 1.5; color: var(--rpt-text); border-bottom: 1px solid var(--rpt-border); }
.insight-list li:last-child { border-bottom: none; }

/* ── Loading ────────────────────────────────────────────────── */
.loading-bar { display: flex; justify-content: center; gap: .4rem; padding: 1.5rem; }
.loading-dot { width: 9px; height: 9px; border-radius: 50%; background: var(--rpt-red); animation: rpt-pulse 1s ease-in-out infinite; }
.loading-dot:nth-child(2) { animation-delay: .2s; }
.loading-dot:nth-child(3) { animation-delay: .4s; }
@keyframes rpt-pulse { 0%,100%{transform:scale(.7);opacity:.5} 50%{transform:scale(1);opacity:1} }

/* ── Modals ─────────────────────────────────────────────────── */
.rpt-modal { position: fixed; inset: 0; z-index: 1055; background: rgba(0,0,0,.55); display: flex; align-items: flex-end; justify-content: center; }
.rpt-modal.hidden { display: none !important; }
.rpt-modal-fullscreen { width: 100%; height: 100%; position: absolute; inset: 0; display: flex; flex-direction: column; background: var(--rpt-surface); }
.rpt-modal-sheet {
  width: 100%; max-height: 90dvh; max-width: 720px;
  border-radius: 16px 16px 0 0; background: var(--rpt-surface);
  display: flex; flex-direction: column; overflow: hidden; margin: auto auto 0;
}
.rpt-modal-header {
  display: flex; align-items: center; justify-content: space-between;
  padding: .85rem 1rem .85rem 1.25rem; background: var(--rpt-red); color: #fff; flex-shrink: 0;
}
.rpt-modal-header h2 { font-size: 1rem; font-weight: 700; font-family: var(--dhs-font); }
.rpt-modal-header .rpt-btn-icon { background: rgba(255,255,255,.15); color: #fff; }
.rpt-modal-header .rpt-btn-icon:hover { background: rgba(255,255,255,.25); }
.map-controls { display: flex; align-items: center; gap: 1rem; padding: .6rem 1rem; background: var(--rpt-surface); border-bottom: 1px solid var(--rpt-border); flex-shrink: 0; font-size: .85rem; flex-wrap: wrap; }
.toggle-label { display: flex; align-items: center; gap: .35rem; cursor: pointer; font-weight: 500; }
.toggle-dot { display: inline-block; width: 12px; height: 12px; border-radius: 50%; }
.map-status { font-size: .78rem; color: var(--rpt-muted); margin-left: auto; }
#leaflet-map { flex: 1; width: 100%; min-height: 0; }
.table-wrapper { flex: 1; overflow: auto; padding: .5rem; }
.detail-table { width: max-content; min-width: 100%; border-collapse: collapse; font-size: .82rem; }
.detail-table th { position: sticky; top: 0; background: var(--rpt-red); color: #fff; padding: .55rem .75rem; text-align: left; font-weight: 600; white-space: nowrap; }
.detail-table td { padding: .45rem .75rem; border-bottom: 1px solid var(--rpt-border); white-space: nowrap; }
.detail-table tbody tr:hover { background: #f5f6f8; }
.detail-table tbody tr.clickable-row { cursor: pointer; }
.rpt-modal-sheet--narrow { max-width: 480px; }
.record-dl { display: grid; grid-template-columns: auto 1fr; gap: .3rem .75rem; padding: 1rem; font-size: .9rem; }
.record-dl dt { font-weight: 600; color: var(--rpt-muted); white-space: nowrap; }
.record-dl dd { margin: 0; word-break: break-word; }
.no-data { text-align: center; color: var(--rpt-muted); padding: 2rem; font-size: .9rem; }
.status-badge { display: inline-block; padding: .15rem .55rem; border-radius: 999px; font-size: .75rem; font-weight: 700; text-transform: uppercase; }
.status-success { background: #d1fae5; color: #065f46; }
.status-error   { background: #fee2e2; color: #991b1b; }
.status-pending { background: #fef3c7; color: #92400e; }

/* ── KPI-Mail ───────────────────────────────────────────────── */
.kpi-mail-recipients { display: flex; flex-direction: column; gap: .5rem; }
.kpi-mail-recipient { display: flex; align-items: center; gap: .6rem; font-size: .9rem; cursor: pointer; }
.kpi-mail-recipient input { width: 16px; height: 16px; accent-color: var(--rpt-red); }
.kpi-mail-recipient-email { color: var(--rpt-muted); font-size: .8rem; }
</style>

<!-- ── Tab Navigation (full-bleed) ──────────────────────────── -->
<div class="rpt-tab-wrap">
  <nav class="rpt-tabs" role="tablist">
    <button class="rpt-tab-btn active" data-tab="kpi"      role="tab" aria-selected="true">Kennzahlen</button>
    <button class="rpt-tab-btn"        data-tab="chart"    role="tab" aria-selected="false">Grafiken</button>
    <button class="rpt-tab-btn"        data-tab="analysis" role="tab" aria-selected="false">Interpretation</button>
    <button class="rpt-tab-btn"        data-tab="stsgob"   role="tab" aria-selected="false">STS-GOB</button>
  </nav>
</div>

<div class="rpt-main">

  <!-- ── KPI TAB ──────────────────────────────────────────────── -->
  <div class="rpt-pane" data-tab="kpi" role="tabpanel">
    <div class="rpt-card">
      <div class="rpt-card-header">Zeitraum auswählen</div>
      <form id="kpi-form" autocomplete="off">
        <div class="kpi-picker-outer">
          <button type="button" class="kpi-step-btn" id="kpi-step-prev" title="Periode zurück">&#10094;</button>

        <div class="kpi-picker-wrap">

          <!-- Mini-Kalender -->
          <div class="kpi-cal">
            <div class="kpi-cal-nav">
              <button type="button" class="kpi-cal-nav-btn" id="kpi-cal-prev" aria-label="Vorheriger Monat">&#8249;</button>
              <div class="kpi-cal-nav-title" id="kpi-cal-title"></div>
              <button type="button" class="kpi-cal-nav-btn" id="kpi-cal-next" aria-label="Nächster Monat">&#8250;</button>
            </div>
            <div class="kpi-cal-grid" id="kpi-cal-grid">
              <div class="kpi-cal-head">Mo</div>
              <div class="kpi-cal-head">Di</div>
              <div class="kpi-cal-head">Mi</div>
              <div class="kpi-cal-head">Do</div>
              <div class="kpi-cal-head">Fr</div>
              <div class="kpi-cal-head weekend">Sa</div>
              <div class="kpi-cal-head weekend">So</div>
            </div>
          </div>

          <!-- Anzahl + Auswerten -->
          <div class="kpi-range-aside">
            <div>
              <label for="kpi-range">Anzahl</label>
              <div class="kpi-range-input-wrap">
                <input id="kpi-range" class="kpi-range-input" type="text" value="0"
                       inputmode="text" placeholder="0" spellcheck="false">
              </div>
              <div class="kpi-range-hint" style="margin-top:.4rem;">
                <code>0</code> = exakt dieser Tag<br>
                <code>7</code> = 7 Tage zurück<br>
                <code>5w</code> = 5 Wochen<br>
                <code>2m</code> = 2 Monate<br>
                <code>3j</code> = 3 Jahre
              </div>
            </div>
            <div class="kpi-selected-label">
              Gewählt: <span id="kpi-selected-display">—</span>
            </div>
            <button type="submit" id="kpi-btn" class="rpt-btn-primary" style="margin-top:.3rem;">
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>
              Auswerten
            </button>
          </div>

        </div><!-- /kpi-picker-wrap -->
          <button type="button" class="kpi-step-btn" id="kpi-step-next" title="Periode vor">&#10095;</button>
        </div><!-- /kpi-picker-outer -->
      </form>
    </div>
    <p id="kpi-error" class="rpt-error" aria-live="polite"></p>
    <div id="kpi-content" class="hidden">
      <div class="rpt-kpi-card">
        <button class="rpt-kpi-row members-row" onclick="App.openDetail('members')">
          <span class="rpt-kpi-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg></span>
          <span class="rpt-kpi-info"><span class="rpt-kpi-label">Neue Mitglieder</span> <span id="kpi-members-count" class="rpt-kpi-sub">—</span></span>
          <span id="kpi-members-total" class="rpt-kpi-value">—</span>
          <span class="rpt-kpi-arrow">›</span>
        </button>
        <div class="rpt-kpi-divider"></div>
        <button class="rpt-kpi-row donations-row" onclick="App.openDetail('donations')">
          <span class="rpt-kpi-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"/></svg></span>
          <span class="rpt-kpi-info"><span class="rpt-kpi-label">Spenden</span> <span id="kpi-donations-count" class="rpt-kpi-sub">—</span></span>
          <span id="kpi-donations-total" class="rpt-kpi-value">—</span>
          <span class="rpt-kpi-arrow">›</span>
        </button>
        <div class="rpt-kpi-divider"></div>
        <button class="rpt-kpi-row dshf-row" onclick="App.openDetail('dshf')">
          <span class="rpt-kpi-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 12h-4l-3 9L9 3l-3 9H2"/></svg></span>
          <span class="rpt-kpi-info"><span class="rpt-kpi-label">DSHF</span> <span id="kpi-dshf-count" class="rpt-kpi-sub">—</span></span>
          <span id="kpi-dshf-total" class="rpt-kpi-value">—</span>
          <span class="rpt-kpi-arrow">›</span>
        </button>
        <div class="rpt-kpi-divider"></div>
        <button class="rpt-kpi-row orders-row" onclick="App.openDetail('orders')">
          <span class="rpt-kpi-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><line x1="3" y1="6" x2="21" y2="6"/><path d="M16 10a4 4 0 0 1-8 0"/></svg></span>
          <span class="rpt-kpi-info"><span class="rpt-kpi-label">Bestellungen</span> <span id="kpi-orders-total" class="rpt-kpi-sub">—</span></span>
          <span id="kpi-orders-count" class="rpt-kpi-value">—</span>
          <span class="rpt-kpi-arrow">›</span>
        </button>
      </div>
      <button id="map-btn" class="rpt-btn-outline" style="margin-bottom:.75rem">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="1 6 1 22 8 18 16 22 23 18 23 2 16 6 8 2 1 6"/><line x1="8" y1="2" x2="8" y2="18"/><line x1="16" y1="6" x2="16" y2="22"/></svg>
        Auf Karte anzeigen
      </button>
      <button id="kpi-mail-btn" class="rpt-btn-outline" style="margin-bottom:.75rem" data-csrf="<?= e(csrfToken()) ?>">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
        Per E-Mail senden
      </button>
      <p id="kpi-period" class="period-note"></p>
    </div>
  </div>

  <!-- ── CHART TAB ─────────────────────────────────────────────── -->
  <div class="rpt-pane hidden" data-tab="chart" role="tabpanel">
    <div class="rpt-card">
      <div class="rpt-card-header">Datumsbereich</div>
      <form id="chart-form" class="rpt-date-form">
        <div class="rpt-date-row">
          <div class="rpt-field"><label for="chart-from">Von</label><input id="chart-from" type="date"></div>
          <div class="rpt-field"><label for="chart-to">Bis</label><input id="chart-to" type="date"></div>
        </div>
        <button type="submit" id="chart-btn" class="rpt-btn-primary">Diagramme laden</button>
      </form>
    </div>
    <div class="rpt-card">
      <div class="rpt-card-header">Darstellungsoptionen</div>
      <div class="rpt-chart-controls">
        <label><input type="checkbox" id="chart-opt-cumulative"> Kumulierte Summe</label>
        <label><input type="checkbox" id="chart-opt-yoy"> Vorjahresvergleich</label>
        <label><input type="checkbox" id="chart-opt-ma" checked> Gleitender Ø (7 Tage)</label>
        <label><input type="checkbox" id="chart-opt-nl" checked> Newsletter-Marker</label>
      </div>
    </div>
    <p id="chart-error" class="rpt-error" aria-live="polite"></p>
    <div class="rpt-card">
      <div class="rpt-card-header rpt-chart-card-header">
        <span>Neue Mitglieder</span>
        <span class="rpt-chart-actions">
          <button type="button" class="rpt-chart-export-btn" data-chart="chart-members" data-fmt="png">PNG</button>
          <button type="button" class="rpt-chart-export-btn" data-chart="chart-members" data-fmt="csv">CSV</button>
        </span>
      </div>
      <div class="rpt-chart-wrap"><canvas id="chart-members"></canvas></div>
      <p id="chart-members-trend" class="chart-trend-note"></p>
    </div>
    <div class="rpt-card">
      <div class="rpt-card-header rpt-chart-card-header">
        <span>Spenden (€)</span>
        <span class="rpt-chart-actions">
          <button type="button" class="rpt-chart-export-btn" data-chart="chart-donations" data-fmt="png">PNG</button>
          <button type="button" class="rpt-chart-export-btn" data-chart="chart-donations" data-fmt="csv">CSV</button>
        </span>
      </div>
      <div class="rpt-chart-wrap"><canvas id="chart-donations"></canvas></div>
      <p id="chart-donations-trend" class="chart-trend-note"></p>
    </div>
    <div class="rpt-card">
      <div class="rpt-card-header rpt-chart-card-header">
        <span>Bestellungen (Anzahl)</span>
        <span class="rpt-chart-actions">
          <button type="button" class="rpt-chart-export-btn" data-chart="chart-orders" data-fmt="png">PNG</button>
          <button type="button" class="rpt-chart-export-btn" data-chart="chart-orders" data-fmt="csv">CSV</button>
        </span>
      </div>
      <div class="rpt-chart-wrap"><canvas id="chart-orders"></canvas></div>
      <p id="chart-orders-trend" class="chart-trend-note"></p>
    </div>
  </div>


  <!-- ── ANALYSIS TAB ───────────────────────────────────────────── -->
  <div class="rpt-pane hidden" data-tab="analysis" role="tabpanel">
    <div class="period-toggle" role="group">
      <button class="period-btn active" data-period="all">Alle Daten</button>
      <button class="period-btn" data-period="3months">Letzte 3 Monate</button>
    </div>
    <div id="analysis-loading" class="hidden loading-bar"><div class="loading-dot"></div><div class="loading-dot"></div><div class="loading-dot"></div></div>
    <p id="analysis-error" class="rpt-error" aria-live="polite"></p>
    <div id="analysis-content" class="hidden">
      <div class="analysis-section">
        <div class="section-header members-header">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>Mitglieder
        </div>
        <div class="rpt-card insight-card"><ul id="insights-members" class="insight-list"></ul></div>
        <div class="rpt-card"><div class="rpt-card-subheader">Nach Wochentag (Anzahl + Summe)</div><div class="rpt-chart-wrap"><canvas id="ac-members-wd"></canvas></div></div>
        <div class="rpt-card"><div class="rpt-card-subheader">Nach Monat (Anzahl + Summe)</div><div class="rpt-chart-wrap"><canvas id="ac-members-mo"></canvas></div></div>
      </div>
      <div class="analysis-section">
        <div class="section-header donations-header">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"/></svg>Spenden
        </div>
        <div class="rpt-card insight-card"><ul id="insights-donations" class="insight-list"></ul></div>
        <div class="rpt-card"><div class="rpt-card-subheader">Nach Wochentag (Anzahl + Summe)</div><div class="rpt-chart-wrap"><canvas id="ac-donations-wd"></canvas></div></div>
        <div class="rpt-card"><div class="rpt-card-subheader">Nach Monat (Anzahl + Summe)</div><div class="rpt-chart-wrap"><canvas id="ac-donations-mo"></canvas></div></div>
      </div>
      <div class="analysis-section">
        <div class="section-header orders-header">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><line x1="3" y1="6" x2="21" y2="6"/><path d="M16 10a4 4 0 0 1-8 0"/></svg>Bestellungen
        </div>
        <div class="rpt-card insight-card"><ul id="insights-orders" class="insight-list"></ul></div>
        <div class="rpt-card"><div class="rpt-card-subheader">Nach Wochentag</div><div class="rpt-chart-wrap"><canvas id="ac-orders-wd"></canvas></div></div>
        <div class="rpt-card"><div class="rpt-card-subheader">Nach Monat</div><div class="rpt-chart-wrap"><canvas id="ac-orders-mo"></canvas></div></div>
        <div class="rpt-card"><div class="rpt-card-subheader">Nach Uhrzeit</div><div class="rpt-chart-wrap"><canvas id="ac-orders-hr"></canvas></div></div>
      </div>
      <div class="analysis-section">
        <div class="section-header newsletter-header">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>Newsletter
        </div>
        <div class="rpt-card insight-card"><ul id="insights-newsletter" class="insight-list"></ul></div>
        <div class="rpt-card">
          <div class="rpt-card-subheader">Versendungen eintragen</div>
          <div style="padding:0 1rem .75rem">
            <form id="nl-form" class="nl-form">
              <input id="nl-datetime" type="datetime-local" required placeholder="Versanddatum">
              <input id="nl-subject" type="text" placeholder="Betreff (optional)" maxlength="255">
              <button type="submit" class="rpt-btn-primary" style="width:auto;padding:.45rem .9rem">Hinzufügen</button>
            </form>
            <p id="nl-form-error" class="rpt-error"></p>
            <table id="nl-table" class="nl-table hidden">
              <thead><tr><th>Datum / Uhrzeit</th><th>Betreff</th><th>Aktion</th></tr></thead>
              <tbody id="nl-tbody"></tbody>
            </table>
          </div>
        </div>
      </div>
      <p id="analysis-period" class="period-note" style="margin-bottom:1.5rem"></p>
    </div>
  </div>

  <!-- ── STS-GOB TAB ────────────────────────────────────────────── -->
  <div class="rpt-pane hidden" data-tab="stsgob" role="tabpanel">
    <div class="rpt-card">
      <div class="rpt-card-header">STS-GOB – Navision Export</div>
      <form id="stsgob-form" class="rpt-date-form" onsubmit="return false;">
        <div class="rpt-field"><label for="stsgob-search">Suche</label><input id="stsgob-search" type="search" placeholder="Identifikation, E-Mail, Name …"></div>
        <button type="button" class="rpt-btn-primary" onclick="App.loadStsgob()">Laden</button>
      </form>
    </div>
    <p id="stsgob-error" class="rpt-error" aria-live="polite"></p>
    <div id="stsgob-loading" class="hidden loading-bar"><div class="loading-dot"></div><div class="loading-dot"></div><div class="loading-dot"></div></div>
    <div id="stsgob-content" class="hidden">
      <p id="stsgob-count" class="period-note"></p>
      <div style="overflow:auto;max-height:60vh;border:1px solid var(--rpt-border);border-radius:var(--rpt-radius);">
        <table class="detail-table"><thead><tr><th>Identifikation</th><th>E-Mail</th><th>Zeitpunkt</th><th>Artikel</th><th>Betrag</th><th>Status</th></tr></thead><tbody id="stsgob-tbody"></tbody></table>
      </div>
    </div>
  </div>

</div><!-- /rpt-main -->

<!-- ── Map Modal ─────────────────────────────────────────────── -->
<div id="modal-map" class="rpt-modal hidden" role="dialog" aria-modal="true">
  <div class="rpt-modal-fullscreen">
    <header class="rpt-modal-header">
      <h2>Geografische Verteilung</h2>
      <button onclick="App.closeMap()" class="rpt-btn-icon" aria-label="Schließen"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
    </header>
    <div class="map-controls">
      <label class="toggle-label"><input type="checkbox" id="toggle-members" checked onchange="App.refreshMapMarkers()"><span class="toggle-dot" style="background:#C8001A"></span> Mitglieder</label>
      <label class="toggle-label"><input type="checkbox" id="toggle-donations" checked onchange="App.refreshMapMarkers()"><span class="toggle-dot" style="background:#ff8c00"></span> Spender</label>
      <span id="map-status" class="map-status"></span>
    </div>
    <div id="leaflet-map"></div>
  </div>
</div>

<!-- ── Detail Modal ──────────────────────────────────────────── -->
<div id="modal-detail" class="rpt-modal hidden" role="dialog" aria-modal="true">
  <div class="rpt-modal-sheet">
    <header class="rpt-modal-header">
      <h2 id="detail-title">Details</h2>
      <button onclick="App.closeDetail()" class="rpt-btn-icon" aria-label="Schließen"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
    </header>
    <div id="detail-loading" class="hidden loading-bar"><div class="loading-dot"></div><div class="loading-dot"></div><div class="loading-dot"></div></div>
    <p id="detail-error" class="rpt-error" style="padding:0 1rem" aria-live="polite"></p>
    <div id="detail-content" class="table-wrapper"></div>
  </div>
</div>

<!-- ── Order Modal ───────────────────────────────────────────── -->
<div id="modal-order" class="rpt-modal hidden" role="dialog" aria-modal="true">
  <div class="rpt-modal-sheet rpt-modal-sheet--narrow">
    <header class="rpt-modal-header">
      <h2>Bestellung</h2>
      <button onclick="App.closeOrder()" class="rpt-btn-icon" aria-label="Schließen"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
    </header>
    <div id="order-loading" class="hidden loading-bar"><div class="loading-dot"></div><div class="loading-dot"></div><div class="loading-dot"></div></div>
    <p id="order-error" class="rpt-error" style="padding:0 1rem" aria-live="polite"></p>
    <dl id="order-content" class="record-dl"></dl>
  </div>
</div>

<!-- ── STS-GOB Status Modal ──────────────────────────────────── -->
<div id="modal-stsgob" class="rpt-modal hidden" role="dialog" aria-modal="true">
  <div class="rpt-modal-sheet">
    <header class="rpt-modal-header">
      <h2 id="stsgob-detail-title">Navision Export-Status</h2>
      <button onclick="App.closeStsgobDetail()" class="rpt-btn-icon" aria-label="Schließen"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
    </header>
    <div id="stsgob-detail-loading" class="hidden loading-bar"><div class="loading-dot"></div><div class="loading-dot"></div><div class="loading-dot"></div></div>
    <p id="stsgob-detail-error" class="rpt-error" style="padding:0 1rem" aria-live="polite"></p>
    <div id="stsgob-detail-content" class="table-wrapper"></div>
  </div>
</div>

<!-- ── KPI-Mail Modal ────────────────────────────────────────── -->
<div id="modal-kpi-mail" class="rpt-modal hidden" role="dialog" aria-modal="true">
  <div class="rpt-modal-sheet rpt-modal-sheet--narrow">
    <header class="rpt-modal-header">
      <h2>Report per E-Mail senden</h2>
      <button onclick="App.closeKpiMail()" class="rpt-btn-icon" aria-label="Schließen"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
    </header>
    <div style="padding:1rem 1.25rem;">
      <p id="kpi-mail-period" class="period-note" style="text-align:left;margin:0 0 1rem;"></p>
      <p style="font-size:.82rem;font-weight:600;color:var(--rpt-muted);text-transform:uppercase;letter-spacing:.05em;margin-bottom:.5rem;">Empfänger</p>
      <div id="kpi-mail-recipients" class="kpi-mail-recipients">
        <?php foreach (REPORTING_MAIL_RECIPIENTS as $rcptEmail => $rcptName): ?>
        <label class="kpi-mail-recipient">
          <input type="checkbox" name="kpi-mail-recipient" value="<?= e($rcptEmail) ?>" checked>
          <span><?= e($rcptName) ?> <span class="kpi-mail-recipient-email">&lt;<?= e($rcptEmail) ?>&gt;</span></span>
        </label>
        <?php endforeach; ?>
      </div>
      <p id="kpi-mail-error" class="rpt-error" aria-live="polite"></p>
      <button id="kpi-mail-send-btn" class="rpt-btn-primary" style="margin-top:1rem;" onclick="App.sendKpiMail()">Senden</button>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.5.1/dist/chart.umd.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chartjs-plugin-zoom@2/dist/chartjs-plugin-zoom.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chartjs-plugin-annotation@3/dist/chartjs-plugin-annotation.min.js"></script>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<?php layoutEnd(<<<'JS'
'use strict';

const App = (() => {

  const s = {
    activeTab: 'kpi',
    kpiFrom: today(), kpiTo: today(),
    // calendar state
    kpiCalYear:  new Date().getFullYear(),
    kpiCalMonth: new Date().getMonth(),   // 0-indexed
    kpiCalDay:   new Date().getDate(),
    chartFrom: daysAgo(30), chartTo: today(),
    analysisPeriod: 'all',
    charts: [], analysisCharts: [],
    leafletMap: null, mapMarkers: [], coordCache: {}, mapData: null,
    chartsLoaded: false, analysisLoaded: false,
  };

  // ── API ──────────────────────────────────────────────────────
  async function api(method, path, body = null, params = null) {
    const route = path.replace(/^\//, '');
    const base  = location.href.replace(/[^/]*(\?.*)?$/, '');
    const url   = new URL('reporting_api.php', base);
    url.searchParams.set('route', route);
    if (params) {
      Object.entries(params).forEach(([k, v]) => {
        if (v !== null && v !== undefined && v !== '') url.searchParams.set(k, v);
      });
    }
    const opts = { method, headers: { 'Content-Type': 'application/json' } };
    if (body) opts.body = JSON.stringify(body);
    const res  = await fetch(url.toString(), opts);
    const json = await res.json();
    if (!res.ok) throw new Error(json.error || `HTTP ${res.status}`);
    return json;
  }

  // ── Calendar helpers ─────────────────────────────────────────
  function isoDate(y, m, d) {
    return `${y}-${String(m + 1).padStart(2, '0')}-${String(d).padStart(2, '0')}`;
  }

  function parseDuration(raw, anchorDate) {
    // anchorDate: JS Date object (selected day)
    const str = String(raw).trim().toLowerCase().replace(/\s/g, '');
    const anchor = new Date(anchorDate);
    anchor.setHours(0, 0, 0, 0);
    const toDate = isoDate(anchor.getFullYear(), anchor.getMonth(), anchor.getDate());

    if (str === '0' || str === '') {
      return { from: toDate, to: toDate };
    }
    const match = str.match(/^(\d+)(w|m|j|d)?$/);
    if (!match) return null;

    const n    = parseInt(match[1], 10);
    const unit = match[2] || 'd';
    const from = new Date(anchor);

    if (unit === 'd') from.setDate(from.getDate() - n);
    else if (unit === 'w') from.setDate(from.getDate() - n * 7);
    else if (unit === 'm') from.setMonth(from.getMonth() - n);
    else if (unit === 'j') from.setFullYear(from.getFullYear() - n);

    return {
      from: isoDate(from.getFullYear(), from.getMonth(), from.getDate()),
      to:   toDate,
    };
  }

  const DE_MONTHS = ['Januar','Februar','März','April','Mai','Juni',
                     'Juli','August','September','Oktober','November','Dezember'];
  const DE_MONTHS_SHORT = ['Jan','Feb','Mär','Apr','Mai','Jun','Jul','Aug','Sep','Okt','Nov','Dez'];

  function renderKpiCal() {
    const y = s.kpiCalYear, m = s.kpiCalMonth;
    document.getElementById('kpi-cal-title').textContent = `${DE_MONTHS[m]} ${y}`;

    const grid = document.getElementById('kpi-cal-grid');
    // Remove all day cells (keep the 7 header cells)
    const headers = Array.from(grid.querySelectorAll('.kpi-cal-head'));
    grid.innerHTML = '';
    headers.forEach(h => grid.appendChild(h));

    const firstDay = new Date(y, m, 1).getDay(); // 0=Sun
    const daysInMonth = new Date(y, m + 1, 0).getDate();
    // Convert Sunday-first to Monday-first offset
    const offset = (firstDay + 6) % 7;

    const todayStr = today();
    const selStr   = isoDate(y, m, s.kpiCalDay);

    // Calculate range highlight if duration input valid
    let rangeFrom = null, rangeTo = null;
    const rangeVal = document.getElementById('kpi-range')?.value ?? '0';
    const anchor   = new Date(s.kpiCalYear, s.kpiCalMonth, s.kpiCalDay);
    const parsed   = parseDuration(rangeVal, anchor);
    if (parsed && parsed.from !== parsed.to) {
      rangeFrom = parsed.from;
      rangeTo   = parsed.to;
    }

    // Empty cells
    for (let i = 0; i < offset; i++) {
      const el = document.createElement('div');
      el.className = 'kpi-cal-day empty';
      grid.appendChild(el);
    }

    for (let d = 1; d <= daysInMonth; d++) {
      const el      = document.createElement('div');
      const dayStr  = isoDate(y, m, d);
      const dow     = new Date(y, m, d).getDay(); // 0=Sun,6=Sat
      const isWknd  = dow === 0 || dow === 6;
      const isSel   = (d === s.kpiCalDay);
      const isToday = (dayStr === todayStr);
      const inRange = rangeFrom && rangeTo && dayStr >= rangeFrom && dayStr <= rangeTo && !isSel;

      let cls = 'kpi-cal-day';
      if (isWknd)  cls += ' weekend';
      if (isToday) cls += ' today';
      if (isSel)   cls += ' selected';
      if (inRange) cls += ' in-range';

      el.className   = cls;
      el.textContent = d;
      el.dataset.day = d;
      el.addEventListener('click', () => {
        s.kpiCalDay = d;
        updateKpiSelectedLabel();
        renderKpiCal();
      });
      grid.appendChild(el);
    }
  }

  function updateKpiSelectedLabel() {
    const anchor = new Date(s.kpiCalYear, s.kpiCalMonth, s.kpiCalDay);
    const rangeVal = document.getElementById('kpi-range')?.value ?? '0';
    const parsed   = parseDuration(rangeVal, anchor);
    const dispEl   = document.getElementById('kpi-selected-display');
    if (!parsed) { dispEl.textContent = '–'; return; }
    if (parsed.from === parsed.to) {
      // format as DD.MM.YYYY
      const [y, mo, d] = parsed.to.split('-');
      dispEl.textContent = `${d}.${mo}.${y}`;
    } else {
      const fmt = s => { const [y,mo,d] = s.split('-'); return `${d}.${mo}.${y}`; };
      dispEl.textContent = `${fmt(parsed.from)} – ${fmt(parsed.to)}`;
    }
  }

  let _kpiStepTimer = null;

  // Liest Kalendertag + Anzahl-Feld aus, unabhängig davon, ob "Auswerten" bereits geklickt wurde.
  function computeKpiPeriod() {
    const anchor   = new Date(s.kpiCalYear, s.kpiCalMonth, s.kpiCalDay);
    const rangeVal = document.getElementById('kpi-range').value;
    return parseDuration(rangeVal, anchor);
  }

  function stepKpiPeriod(dir) {
    const rangeVal = (document.getElementById('kpi-range')?.value ?? '0').trim().toLowerCase().replace(/\s/g, '');
    let n = 1, unit = 'd';
    if (rangeVal !== '0' && rangeVal !== '') {
      const m = rangeVal.match(/^(\d+)(w|m|j|d)?$/);
      if (m) { n = Math.max(1, parseInt(m[1], 10)); unit = m[2] || 'd'; }
    }
    const anchor = new Date(s.kpiCalYear, s.kpiCalMonth, s.kpiCalDay);
    if      (unit === 'd') anchor.setDate(anchor.getDate() + dir * n);
    else if (unit === 'w') anchor.setDate(anchor.getDate() + dir * n * 7);
    else if (unit === 'm') anchor.setMonth(anchor.getMonth() + dir * n);
    else if (unit === 'j') anchor.setFullYear(anchor.getFullYear() + dir * n);
    s.kpiCalYear  = anchor.getFullYear();
    s.kpiCalMonth = anchor.getMonth();
    s.kpiCalDay   = anchor.getDate();
    renderKpiCal();
    updateKpiSelectedLabel();

    clearTimeout(_kpiStepTimer);
    _kpiStepTimer = setTimeout(() => document.getElementById('kpi-form').requestSubmit(), 700);
  }

  // ── Init ─────────────────────────────────────────────────────
  function initDashboard() {
    document.getElementById('chart-from').value = s.chartFrom;
    document.getElementById('chart-to').value   = s.chartTo;

    // Init calendar
    renderKpiCal();
    updateKpiSelectedLabel();

    document.getElementById('kpi-step-prev').onclick = () => stepKpiPeriod(-1);
    document.getElementById('kpi-step-next').onclick = () => stepKpiPeriod(+1);

    document.getElementById('kpi-cal-prev').onclick = () => {
      s.kpiCalMonth--;
      if (s.kpiCalMonth < 0) { s.kpiCalMonth = 11; s.kpiCalYear--; }
      // clamp selected day to valid range
      const maxDay = new Date(s.kpiCalYear, s.kpiCalMonth + 1, 0).getDate();
      if (s.kpiCalDay > maxDay) s.kpiCalDay = maxDay;
      renderKpiCal();
      updateKpiSelectedLabel();
    };
    document.getElementById('kpi-cal-next').onclick = () => {
      s.kpiCalMonth++;
      if (s.kpiCalMonth > 11) { s.kpiCalMonth = 0; s.kpiCalYear++; }
      const maxDay = new Date(s.kpiCalYear, s.kpiCalMonth + 1, 0).getDate();
      if (s.kpiCalDay > maxDay) s.kpiCalDay = maxDay;
      renderKpiCal();
      updateKpiSelectedLabel();
    };
    document.getElementById('kpi-range').addEventListener('input', () => {
      updateKpiSelectedLabel();
      renderKpiCal(); // re-render to update range highlight
    });

    document.querySelectorAll('.rpt-tab-btn').forEach(btn => {
      btn.onclick = () => switchTab(btn.dataset.tab);
    });
    document.getElementById('kpi-form').onsubmit = (e) => {
      e.preventDefault();
      const parsed = computeKpiPeriod();
      const errEl  = document.getElementById('kpi-error');
      if (!parsed) {
        errEl.textContent = 'Ungültige Eingabe — z.B. 0, 7, 5w, 2m, 3j';
        return;
      }
      errEl.textContent = '';
      s.kpiFrom = parsed.from;
      s.kpiTo   = parsed.to;
      loadKpis();
    };
    document.getElementById('chart-form').onsubmit = (e) => {
      e.preventDefault();
      s.chartFrom    = document.getElementById('chart-from').value;
      s.chartTo      = document.getElementById('chart-to').value;
      s.chartsLoaded = false;
      loadCharts();
    };
    ['chart-opt-cumulative', 'chart-opt-yoy', 'chart-opt-ma', 'chart-opt-nl'].forEach(id => {
      document.getElementById(id)?.addEventListener('change', () => { if (s.chartsLoaded) loadCharts(); });
    });
    document.querySelectorAll('.rpt-chart-export-btn').forEach(btn => {
      btn.onclick = () => {
        if (btn.dataset.fmt === 'png') exportChartPng(btn.dataset.chart);
        else exportChartCsv(btn.dataset.chart);
      };
    });
    document.querySelectorAll('.period-btn').forEach(btn => {
      btn.onclick = () => {
        document.querySelectorAll('.period-btn').forEach(b => b.classList.remove('active'));
        btn.classList.add('active');
        s.analysisPeriod = btn.dataset.period;
        s.analysisLoaded = false;
        loadAnalysis();
      };
    });
    document.getElementById('map-btn').onclick = () => openMap();
    document.getElementById('kpi-mail-btn').onclick = () => openKpiMail();
    document.getElementById('stsgob-search').addEventListener('keydown', e => {
      if (e.key === 'Enter') loadStsgob();
    });
    loadKpis();
  }

  function switchTab(tab) {
    if (s.activeTab === tab) return;
    s.activeTab = tab;
    document.querySelectorAll('.rpt-tab-btn').forEach(b => {
      b.classList.toggle('active', b.dataset.tab === tab);
      b.setAttribute('aria-selected', b.dataset.tab === tab ? 'true' : 'false');
    });
    document.querySelectorAll('.rpt-pane').forEach(c => {
      c.classList.toggle('hidden', c.dataset.tab !== tab);
    });
    if (tab === 'chart'    && !s.chartsLoaded)   loadCharts();
    if (tab === 'analysis' && !s.analysisLoaded) loadAnalysis();
    if (tab === 'stsgob') loadStsgob();
  }

  // ── KPIs ─────────────────────────────────────────────────────
  async function loadKpis() {
    const btn     = document.getElementById('kpi-btn');
    const errEl   = document.getElementById('kpi-error');
    const content = document.getElementById('kpi-content');
    setBtn(btn, true, 'Lädt…');
    errEl.textContent = '';
    content.classList.add('hidden');
    try {
      const data = await api('GET', '/kpis', null, { from: s.kpiFrom, to: s.kpiTo });
      document.getElementById('kpi-members-count').textContent   = data.members.count + ' Mitglieder';
      document.getElementById('kpi-members-total').textContent   = fmtCurrency(data.members.total);
      document.getElementById('kpi-donations-count').textContent = data.donations.count + ' Spender';
      document.getElementById('kpi-donations-total').textContent = fmtCurrency(data.donations.total);
      document.getElementById('kpi-dshf-count').textContent      = data.dshf.count + ' Spender';
      document.getElementById('kpi-dshf-total').textContent      = fmtCurrency(data.dshf.total);
      document.getElementById('kpi-orders-count').textContent    = data.orders.count;
      document.getElementById('kpi-orders-total').textContent    = fmtCurrency(data.orders.total);
      document.getElementById('kpi-period').textContent          = `Zeitraum: ${fmtDateDe(data.period.from)} – ${fmtDateDe(data.period.to)}`;
      content.classList.remove('hidden');
    } catch (err) {
      errEl.textContent = err.message;
    } finally {
      setBtn(btn, false, 'Auswerten');
    }
  }

  // ── Charts ────────────────────────────────────────────────────
  async function loadCharts() {
    const btn   = document.getElementById('chart-btn');
    const errEl = document.getElementById('chart-error');
    setBtn(btn, true, 'Lädt…');
    errEl.textContent = '';
    try {
      const data = await api('GET', '/chart', null, { from: s.chartFrom, to: s.chartTo });
      s.chartsLoaded = true;

      let prevData = null;
      if (document.getElementById('chart-opt-yoy')?.checked) {
        try {
          prevData = await api('GET', '/chart', null, { from: shiftYears(s.chartFrom, -1), to: shiftYears(s.chartTo, -1) });
        } catch { prevData = null; }
      }

      let newsletterSends = [];
      if (document.getElementById('chart-opt-nl')?.checked) {
        try {
          const nl = await api('GET', '/newsletter');
          newsletterSends = (nl || []).filter(n => {
            const d = String(n.sent_at).substring(0, 10);
            return d >= s.chartFrom && d <= s.chartTo;
          });
        } catch { newsletterSends = []; }
      }

      setTimeout(() => {
        destroyCharts();
        renderChartSection('chart-members',   data, prevData, newsletterSends, 'members',   'rgba(200,0,26,0.75)',   'rgba(200,0,26,1)');
        renderChartSection('chart-donations', data, prevData, newsletterSends, 'donations', 'rgba(255,140,0,0.75)', 'rgba(255,140,0,1)');
        renderOrdersChart(data, prevData);
      }, 50);
    } catch (err) {
      errEl.textContent = err.message;
    } finally {
      setBtn(btn, false, 'Diagramme laden');
    }
  }

  // ── Analysis ──────────────────────────────────────────────────
  async function loadAnalysis() {
    const loadingEl = document.getElementById('analysis-loading');
    const errEl     = document.getElementById('analysis-error');
    const content   = document.getElementById('analysis-content');
    loadingEl.classList.remove('hidden');
    errEl.textContent = '';
    content.classList.add('hidden');
    destroyAnalysisCharts();
    try {
      const data = await api('GET', '/analysis', null, { period: s.analysisPeriod });
      s.analysisLoaded = true;
      for (const section of ['members', 'donations', 'orders']) {
        const el = document.getElementById(`insights-${section}`);
        if (el) el.innerHTML = (data[section].insights || []).map(i => `<li>${renderMd(i)}</li>`).join('');
      }
      const nlIns = document.getElementById('insights-newsletter');
      if (nlIns) nlIns.innerHTML = (data.newsletter?.insights || []).map(i => `<li>${renderMd(i)}</li>`).join('');
      renderNewsletterTable(data.newsletter?.sends || []);
      initNewsletterForm();
      const periodEl = document.getElementById('analysis-period');
      if (periodEl) periodEl.textContent = `Zeitraum: ${fmtDateDe(data.from)} – ${fmtDateDe(data.to)}`;
      setTimeout(() => {
        buildDualWeekdayChart('ac-members-wd', data.members.weekday, 'rgba(200,0,26,0.75)', 'rgba(200,0,26,1)');
        buildDualMonthChart  ('ac-members-mo', data.members.month,   'rgba(200,0,26,0.75)', 'rgba(200,0,26,1)');
        buildDualWeekdayChart('ac-donations-wd', data.donations.weekday, 'rgba(255,140,0,0.75)', 'rgba(255,140,0,1)');
        buildDualMonthChart  ('ac-donations-mo', data.donations.month,   'rgba(255,140,0,0.75)', 'rgba(255,140,0,1)');
        buildWeekdayChart('ac-orders-wd', data.orders.weekday, '#1e64c8');
        buildMonthChart  ('ac-orders-mo', data.orders.month,   '#1e64c8');
        if (data.orders.hour) buildHourChart('ac-orders-hr', data.orders.hour, '#1e64c8');
      }, 100);
      content.classList.remove('hidden');
    } catch (err) {
      errEl.textContent = err.message;
    } finally {
      loadingEl.classList.add('hidden');
    }
  }

  // ── Newsletter ─────────────────────────────────────────────────
  function renderNewsletterTable(sends) {
    const table = document.getElementById('nl-table');
    const tbody = document.getElementById('nl-tbody');
    if (!table || !tbody) return;
    if (!sends.length) { table.classList.add('hidden'); return; }
    table.classList.remove('hidden');
    tbody.innerHTML = sends.map(nl => {
      const dt = nl.sent_at.replace('T', ' ').substring(0, 16);
      return `<tr><td>${dt}</td><td>${nl.subject || '–'}</td><td><button class="btn-icon-danger" onclick="App.deleteNewsletter(${nl.id})">✕</button></td></tr>`;
    }).join('');
  }

  function initNewsletterForm() {
    const form = document.getElementById('nl-form');
    if (!form || form.dataset.bound) return;
    form.dataset.bound = '1';
    form.onsubmit = async (e) => {
      e.preventDefault();
      const errEl   = document.getElementById('nl-form-error');
      errEl.textContent = '';
      const sent_at = document.getElementById('nl-datetime').value;
      const subject = document.getElementById('nl-subject').value.trim();
      if (!sent_at) { errEl.textContent = 'Bitte Datum und Uhrzeit angeben.'; return; }
      try {
        await api('POST', '/newsletter', { sent_at, subject });
        form.reset();
        s.analysisLoaded = false;
        loadAnalysis();
      } catch (err) {
        errEl.textContent = err.message;
      }
    };
  }

  async function deleteNewsletter(id) {
    if (!confirm('Versendung löschen?')) return;
    try {
      await api('DELETE', `/newsletter?id=${id}`);
      s.analysisLoaded = false;
      loadAnalysis();
    } catch (err) { alert(err.message); }
  }

  // ── Map ───────────────────────────────────────────────────────
  function openMap() {
    document.getElementById('modal-map').classList.remove('hidden');
    setTimeout(() => {
      if (!s.leafletMap) {
        s.leafletMap = L.map('leaflet-map', { zoomControl: true }).setView([51.2, 10.4], 6);
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
          attribution: '© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
          maxZoom: 18,
        }).addTo(s.leafletMap);
      }
      setTimeout(() => s.leafletMap.invalidateSize(), 100);
      if (!s.mapData) loadMapData(); else renderMapMarkers();
    }, 350);
  }

  function closeMap() { document.getElementById('modal-map').classList.add('hidden'); }

  // ── KPI-Mail ──────────────────────────────────────────────────
  function openKpiMail() {
    // Aktuelle Picker-Auswahl übernehmen, auch wenn "Auswerten" noch nicht geklickt wurde.
    const parsed = computeKpiPeriod();
    if (parsed) { s.kpiFrom = parsed.from; s.kpiTo = parsed.to; }
    document.getElementById('kpi-mail-period').textContent = `Zeitraum: ${fmtDateDe(s.kpiFrom)} – ${fmtDateDe(s.kpiTo)}`;
    document.getElementById('kpi-mail-error').textContent = '';
    document.getElementById('modal-kpi-mail').classList.remove('hidden');
  }

  function closeKpiMail() { document.getElementById('modal-kpi-mail').classList.add('hidden'); }

  async function sendKpiMail() {
    const btn   = document.getElementById('kpi-mail-send-btn');
    const errEl = document.getElementById('kpi-mail-error');
    const recipients = Array.from(document.querySelectorAll('#kpi-mail-recipients input:checked')).map(el => el.value);
    if (!recipients.length) { errEl.textContent = 'Bitte mindestens einen Empfänger auswählen.'; return; }
    errEl.textContent = '';
    setBtn(btn, true, 'Sende…');
    try {
      const csrf = document.getElementById('kpi-mail-btn').dataset.csrf;
      const res  = await api('POST', '/kpi_mail', { from: s.kpiFrom, to: s.kpiTo, recipients, csrf_token: csrf });
      const failed = res.sent.filter(r => !r.ok);
      if (failed.length) {
        errEl.textContent = `Fehler beim Versand an: ${failed.map(f => f.to).join(', ')}`;
      } else {
        closeKpiMail();
      }
    } catch (err) {
      errEl.textContent = err.message;
    } finally {
      setBtn(btn, false, 'Senden');
    }
  }

  async function loadMapData() {
    const statusEl = document.getElementById('map-status');
    statusEl.textContent = 'Lade Daten…';
    try {
      const data = await api('GET', '/map', null, { from: s.kpiFrom, to: s.kpiTo });
      s.mapData = data;
      const seen = new Set(), queue = [];
      for (const loc of [...data.members, ...data.donations]) {
        const key = coordKey(loc);
        if (!seen.has(key)) { seen.add(key); queue.push(loc); }
      }
      for (let i = 0; i < queue.length; i++) {
        const loc = queue[i];
        statusEl.textContent = `Geocodiere ${i + 1}/${queue.length}: ${loc.city || loc.plz}`;
        s.coordCache[coordKey(loc)] = await geocode(loc);
        renderMapMarkers();
      }
      statusEl.textContent = '';
      renderMapMarkers();
    } catch (err) { statusEl.textContent = 'Fehler: ' + err.message; }
  }

  async function geocode(loc) {
    const key = coordKey(loc);
    if (key in s.coordCache) return s.coordCache[key];
    try {
      const res = await api('GET', '/geocode', null, { plz: loc.plz || '', city: loc.city || '', country: loc.country || 'DE' });
      return res.lat != null ? [parseFloat(res.lat), parseFloat(res.lng)] : null;
    } catch { return null; }
  }

  function renderMapMarkers() {
    if (!s.leafletMap || !s.mapData) return;
    s.mapMarkers.forEach(m => s.leafletMap.removeLayer(m));
    s.mapMarkers = [];
    const showMembers   = document.getElementById('toggle-members')?.checked ?? true;
    const showDonations = document.getElementById('toggle-donations')?.checked ?? true;
    const maxCount = Math.max(...s.mapData.members.map(l => l.count), ...s.mapData.donations.map(l => l.count), 1);
    if (showMembers) {
      for (const loc of s.mapData.members) {
        const c = s.coordCache[coordKey(loc)];
        if (!c) continue;
        const m = L.circleMarker(c, { radius: radius(loc.count, maxCount), color: '#C8001A', fillColor: '#C8001A', fillOpacity: 0.55, weight: 1.5 })
          .bindPopup(`<strong>${escHtml(loc.city || loc.plz)}</strong><br>Mitglieder: <strong>${loc.count}</strong>`);
        m.addTo(s.leafletMap); s.mapMarkers.push(m);
      }
    }
    if (showDonations) {
      for (const loc of s.mapData.donations) {
        const c = s.coordCache[coordKey(loc)];
        if (!c) continue;
        const m = L.circleMarker(c, { radius: radius(loc.count, maxCount), color: '#ff8c00', fillColor: '#ff8c00', fillOpacity: 0.55, weight: 1.5 })
          .bindPopup(`<strong>${escHtml(loc.city || loc.plz)}</strong><br>Spender: <strong>${loc.count}</strong><br>Summe: <strong>${fmtCurrency(loc.total || 0)}</strong>`);
        m.addTo(s.leafletMap); s.mapMarkers.push(m);
      }
    }
  }

  function radius(count, max) { return Math.max(6, Math.round(8 + (count / max) * 22)); }
  function coordKey(loc) { return `${loc.plz || ''}_${loc.city || ''}_${loc.country || 'DE'}`.toLowerCase(); }

  // ── Detail Modal ──────────────────────────────────────────────
  async function openDetail(type) {
    const modal   = document.getElementById('modal-detail');
    const titleEl = document.getElementById('detail-title');
    const loadEl  = document.getElementById('detail-loading');
    const errEl   = document.getElementById('detail-error');
    const content = document.getElementById('detail-content');
    const titles  = { members: 'Mitglieder', donations: 'Spenden', dshf: 'DSHF', orders: 'Bestellungen' };
    titleEl.textContent = titles[type] || type;
    content.innerHTML = ''; errEl.textContent = '';
    loadEl.classList.remove('hidden');
    modal.classList.remove('hidden');
    try {
      const data = await api('GET', '/detail', null, { type, from: s.kpiFrom, to: s.kpiTo });
      if (!data.rows || !data.rows.length) {
        content.innerHTML = '<p class="no-data">Keine Daten im gewählten Zeitraum.</p>';
        return;
      }
      const keys  = Object.keys(data.rows[0]);
      const table = document.createElement('table');
      table.className = 'detail-table';
      const thead = table.createTHead();
      const hr    = thead.insertRow();
      data.columns.forEach(col => { const th = document.createElement('th'); th.textContent = col; hr.appendChild(th); });
      const tbody    = table.createTBody();
      const isOrders = data.type === 'orders';
      data.rows.forEach(row => {
        const tr = tbody.insertRow();
        if (isOrders) { tr.className = 'clickable-row'; tr.onclick = () => App.openOrder(row.identifikation); }
        keys.forEach(key => { const td = tr.insertCell(); td.textContent = row[key] ?? ''; });
      });
      content.appendChild(table);
    } catch (err) {
      errEl.textContent = err.message;
    } finally {
      loadEl.classList.add('hidden');
    }
  }

  function closeDetail() { document.getElementById('modal-detail').classList.add('hidden'); }

  // ── Order Modal ───────────────────────────────────────────────
  async function openOrder(identifikation) {
    const modal   = document.getElementById('modal-order');
    const loadEl  = document.getElementById('order-loading');
    const errEl   = document.getElementById('order-error');
    const content = document.getElementById('order-content');
    modal.classList.remove('hidden'); loadEl.classList.remove('hidden');
    errEl.textContent = ''; content.innerHTML = '';
    try {
      const row = await api('GET', '/order', null, { identifikation });
      const labels = { timestamp: 'Zeitpunkt', anrede: 'Anrede', vorname: 'Vorname', nachname: 'Nachname', email: 'E-Mail', ort: 'Ort', plz: 'PLZ', betrag: 'Betrag', medium: 'Medium', zahlungsmethode: 'Zahlungsmethode', identifikation: 'Identifikation' };
      Object.entries(row).forEach(([key, val]) => {
        if (val === null || val === '') return;
        const dt = document.createElement('dt'); dt.textContent = labels[key] ?? key;
        const dd = document.createElement('dd'); dd.textContent = val;
        content.appendChild(dt); content.appendChild(dd);
      });
    } catch (err) {
      errEl.textContent = err.message;
    } finally {
      loadEl.classList.add('hidden');
    }
  }

  function closeOrder() { document.getElementById('modal-order').classList.add('hidden'); }

  // ── STS-GOB ───────────────────────────────────────────────────
  async function loadStsgob() {
    const search  = document.getElementById('stsgob-search').value.trim();
    const loadEl  = document.getElementById('stsgob-loading');
    const errEl   = document.getElementById('stsgob-error');
    const content = document.getElementById('stsgob-content');
    const countEl = document.getElementById('stsgob-count');
    loadEl.classList.remove('hidden'); content.classList.add('hidden'); errEl.textContent = '';
    try {
      const data  = await api('GET', '/stsgob', null, { q: search, limit: 200 });
      const tbody = document.getElementById('stsgob-tbody');
      tbody.innerHTML = '';
      if (!data.rows.length) {
        const tr = tbody.insertRow(); const td = tr.insertCell(); td.colSpan = 6; td.className = 'no-data'; td.textContent = 'Keine Bestellungen gefunden.';
      } else {
        data.rows.forEach(row => {
          const tr = tbody.insertRow();
          tr.className = 'clickable-row';
          tr.onclick = () => openStsgobDetail(row.identifikation);
          tr.innerHTML = `<td>${escHtml(row.identifikation)}</td><td>${escHtml(row.email??'')}</td><td>${escHtml(row.zeitpunkt??'')}</td><td>${escHtml(String(row.artikel??''))}</td><td>${row.betrag!=null?fmtCurrency(row.betrag):'—'}</td><td><span class="status-badge status-${escHtml(row.export_status)}">${escHtml(row.export_status)}</span></td>`;
        });
      }
      countEl.textContent = `${data.total} Bestellung${data.total!==1?'en':''}${data.search?' für "'+data.search+'"':''}`;
      content.classList.remove('hidden');
    } catch (err) {
      errEl.textContent = err.message;
    } finally {
      loadEl.classList.add('hidden');
    }
  }

  async function openStsgobDetail(identifikation) {
    const modal   = document.getElementById('modal-stsgob');
    const titleEl = document.getElementById('stsgob-detail-title');
    const loadEl  = document.getElementById('stsgob-detail-loading');
    const errEl   = document.getElementById('stsgob-detail-error');
    const content = document.getElementById('stsgob-detail-content');
    modal.classList.remove('hidden'); loadEl.classList.remove('hidden');
    errEl.textContent = ''; content.innerHTML = '';
    titleEl.textContent = identifikation;
    try {
      const rows = await api('GET', '/stsgob', null, { action: 'status', identifikation });
      if (!rows.length) { content.innerHTML = '<p class="no-data">Keine Export-Einträge vorhanden.</p>'; return; }
      const cols  = ['id', 'order_id', 'status', 'http_code', 'external_id', 'error_message', 'created_at', 'updated_at'];
      const table = document.createElement('table');
      table.className = 'detail-table';
      const thead   = document.createElement('thead');
      const headRow = document.createElement('tr');
      cols.forEach(c => { const th = document.createElement('th'); th.textContent = c; headRow.appendChild(th); });
      thead.appendChild(headRow); table.appendChild(thead);
      const tbody = document.createElement('tbody');
      rows.forEach(row => {
        const tr = document.createElement('tr');
        cols.forEach(c => {
          const td = document.createElement('td'); td.textContent = row[c] ?? '';
          if (c === 'http_code') { td.style.fontWeight = '600'; td.style.color = row[c] === 200 ? '#2d7d46' : row[c] > 299 ? '#C8001A' : 'inherit'; }
          tr.appendChild(td);
        });
        tbody.appendChild(tr);
      });
      table.appendChild(tbody); content.appendChild(table);
    } catch (err) {
      errEl.textContent = err.message;
    } finally {
      loadEl.classList.add('hidden');
    }
  }

  function closeStsgobDetail() { document.getElementById('modal-stsgob').classList.add('hidden'); }

  // ── Chart factories ────────────────────────────────────────────
  const TREND_FUTURE_DAYS = 7;

  // Lineare Regression (kleinste Quadrate); ignoriert null/undefined-Werte.
  function linearRegressionParams(values) {
    const points = values.map((v, i) => [i, v]).filter(([, v]) => v !== null && v !== undefined && !isNaN(v));
    if (points.length < 2) return null;
    const xMean = points.reduce((sum, [x]) => sum + x, 0) / points.length;
    const yMean = points.reduce((sum, [, y]) => sum + y, 0) / points.length;
    let num = 0, den = 0;
    for (const [x, y] of points) { num += (x - xMean) * (y - yMean); den += (x - xMean) ** 2; }
    const slope = den === 0 ? 0 : num / den;
    return { slope, intercept: yMean - slope * xMean };
  }

  // Trendwerte über die volle (ggf. in die Zukunft verlängerte) Länge berechnen.
  function linearTrend(values, totalLength = values.length) {
    const params = linearRegressionParams(values);
    if (!params) return Array(totalLength).fill(null);
    return Array.from({ length: totalLength }, (_, i) => params.slope * i + params.intercept);
  }

  function trendNoteText(values, label, isCurrency = false) {
    const params = linearRegressionParams(values);
    if (!params) return '';
    const sign = params.slope >= 0 ? '+' : '';
    const val  = isCurrency ? fmtCurrency(params.slope) : params.slope.toFixed(1);
    return `${label}: ${sign}${val}/Tag`;
  }

  function movingAverage(values, window = 7) {
    return values.map((_, i, arr) => {
      const slice = arr.slice(Math.max(0, i - window + 1), i + 1).filter(v => v !== null && v !== undefined && !isNaN(v));
      return slice.length ? slice.reduce((a, b) => a + b, 0) / slice.length : null;
    });
  }

  function cumulativeSum(values) {
    let sum = 0;
    return values.map(v => { sum += (v || 0); return sum; });
  }

  function alignLength(arr, targetLen) {
    const out = (arr || []).slice(0, targetLen);
    while (out.length < targetLen) out.push(null);
    return out;
  }

  function futureDates(lastIso, days) {
    const out = [];
    const d = new Date(lastIso);
    for (let i = 0; i < days; i++) { d.setDate(d.getDate() + 1); out.push(d.toISOString().split('T')[0]); }
    return out;
  }

  function shiftYears(iso, years) {
    const d = new Date(iso);
    d.setFullYear(d.getFullYear() + years);
    return d.toISOString().split('T')[0];
  }

  function fmtChartLabel(iso) { const [, m, dd] = iso.split('-'); return `${dd}.${m}.`; }

  function buildNlAnnotations(sends, allIso) {
    const out = {};
    sends.forEach((nl, idx) => {
      const xIndex = allIso.indexOf(String(nl.sent_at).substring(0, 10));
      if (xIndex === -1) return;
      out[`nl${idx}`] = {
        type: 'line', xMin: xIndex, xMax: xIndex,
        borderColor: 'rgba(45,125,70,0.75)', borderWidth: 2, borderDash: [4, 3],
        label: { display: true, content: 'NL', position: 'start', color: '#2d7d46', font: { size: 9, weight: 'bold' } },
      };
    });
    return out;
  }

  function renderChartSection(canvasId, data, prevData, newsletterSends, key, barColor, lineColor) {
    const canvas = safeCanvas(canvasId); if (!canvas) return;

    const cumulative = document.getElementById('chart-opt-cumulative')?.checked ?? false;
    const showMa      = document.getElementById('chart-opt-ma')?.checked ?? false;
    const showYoy     = !!prevData;
    const showNl      = (document.getElementById('chart-opt-nl')?.checked ?? false) && newsletterSends.length > 0;

    const isoLabels = data.labels;
    const futureIso = futureDates(isoLabels[isoLabels.length - 1], TREND_FUTURE_DAYS);
    const allIso    = isoLabels.concat(futureIso);
    const labels    = allIso.map(fmtChartLabel);
    const pad       = Array(futureIso.length).fill(null);

    let counts = data[key].counts.slice();
    let totals = data[key].totals.slice();
    if (cumulative) { counts = cumulativeSum(counts); totals = cumulativeSum(totals); }

    const datasets = [
      { label: 'Anzahl',  data: counts.concat(pad), backgroundColor: barColor, borderRadius: 4, yAxisID: 'yCount', order: 2 },
      { label: 'Summe €', data: totals.concat(pad), type: 'line', borderColor: lineColor, backgroundColor: 'transparent', borderWidth: 2, pointRadius: 3, fill: false, yAxisID: 'yTotal', order: 1 },
      { label: 'Trend Anzahl',  data: linearTrend(counts, allIso.length), type: 'line', borderColor: 'rgba(60,60,60,0.65)', borderDash: [6, 4], borderWidth: 1.5, pointRadius: 0, fill: false, yAxisID: 'yCount', order: 3 },
      { label: 'Trend Summe €', data: linearTrend(totals, allIso.length), type: 'line', borderColor: 'rgba(60,60,60,0.35)', borderDash: [6, 4], borderWidth: 1.5, pointRadius: 0, fill: false, yAxisID: 'yTotal', order: 3, hidden: true },
    ];
    if (showMa)  datasets.push({ label: 'Ø 7 Tage (Anzahl)', data: movingAverage(counts, 7).concat(pad), type: 'line', borderColor: 'rgba(30,100,200,0.7)', borderWidth: 2, pointRadius: 0, fill: false, yAxisID: 'yCount', order: 2.5 });
    if (showYoy) datasets.push({ label: 'Vorjahr (Anzahl)', data: alignLength(prevData[key].counts, isoLabels.length).concat(pad), type: 'line', borderColor: 'rgba(120,120,120,0.7)', borderDash: [2, 2], borderWidth: 1.5, pointRadius: 0, fill: false, yAxisID: 'yCount', order: 4 });

    const chart = new Chart(canvas, { type: 'bar', data: { labels, datasets }, options: {
      responsive: true, interaction: { mode: 'index', intersect: false },
      plugins: {
        legend: { display: true, position: 'top' },
        annotation: { annotations: showNl ? buildNlAnnotations(newsletterSends, allIso) : {} },
        zoom: { pan: { enabled: true, mode: 'x' }, zoom: { wheel: { enabled: true }, pinch: { enabled: true }, mode: 'x' } },
      },
      scales: {
        x: { ticks: { maxRotation: 45, font: { size: 10 } } },
        yCount: { type: 'linear', position: 'left',  beginAtZero: true, title: { display: true, text: 'Anzahl' }, ticks: { precision: 0 } },
        yTotal: { type: 'linear', position: 'right', beginAtZero: true, title: { display: true, text: '€' }, grid: { drawOnChartArea: false } },
      },
    }});
    s.charts.push(chart);

    const noteEl = document.getElementById(`${canvasId}-trend`);
    if (noteEl) noteEl.textContent = [trendNoteText(counts, 'Trend Anzahl'), trendNoteText(totals, 'Trend Summe', true)].filter(Boolean).join('  ·  ');
  }

  function renderOrdersChart(data, prevData) {
    const canvasId = 'chart-orders';
    const canvas   = safeCanvas(canvasId); if (!canvas) return;

    const cumulative = document.getElementById('chart-opt-cumulative')?.checked ?? false;
    const showMa      = document.getElementById('chart-opt-ma')?.checked ?? false;
    const showYoy     = !!prevData;

    const isoLabels = data.labels;
    const futureIso = futureDates(isoLabels[isoLabels.length - 1], TREND_FUTURE_DAYS);
    const allIso    = isoLabels.concat(futureIso);
    const labels    = allIso.map(fmtChartLabel);
    const pad       = Array(futureIso.length).fill(null);

    let counts = data.orders.counts.slice();
    if (cumulative) counts = cumulativeSum(counts);

    const datasets = [
      { label: 'Anzahl', data: counts.concat(pad), backgroundColor: 'rgba(30,100,200,0.75)', borderRadius: 4, order: 2 },
      { label: 'Trend',  data: linearTrend(counts, allIso.length), type: 'line', borderColor: 'rgba(60,60,60,0.65)', borderDash: [6, 4], borderWidth: 1.5, pointRadius: 0, fill: false, order: 3 },
    ];
    if (showMa)  datasets.push({ label: 'Ø 7 Tage', data: movingAverage(counts, 7).concat(pad), type: 'line', borderColor: 'rgba(30,100,200,0.4)', borderWidth: 2, pointRadius: 0, fill: false, order: 2.5 });
    if (showYoy) datasets.push({ label: 'Vorjahr', data: alignLength(prevData.orders.counts, isoLabels.length).concat(pad), type: 'line', borderColor: 'rgba(120,120,120,0.7)', borderDash: [2, 2], borderWidth: 1.5, pointRadius: 0, fill: false, order: 4 });

    const chart = new Chart(canvas, { type: 'bar', data: { labels, datasets }, options: {
      responsive: true,
      plugins: { legend: { display: true }, zoom: { pan: { enabled: true, mode: 'x' }, zoom: { wheel: { enabled: true }, pinch: { enabled: true }, mode: 'x' } } },
      scales: { x: { ticks: { maxRotation: 45, font: { size: 10 } } }, y: { beginAtZero: true, ticks: { precision: 0 } } },
    }});
    s.charts.push(chart);

    const noteEl = document.getElementById(`${canvasId}-trend`);
    if (noteEl) noteEl.textContent = trendNoteText(counts, 'Trend Anzahl');
  }

  // ── Chart-Export ───────────────────────────────────────────────
  function exportChartPng(canvasId) {
    const chart = Chart.getChart(canvasId);
    if (!chart) return;
    const link = document.createElement('a');
    link.href = chart.toBase64Image();
    link.download = `${canvasId}.png`;
    link.click();
  }

  function exportChartCsv(canvasId) {
    const chart = Chart.getChart(canvasId);
    if (!chart) return;
    const rows = [['Datum', ...chart.data.datasets.map(ds => ds.label)]];
    chart.data.labels.forEach((label, i) => {
      rows.push([label, ...chart.data.datasets.map(ds => ds.data[i] ?? '')]);
    });
    const csv = rows.map(r => r.map(v => `"${String(v).replace(/"/g, '""')}"`).join(';')).join('\n');
    downloadBlob(csv, `${canvasId}.csv`, 'text/csv;charset=utf-8;');
  }

  function downloadBlob(content, filename, mime) {
    const blob = new Blob([content], { type: mime });
    const url  = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url; link.download = filename; link.click();
    URL.revokeObjectURL(url);
  }

  function barOptions(showLegend) {
    return { responsive: true, plugins: { legend: { display: showLegend } }, scales: { x: { ticks: { maxRotation: 0, font: { size: 11 } } }, y: { beginAtZero: true, ticks: { precision: 0 } } } };
  }

  function buildWeekdayChart(id, data, color) {
    const canvas = safeCanvas(id); if (!canvas) return;
    const full = hexOrRgba(color, 0.85), dim = hexOrRgba(color, 0.35);
    s.analysisCharts.push(new Chart(canvas, { type: 'bar', data: { labels: data.map(d => d.label), datasets: [{ label: 'Anzahl', data: data.map(d => d.count), backgroundColor: data.map((_, i) => i >= 5 ? dim : full), borderRadius: 4 }] }, options: barOptions(false) }));
  }

  function buildMonthChart(id, data, color) {
    const canvas = safeCanvas(id); if (!canvas) return;
    s.analysisCharts.push(new Chart(canvas, { type: 'bar', data: { labels: data.map(d => d.label), datasets: [{ label: 'Anzahl', data: data.map(d => d.count), backgroundColor: hexOrRgba(color, 0.8), borderRadius: 4 }] }, options: barOptions(false) }));
  }

  function buildDualWeekdayChart(id, data, barColor, lineColor) {
    const canvas = safeCanvas(id); if (!canvas) return;
    s.analysisCharts.push(new Chart(canvas, { type: 'bar', data: { labels: data.map(d => d.label), datasets: [
      { label: 'Anzahl',  data: data.map(d => d.count), backgroundColor: barColor, borderRadius: 4, yAxisID: 'yCount', order: 2 },
      { label: 'Summe €', data: data.map(d => d.total), type: 'line', borderColor: lineColor, backgroundColor: 'transparent', borderWidth: 2, pointRadius: 3, fill: false, yAxisID: 'yTotal', order: 1 },
    ]}, options: { responsive: true, plugins: { legend: { display: true, position: 'top' } }, scales: { x: { ticks: { maxRotation: 0, font: { size: 11 } } }, yCount: { type: 'linear', position: 'left', beginAtZero: true, title: { display: true, text: 'Anzahl' }, ticks: { precision: 0 } }, yTotal: { type: 'linear', position: 'right', beginAtZero: true, title: { display: true, text: '€' }, grid: { drawOnChartArea: false } } } } }));
  }

  function buildDualMonthChart(id, data, barColor, lineColor) { buildDualWeekdayChart(id, data, barColor, lineColor); }

  function buildHourChart(id, data, color) {
    const canvas = safeCanvas(id); if (!canvas) return;
    s.analysisCharts.push(new Chart(canvas, { type: 'bar', data: { labels: data.map(d => d.label), datasets: [{ label: 'Bestellungen', data: data.map(d => d.count), backgroundColor: hexOrRgba(color, 0.75), borderRadius: 3 }] }, options: { responsive: true, plugins: { legend: { display: false } }, scales: { x: { ticks: { maxRotation: 45, font: { size: 9 } } }, y: { beginAtZero: true, ticks: { precision: 0 } } } } }));
  }

  function destroyCharts()         { s.charts.forEach(c => c.destroy()); s.charts = []; }
  function destroyAnalysisCharts() { s.analysisCharts.forEach(c => c.destroy()); s.analysisCharts = []; }
  function safeCanvas(id) { const e = Chart.getChart(id); if (e) e.destroy(); return document.getElementById(id); }

  // ── Helpers ───────────────────────────────────────────────────
  function today()         { return new Date().toISOString().split('T')[0]; }
  function daysAgo(n)      { const d = new Date(); d.setDate(d.getDate() - n); return d.toISOString().split('T')[0]; }
  function fmtCurrency(v)  { return new Intl.NumberFormat('de-DE', { style: 'currency', currency: 'EUR' }).format(v); }
  function fmtDateDe(iso)  { const [y, m, d] = String(iso).split('-'); return (y && m && d) ? `${d}.${m}.${y}` : iso; }
  function renderMd(text)  { return text.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>'); }
  function escHtml(str)    { return String(str??'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }
  function hexOrRgba(color, alpha) {
    if (color.startsWith('rgba') || color.startsWith('rgb')) return color;
    const r = parseInt(color.slice(1,3), 16), g = parseInt(color.slice(3,5), 16), b = parseInt(color.slice(5,7), 16);
    return `rgba(${r},${g},${b},${alpha})`;
  }
  function setBtn(btn, loading, label) { btn.disabled = loading; btn.textContent = label; }

  document.addEventListener('DOMContentLoaded', () => initDashboard());

  return { openDetail, openMap, closeMap, closeDetail, openOrder, closeOrder, refreshMapMarkers: renderMapMarkers, deleteNewsletter, loadStsgob, openStsgobDetail, closeStsgobDetail, closeKpiMail, sendKpiMail };
})();
JS);
