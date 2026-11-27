<?php
/**
 * Shared layout — alle Module
 * layoutStart(title, activeNav, module)  module: 'mitglieder' | 'sprechstunde'
 */

function layoutStart(string $title, string $activeNav = '', string $module = 'mitglieder'): void {
    $flashMessages = getFlash();
    csrfToken();
    ?>
    <!DOCTYPE html>
    <html lang="<?= e($_SESSION['lang'] ?? 'de') ?>">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title><?= e($title) ?> — Admin-Backend</title>
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:ital,wght@0,300;0,400;0,500;0,600;0,700;1,400&display=swap" rel="stylesheet">
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
        <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
        <style>
            :root {
                --bs-body-bg: #f5f6fa;
                --sidebar-bg: #f8f9fb;
                --sidebar-width: 250px;
                --dhs-red: #C8001A;
                --dhs-gray-light: #f5f6fa;
                --dhs-gray: #e9ecef;
                --dhs-gray-dark: #adb5bd;
                --dhs-font: 'Plus Jakarta Sans', 'Segoe UI', system-ui, -apple-system, sans-serif;
            }
            body {
                background: var(--bs-body-bg);
                font-family: var(--dhs-font);
                color: #222;
                -webkit-font-smoothing: antialiased;
            }
            .sidebar {
                width: var(--sidebar-width);
                height: 100vh;
                background: var(--sidebar-bg);
                border-right: 1px solid var(--dhs-gray);
                position: fixed;
                top: 0; left: 0; z-index: 100;
                overflow-x: hidden;
                overflow-y: auto;
                box-shadow: 2px 0 8px rgba(0,0,0,0.03);
                scrollbar-width: thin;
                scrollbar-color: #c4c8cc var(--sidebar-bg);
            }
            .sidebar::-webkit-scrollbar { width: 6px; }
            .sidebar::-webkit-scrollbar-track { background: var(--sidebar-bg); }
            .sidebar::-webkit-scrollbar-thumb { background: #c4c8cc; border-radius: 6px; }
            .sidebar::-webkit-scrollbar-thumb:hover { background: #9aa0a8; }
            .sidebar .brand {
                position: sticky;
                top: 0;
                z-index: 1;
                background: var(--sidebar-bg);
            }
            .sidebar > nav {
                overflow: visible;
                padding-bottom: 2rem;
            }
            .sidebar .brand {
                padding: 1.25rem 1.5rem;
                border-bottom: 1px solid var(--dhs-gray);
                font-weight: 700;
                font-size: 1.1rem;
                color: var(--dhs-red);
                font-family: var(--dhs-font);
            }
            .sidebar .nav-link {
                padding: 0.65rem 1.5rem;
                color: #444;
                font-size: 0.9rem;
                border-left: 3px solid transparent;
                transition: all 0.15s;
                display: flex;
                align-items: center;
                font-family: var(--dhs-font);
            }
            .sidebar .nav-link:hover {
                background: var(--dhs-gray);
                color: var(--dhs-red);
            }
            .sidebar .nav-link.active {
                background: #e3e4e8;
                color: var(--dhs-red);
                border-left-color: var(--dhs-red);
                font-weight: 700;
            }
            .sidebar .nav-link i { width: 22px; text-align: center; margin-right: 8px; flex-shrink: 0; }
            .sidebar .nav-link.disabled { opacity: 0.45; pointer-events: none; }
            .nav-section-label { font-size: 0.7rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em; color: #c8001a; font-family: var(--dhs-font); }
            .main-content {
                margin-left: var(--sidebar-width);
                padding: 1.5rem 2rem;
                background: var(--bs-body-bg);
            }
            .top-bar { display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.5rem; padding-bottom: 1rem; border-bottom: 1px solid #e9ecef; }
            .card {
                border: 1px solid var(--dhs-gray);
                box-shadow: 0 1px 4px rgba(0,0,0,0.04);
                border-radius: 10px;
                background: #fff;
            }
            .card-header {
                background: #f8f9fb;
                border-bottom: 1px solid var(--dhs-gray);
                font-weight: 600;
                color: var(--dhs-red);
                font-family: var(--dhs-font);
            }
            .search-highlight {
                background: #e9ecef;
                padding: 1px 3px;
                border-radius: 3px;
            }
            .form-section {
                background: #fff;
                border: 1px solid var(--dhs-gray);
                border-radius: 10px;
                padding: 1.5rem;
                margin-bottom: 1.5rem;
            }
            .form-section h6 {
                color: var(--dhs-red);
                font-weight: 700;
                margin-bottom: 1rem;
                padding-bottom: 0.5rem;
                border-bottom: 2px solid var(--dhs-gray);
                font-family: var(--dhs-font);
            }
            .duplicate-warning {
                background: #f8f9fa;
                border: 1px solid #dee2e6;
                border-radius: 10px;
                padding: 1rem 1.5rem;
            }
            .btn-action { padding: 0.3rem 0.6rem; font-size: 0.82rem; }
            .module-tile {
                border-radius: 16px;
                border: 1px solid var(--dhs-gray);
                background: #fff;
                padding: 2.5rem 2rem;
                text-align: center;
                text-decoration: none;
                color: inherit;
                display: block;
                transition: transform 0.18s, box-shadow 0.18s;
                box-shadow: 0 2px 8px rgba(0,0,0,0.05);
            }
            .module-tile:hover {
                transform: translateY(-4px);
                box-shadow: 0 8px 24px rgba(0,0,0,0.10);
                color: var(--dhs-red);
                text-decoration: none;
            }
            .module-tile.disabled { opacity: 0.55; cursor: not-allowed; pointer-events: none; }
            .module-tile .tile-icon {
                width: 80px;
                height: 80px;
                border-radius: 20px;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                font-size: 2.2rem;
                margin-bottom: 1.25rem;
                background: #e9ecef;
                color: var(--dhs-red);
            }
            .module-tile .tile-title {
                font-size: 1.2rem;
                font-weight: 700;
                margin-bottom: 0.4rem;
                font-family: var(--dhs-font);
                color: var(--dhs-red);
            }
            .module-tile .tile-desc {
                font-size: 0.875rem;
                color: #444;
            }
            @media (max-width: 768px) { .sidebar { display: none; } .main-content { margin-left: 0; } }

            /* ── Sidebar collapse ── */
            .sidebar       { transition: transform .22s ease; }
            .main-content  { transition: margin-left .22s ease; }
            body.nav-off .sidebar      { transform: translateX(calc(-1 * var(--sidebar-width))); }
            body.nav-off .main-content { margin-left: 0; }
            #navToggleBtn {
                position: fixed;
                top: .55rem;
                left: calc(var(--sidebar-width) + .4rem);
                z-index: 200;
                transition: left .22s ease;
                padding: .28rem .45rem;
                line-height: 1;
                border-radius: 6px;
                background: #fff;
            }
            body.nav-off #navToggleBtn { left: .4rem; }
        </style>
    </head>
    <body<?= !empty($_SESSION['show_all_attributes']) ? ' class="show-adv-attr"' : '' ?>>

    <!-- Sidebar toggle -->
    <button id="navToggleBtn" class="btn btn-sm btn-outline-secondary d-none d-md-block" title="Navigation ein-/ausblenden">
        <i class="bi bi-layout-sidebar"></i>
    </button>

    <!-- Sidebar -->
    <div class="sidebar d-none d-md-block">
        <div class="brand"><i class="bi bi-shield-lock me-2"></i>Admin-Backend</div>
        <nav class="nav flex-column mt-3">

            <a class="nav-link <?= $activeNav === 'home' ? 'active' : '' ?>" href="index.php?action=home">
                <i class="bi bi-grid-1x2-fill"></i><?= t('nav.start') ?>
                <i class="bi bi-question-circle help-icon ms-1" title="<?= e(t('help.nav.start')) ?>"></i>
            </a>
            <hr class="mx-3 my-2">

            <!-- ── Mitglieder ── -->
            <?php if (hasModule('mitglieder')): ?>
            <div class="nav-section-label px-3 mb-1"><?= t('nav.section.members') ?></div>
            <?php if ($module === 'mitglieder'): ?>
                <a class="nav-link <?= $activeNav === 'dashboard' ? 'active' : '' ?>" href="index.php?action=dashboard">
                    <i class="bi bi-speedometer2"></i><?= t('nav.dashboard') ?>
                    <i class="bi bi-question-circle help-icon ms-1" title="<?= e(t('help.nav.dashboard')) ?>"></i>
                </a>
                <a class="nav-link <?= $activeNav === 'list' ? 'active' : '' ?>" href="index.php?action=list">
                    <i class="bi bi-people"></i><?= t('nav.member_list') ?>
                    <i class="bi bi-question-circle help-icon ms-1" title="<?= e(t('help.nav.list')) ?>"></i>
                </a>
                <a class="nav-link <?= $activeNav === 'search' ? 'active' : '' ?>" href="#" onclick="document.getElementById('globalSearch').focus();return false;">
                    <i class="bi bi-search"></i><?= t('nav.search') ?>
                    <i class="bi bi-question-circle help-icon ms-1" title="<?= e(t('help.nav.search')) ?>"></i>
                </a>
                <a class="nav-link <?= $activeNav === 'create' ? 'active' : '' ?>" href="index.php?action=create">
                    <i class="bi bi-person-plus"></i><?= t('nav.new_member') ?>
                    <i class="bi bi-question-circle help-icon ms-1" title="<?= e(t('help.nav.create')) ?>"></i>
                </a>
                <a class="nav-link <?= $activeNav === 'export' ? 'active' : '' ?>" href="index.php?action=export">
                    <i class="bi bi-download"></i><?= t('nav.csv_export') ?>
                    <i class="bi bi-question-circle help-icon ms-1" title="<?= e(t('help.nav.export')) ?>"></i>
                </a>
                <a class="nav-link <?= $module === 'history' ? 'active' : '' ?>" href="history.php">
                    <i class="bi bi-clock-history"></i><?= t('nav.member_history') ?>
                </a>
                <a class="nav-link <?= $activeNav === 'frb_no_user' ? 'active' : '' ?>" href="frb_no_user.php">
                    <i class="bi bi-exclamation-circle-fill"></i><?= t('nav.frb_rework') ?>
                </a>
                <?php if (isAdmin()): ?>
                <a class="nav-link <?= $activeNav === 'mitglieder_uebersicht' ? 'active' : '' ?>" href="mitglieder_uebersicht.php">
                    <i class="bi bi-bar-chart-steps"></i>Mitglieder-Übersicht
                </a>
                <a class="nav-link <?= $activeNav === 'klinikmitglieder' ? 'active' : '' ?>" href="klinikmitglieder.php">
                    <i class="bi bi-hospital"></i>Klinikmitgliedschaften
                </a>
                <?php endif; ?>
            <?php else: ?>
                <a class="nav-link" href="index.php?action=dashboard">
                    <i class="bi bi-arrow-right-circle"></i><?= t('nav.member_mgmt') ?>
                    <i class="bi bi-question-circle help-icon ms-1" title="<?= e(t('help.nav.member_mgmt')) ?>"></i>
                </a>
                <a class="nav-link <?= $module === 'history' ? 'active' : '' ?>" href="history.php">
                    <i class="bi bi-clock-history"></i><?= t('nav.member_history') ?>
                </a>
            <?php endif; ?>
            <hr class="mx-3 my-2">
            <?php endif; ?>

            <!-- ── Doubletten ── -->
            <?php if (hasModule('doubletten')): ?>
            <div class="nav-section-label px-3 mb-1">Doubletten</div>
            <?php if ($module === 'doubletten'): ?>
                <a class="nav-link <?= $activeNav === 'doublettenbereinigung' ? 'active' : '' ?>" href="doublettenbereinigung.php">
                    <i class="bi bi-copy"></i>Doublettenbereinigung
                </a>
                <a class="nav-link <?= $activeNav === 'doubletten_sicht2' ? 'active' : '' ?>" href="doubletten_sicht2.php">
                    <i class="bi bi-table"></i>Sicht 2
                </a>
                <a class="nav-link <?= $activeNav === 'doubletten_selfservice' ? 'active' : '' ?>" href="doubletten_selfservice.php">
                    <i class="bi bi-layout-three-columns"></i>Self-Service
                </a>
            <?php else: ?>
                <a class="nav-link" href="doublettenbereinigung.php">
                    <i class="bi bi-arrow-right-circle"></i>Doubletten
                </a>
            <?php endif; ?>
            <hr class="mx-3 my-2">
            <?php endif; ?>

            <!-- ── KIS ── -->
            <?php if (hasModule('kis')): ?>
            <div class="nav-section-label px-3 mb-1"><?= t('nav.section.kis') ?></div>
            <a class="nav-link <?= $module === 'kis' ? 'active' : '' ?>" href="kis.php">
                <i class="bi bi-database-fill"></i><?= t('nav.member_list') ?>
            </a>
            <hr class="mx-3 my-2">
            <?php endif; ?>

            <!-- ── Bestellungen ── -->
            <?php if (hasModule('bestellungen')): ?>
            <div class="nav-section-label px-3 mb-1"><?= t('nav.section.orders') ?></div>
            <?php if ($module === 'bestellungen'): ?>
                <a class="nav-link <?= $activeNav === 'bestellungen' ? 'active' : '' ?>" href="bestellungen.php">
                    <i class="bi bi-cart-fill"></i>Bestellungen
                </a>
                <a class="nav-link <?= $activeNav === 'bestellungen_deepdive' ? 'active' : '' ?>" href="bestellungen_deepdive.php">
                    <i class="bi bi-layers-half"></i>Deep-Dive
                </a>
            <?php else: ?>
                <a class="nav-link" href="bestellungen.php">
                    <i class="bi bi-arrow-right-circle"></i><?= t('nav.section.orders') ?>
                </a>
            <?php endif; ?>
            <hr class="mx-3 my-2">
            <?php endif; ?>

            <!-- ── Beauftragte ── -->
            <?php if (isAdmin() || hasModule('beauftragte')): ?>
            <div class="nav-section-label px-3 mb-1">Beauftragte</div>
            <a class="nav-link <?= $module === 'beauftragte' ? 'active' : '' ?>" href="beauftragte.php">
                <i class="bi bi-person-badge"></i>Beauftragte
            </a>
            <hr class="mx-3 my-2">
            <?php endif; ?>

            <!-- ── Aktionspartner ── -->
            <?php if (isAdmin() || hasModule('aktionspartner')): ?>
            <div class="nav-section-label px-3 mb-1">Aktionspartner</div>
            <a class="nav-link <?= $module === 'aktionspartner' ? 'active' : '' ?>" href="aktionspartner.php">
                <i class="bi bi-people-fill"></i>Aktionspartner
            </a>
            <a class="nav-link <?= $module === 'materialanforderungen' ? 'active' : '' ?>" href="materialanforderungen.php">
                <i class="bi bi-box-seam"></i>Materialanforderungen
            </a>
            <hr class="mx-3 my-2">
            <?php endif; ?>

            <!-- ── Sprechstunde ── -->
            <?php if (hasModule('sprechstunde')): ?>
            <div class="nav-section-label px-3 mb-1"><?= t('nav.section.consultation') ?></div>
            <?php if ($module === 'sprechstunde'): ?>
                <?php $ssTab = $_GET['tab'] ?? ''; ?>
                <a class="nav-link <?= ($activeNav === 'ss_list' && $ssTab === '') ? 'active' : '' ?>" href="sprechstunde.php">
                    <i class="bi bi-list-ul"></i><?= t('nav.all_requests') ?>
                    <i class="bi bi-question-circle help-icon ms-1" title="<?= e(t('help.ss.all')) ?>"></i>
                </a>
                <a class="nav-link <?= ($activeNav === 'ss_list' && $ssTab === 'new') ? 'active' : '' ?>" href="sprechstunde.php?tab=new">
                    <i class="bi bi-inbox"></i><?= t('nav.new_requests') ?>
                    <i class="bi bi-question-circle help-icon ms-1" title="<?= e(t('help.ss.new')) ?>"></i>
                </a>
                <a class="nav-link <?= ($activeNav === 'ss_list' && $ssTab === 'in_progress') ? 'active' : '' ?>" href="sprechstunde.php?tab=in_progress">
                    <i class="bi bi-hourglass-split"></i><?= t('nav.in_progress') ?>
                    <i class="bi bi-question-circle help-icon ms-1" title="<?= e(t('help.ss.in_progress')) ?>"></i>
                </a>
                <a class="nav-link <?= ($activeNav === 'ss_list' && $ssTab === 'answered') ? 'active' : '' ?>" href="sprechstunde.php?tab=answered">
                    <i class="bi bi-envelope-check"></i><?= t('nav.answered') ?>
                    <i class="bi bi-question-circle help-icon ms-1" title="<?= e(t('help.ss.answered')) ?>"></i>
                </a>
                <a class="nav-link <?= ($activeNav === 'ss_list' && $ssTab === 'completed') ? 'active' : '' ?>" href="sprechstunde.php?tab=completed">
                    <i class="bi bi-check-circle"></i><?= t('nav.completed') ?>
                    <i class="bi bi-question-circle help-icon ms-1" title="<?= e(t('help.ss.completed')) ?>"></i>
                </a>
            <?php else: ?>
                <a class="nav-link" href="sprechstunde.php">
                    <i class="bi bi-arrow-right-circle"></i><?= t('nav.consultation') ?>
                    <i class="bi bi-question-circle help-icon ms-1" title="<?= e(t('help.nav.consultation')) ?>"></i>
                </a>
            <?php endif; ?>
            <hr class="mx-3 my-2">
            <?php endif; ?>

            <!-- ── Reporting ── -->
            <?php if (hasModule('reporting')): ?>
            <div class="nav-section-label px-3 mb-1"><?= t('nav.section.reporting') ?></div>
            <a class="nav-link <?= $module === 'reporting' ? 'active' : '' ?>" href="reporting.php">
                <i class="bi bi-bar-chart-line"></i><?= t('nav.reporting') ?>
            </a>
            <hr class="mx-3 my-2">
            <?php endif; ?>

            <!-- ── Newsletter ── -->
            <?php if (hasModule('newsletter')): ?>
            <div class="nav-section-label px-3 mb-1"><?= t('nav.section.newsletter') ?></div>
            <a class="nav-link <?= $module === 'newsletter' ? 'active' : '' ?>" href="newsletter.php">
                <i class="bi bi-envelope-open-fill"></i><?= t('nav.newsletter_analysis') ?>
            </a>
            <a class="nav-link <?= $activeNav === 'newsletter_abmeldung' ? 'active' : '' ?>" href="newsletter_abmeldung.php">
                <i class="bi bi-person-dash-fill"></i>Manuell abmelden
            </a>
            <hr class="mx-3 my-2">
            <?php endif; ?>

            <!-- ── ePaper ── -->
            <?php if (hasModule('epaper')): ?>
            <div class="nav-section-label px-3 mb-1"><?= t('nav.section.epaper') ?></div>
            <a class="nav-link <?= $module === 'epaper' ? 'active' : '' ?>" href="epaper.php">
                <i class="bi bi-file-earmark-richtext-fill"></i><?= t('nav.epaper_mgmt') ?>
            </a>
            <hr class="mx-3 my-2">
            <?php endif; ?>

            <!-- ── FundraisingBox ── -->
            <?php if (hasModule('fundraisingbox')): ?>
            <div class="nav-section-label px-3 mb-1"><?= t('nav.section.frb') ?></div>
            <a class="nav-link <?= $module === 'fundraisingbox' ? 'active' : '' ?>" href="fundraisingbox.php">
                <i class="bi bi-cash-coin"></i><?= t('nav.frb') ?>
            </a>
            <a class="nav-link <?= $activeNav === 'frb_monitor' ? 'active' : '' ?>" href="frb_monitor.php">
                <i class="bi bi-activity"></i><?= t('nav.frb_monitor') ?>
            </a>
            <hr class="mx-3 my-2">
            <?php endif; ?>

            <!-- ── Sync-Report ── -->
            <?php if (hasModule('sync_report')): ?>
            <div class="nav-section-label px-3 mb-1"><?= t('nav.section.sync') ?></div>
            <a class="nav-link <?= $activeNav === 'sync_report' ? 'active' : '' ?>" href="sync_report.php">
                <i class="bi bi-arrow-repeat"></i><?= t('nav.sync_report') ?>
            </a>
            <hr class="mx-3 my-2">
            <?php endif; ?>

            <!-- ── System (nur Admin) ── -->
            <?php if (isAdmin() || hasModule('mailer')): ?>
            <div class="nav-section-label px-3 mb-1"><?= t('nav.section.system') ?></div>
            <?php endif; ?>
            <?php if (hasModule('mailer')): ?>
            <a class="nav-link <?= $activeNav === 'mailer_monitor' ? 'active' : '' ?>" href="mailer_monitor.php">
                <i class="bi bi-envelope-fill"></i><?= t('nav.mailer') ?>
            </a>
            <?php endif; ?>
            <?php if (isAdmin()): ?>
            <a class="nav-link <?= $module === 'users' ? 'active' : '' ?>" href="users.php">
                <i class="bi bi-shield-person"></i><?= t('nav.user_mgmt') ?>
            </a>
            <a class="nav-link <?= $module === 'cron' ? 'active' : '' ?>" href="cron.php">
                <i class="bi bi-clock-history"></i><?= t('nav.cron') ?>
            </a>
            <a class="nav-link <?= $module === 'logbook' ? 'active' : '' ?>" href="logbook.php">
                <i class="bi bi-journal-text"></i><?= t('nav.logbook') ?>
            </a>
            <a class="nav-link <?= $activeNav === 'tests' ? 'active' : '' ?>" href="tests.php">
                <i class="bi bi-check2-square"></i><?= t('nav.tests') ?>
            </a>
            <a class="nav-link <?= $module === 'dbcheck' ? 'active' : '' ?>" href="dbcheck.php">
                <i class="bi bi-database-check"></i>DB-Check
            </a>
            <hr class="mx-3 my-2">
            <?php endif; ?>

            <?php if (isLoggedIn()): ?>
            <a class="nav-link <?= $module === 'logs' ? 'active' : '' ?>" href="logs.php">
                <i class="bi bi-terminal-fill"></i><?= t('nav.logs') ?>
            </a>
            <?php endif; ?>
            <?php if (isAdmin()): ?>
            <a class="nav-link <?= $module === 'log_analyse' ? 'active' : '' ?>" href="log_analyse.php">
                <i class="bi bi-cpu-fill"></i>Log-Analyse
            </a>
            <?php endif; ?>

            <a class="nav-link <?= $module === 'help' ? 'active' : '' ?>" href="help.php">
                <i class="bi bi-question-circle"></i><?= t('nav.help') ?>
            </a>
            <hr class="mx-3 my-2">

            <!-- ── Einstellungen ── -->
            <div class="nav-section-label px-3 mb-1">Einstellungen</div>
            <div class="px-3 pb-2">
                <div class="form-check form-switch mb-0">
                    <input class="form-check-input" type="checkbox" role="switch"
                           id="setting-show-all-attrs"
                           <?= !empty($_SESSION['show_all_attributes']) ? 'checked' : '' ?>
                           onchange="applyShowAllAttrs(this.checked)">
                    <label class="form-check-label small" for="setting-show-all-attrs">
                        Alle Attribute zeigen
                    </label>
                </div>
                <div class="text-muted" style="font-size:.7rem;margin-top:.2rem;line-height:1.4;">
                    Blendet technische Felder (UID, Benutzername, User-ID, Rolle, Quelle) auf der Bearbeitungsseite ein. Für den normalen Bearbeitungsfall nicht nötig.
                </div>
            </div>

            <hr class="mx-3 my-2">
            <a class="nav-link text-danger" href="index.php?action=logout">
                <i class="bi bi-box-arrow-left"></i><?= t('nav.logout') ?>
                <i class="bi bi-question-circle help-icon ms-1" title="<?= e(t('help.nav.logout')) ?>"></i>
            </a>
        </nav>
    </div>

    <!-- Hauptbereich -->
    <div class="main-content">
        <div class="top-bar">
            <div>
                <h4 class="mb-0"><?= e($title) ?></h4>
            </div>
            <div class="d-flex align-items-center gap-3">
                <?php if ($module === 'mitglieder'): ?>
                <form action="index.php" method="GET" class="d-flex" style="min-width:320px;">
                    <input type="hidden" name="action" value="search">
                    <div class="input-group">
                        <input type="text" name="q" id="globalSearch" class="form-control form-control-sm"
                               placeholder="<?= e(t('search.placeholder')) ?>" value="<?= e($_GET['q'] ?? '') ?>"
                               autocomplete="off">
                        <i class="bi bi-question-circle help-icon ms-1 align-self-center" title="<?= e(t('help.search.input')) ?>"></i>
                        <select name="field" class="form-select form-select-sm" style="max-width:130px;">
                            <option value="all"><?= t('search.all_fields') ?></option>
                            <option value="id"><?= t('search.field.id') ?></option>
                            <option value="email"><?= t('search.field.email') ?></option>
                            <option value="firstname"><?= t('search.field.firstname') ?></option>
                            <option value="lastname"><?= t('search.field.lastname') ?></option>
                            <option value="city"><?= t('search.field.city') ?></option>
                            <option value="zipcode"><?= t('search.field.zipcode') ?></option>
                            <option value="username"><?= t('search.field.username') ?></option>
                            <option value="source"><?= t('search.field.source') ?></option>
                            <option value="status"><?= t('search.field.status') ?></option>
                        </select>
                        <i class="bi bi-question-circle help-icon ms-1 align-self-center" title="<?= e(t('help.search.field')) ?>"></i>
                        <button class="btn btn-primary btn-sm" type="submit" title="<?= e(t('help.search.submit')) ?>"><i class="bi bi-search"></i></button>
                    </div>
                </form>
                <?php endif; ?>
                <span class="text-muted small"><i class="bi bi-person-circle me-1"></i><?= e($_SESSION['admin_user'] ?? 'Admin') ?></span>
            </div>
        </div>

        <?php foreach ($flashMessages as $flash): ?>
        <div class="alert alert-<?= e($flash['type']) ?> alert-dismissible fade show" role="alert">
            <?= e($flash['message']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php endforeach; ?>
    <?php
}

function layoutEnd(string $extraJs = ''): void {
    ?>
    </div><!-- /main-content -->

    <!-- ── E-Mail-Kontextmenü ── -->
    <div id="email-ctx" style="
        display:none;position:fixed;z-index:9999;
        background:#fff;border:1px solid #e5e7eb;border-radius:10px;
        box-shadow:0 8px 24px rgba(0,0,0,.14);min-width:210px;overflow:hidden;">
        <div id="email-ctx-label" style="
            padding:.35rem 1rem .3rem;font-size:.7rem;color:#9ca3af;
            font-weight:700;text-transform:uppercase;letter-spacing:.06em;
            border-bottom:1px solid #f3f4f6;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:210px;"></div>
        <a id="email-ctx-edit" href="#" class="email-ctx-item">
            <i class="bi bi-pencil-fill"></i><?= t('ctx.edit_member') ?>
        </a>
        <a id="email-ctx-hist" href="#" class="email-ctx-item">
            <i class="bi bi-clock-history"></i><?= t('ctx.member_history') ?>
        </a>
    </div>
    <style>
    .email-ctx-item {
        display:flex;align-items:center;gap:.6rem;
        padding:.55rem 1rem;font-size:.87rem;color:#1a1d23;
        text-decoration:none;border-bottom:1px solid #f9fafb;
    }
    .email-ctx-item:last-child { border-bottom:none; }
    .email-ctx-item:hover { background:#f0f0ff;color:#6366f1; }
    .email-ctx-item i { color:#6366f1;font-size:.8rem;flex-shrink:0; }
    [data-email] { cursor:context-menu; }
    </style>
    <script>
    (function () {
        const menu  = document.getElementById('email-ctx');
        const label = document.getElementById('email-ctx-label');
        const edit  = document.getElementById('email-ctx-edit');
        const hist  = document.getElementById('email-ctx-hist');
        if (!menu) return;

        function show(e, email) {
            e.preventDefault();
            e.stopPropagation();
            label.textContent = email;
            edit.href = 'index.php?action=search&q=' + encodeURIComponent(email);
            hist.href = 'history.php?email='         + encodeURIComponent(email);
            const x = Math.min(e.clientX + 2, window.innerWidth  - 220);
            const y = Math.min(e.clientY + 2, window.innerHeight - 90);
            menu.style.left    = x + 'px';
            menu.style.top     = y + 'px';
            menu.style.display = 'block';
        }
        function hide() { menu.style.display = 'none'; }

        document.addEventListener('contextmenu', function (e) {
            const t = e.target.closest('[data-email]');
            if (t) { show(e, t.dataset.email); } else { hide(); }
        });
        document.addEventListener('click',   hide);
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') hide(); });
        menu.addEventListener('click', function (e) { hide(); });
    })();
    </script>

    <style>
    /* adv-attr: advanced fields hidden unless setting is on */
    .adv-attr { display: none !important; }
    body.show-adv-attr .adv-attr { display: block !important; }
    </style>
    <script>
    const LAYOUT_CSRF = '<?= e($_SESSION['csrf_token'] ?? '') ?>';
    function applyShowAllAttrs(on) {
        document.body.classList.toggle('show-adv-attr', on);
        var cb = document.getElementById('setting-show-all-attrs');
        if (cb) cb.checked = on;
        fetch('index.php?action=set_setting', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: 'csrf_token=' + encodeURIComponent(LAYOUT_CSRF)
                + '&setting=show_all_attributes&value=' + (on ? '1' : '0')
        });
    }
    </script>
    <script>
    (function () {
        var b   = document.body;
        var btn = document.getElementById('navToggleBtn');
        if (!btn) return;
        if (localStorage.getItem('navCollapsed') === '1') b.classList.add('nav-off');
        btn.addEventListener('click', function () {
            b.classList.toggle('nav-off');
            localStorage.setItem('navCollapsed', b.classList.contains('nav-off') ? '1' : '0');
        });
    })();
    </script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <?php if ($extraJs): ?>
    <script><?= $extraJs ?></script>
    <?php endif; ?>
    </body>
    </html>
    <?php
}
