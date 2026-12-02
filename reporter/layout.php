<?php
/**
 * Shared layout — alle Module
 * layoutStart(title, activeNav, module)  module: 'mitglieder' | 'sprechstunde'
 */

function layoutStart(string $title, string $activeNav = '', string $module = 'mitglieder'): void {
    $flashMessages = getFlash();
    csrfToken();
    $bestellerMode = function_exists('isBesteller') && isBesteller();
    $criticalDevelopment = layoutCriticalDevelopment();
    $ctStatus = layoutCtStatus();
    $ctFailure = ($ctStatus !== null && !$ctStatus['ok']) ? $ctStatus : null;
    $ctEvents = layoutCtActiveEvents();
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
            body.ct-failure { box-shadow: inset 0 0 0 5px #c8001a; }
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
            .sidebar .brand.brand-ct-ok {
                background: #198754;
                color: #fff;
            }
            .sidebar .brand.brand-ct-fail {
                background: #dc3545;
                color: #ffc107;
            }
            .sidebar .brand-ct-link {
                display: block;
                margin-top: 0.25rem;
                font-size: 0.75rem;
                font-weight: 700;
                color: #ffc107;
                text-decoration: underline;
            }
            .sidebar .brand-ct-link:hover {
                color: #fff;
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
            body.besteller-mode .sidebar,
            body.besteller-mode #navToggleBtn { display:none !important; }
            body.besteller-mode .main-content {
                margin-left: 0;
                padding: 1.25rem 1.5rem;
            }
            body.besteller-mode .top-bar {
                margin-bottom: 1rem;
                padding-bottom: .8rem;
            }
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
            .development-critical-banner {
                display: flex;
                align-items: center;
                gap: .6rem;
                min-width: 0;
                margin-bottom: 1rem;
                padding: .55rem .8rem;
                border: 1px solid #f1aeb5;
                border-left: 4px solid #c8001a;
                border-radius: 6px;
                background: #fff5f5;
                color: #842029;
                font-size: .84rem;
                white-space: nowrap;
                overflow: hidden;
            }
            .development-critical-banner .dev-critical-items { overflow: hidden; text-overflow: ellipsis; }
            .development-critical-banner a { color: inherit; font-weight: 700; }
            .development-critical-banner[hidden] { display: none; }
        </style>
    </head>
    <body class="<?= trim((!empty($_SESSION['show_all_attributes']) ? 'show-adv-attr ' : '') . ($bestellerMode ? 'besteller-mode ' : '') . ($ctFailure ? 'ct-failure' : '')) ?>">

    <?php if (!$bestellerMode): ?>
    <!-- Sidebar toggle -->
    <button id="navToggleBtn" class="btn btn-sm btn-outline-secondary d-none d-md-block" title="Navigation ein-/ausblenden">
        <i class="bi bi-layout-sidebar"></i>
    </button>

    <!-- Sidebar -->
    <div class="sidebar d-none d-md-block">
        <div class="brand<?= $ctStatus !== null ? ($ctStatus['ok'] ? ' brand-ct-ok' : ' brand-ct-fail') : '' ?>">
            <i class="bi bi-shield-lock me-2"></i>Admin-Backend
            <?php if ($ctStatus !== null && !$ctStatus['ok']): ?>
                <a class="brand-ct-link" href="ct.php"><i class="bi bi-exclamation-triangle-fill me-1"></i>CT-Fehler</a>
            <?php endif; ?>
        </div>
        <nav class="nav flex-column mt-3">

            <a class="nav-link <?= $activeNav === 'home' ? 'active' : '' ?>" href="index.php?action=home">
                <i class="bi bi-grid-1x2-fill"></i><?= t('nav.start') ?>
                <i class="bi bi-question-circle help-icon ms-1" title="<?= e(t('help.nav.start')) ?>"></i>
            </a>
            <?php if (isAdmin()): ?>
            <a class="nav-link <?= $module === 'ki' ? 'active' : '' ?>" href="ki.php">
                <i class="bi bi-robot"></i>KI-Assistent
            </a>
            <?php endif; ?>
            <a class="nav-link <?= $activeNav === 'as400' ? 'active' : '' ?>" href="as400.php">
                <i class="bi bi-terminal-fill"></i>AS/400
            </a>
            <hr class="mx-3 my-2">
            <!-- ── Development ── -->
            <?php if (hasModule('development')): ?>
            <div class="nav-section-label px-3 mb-1">Development</div>
            <?php $devTab = $_GET['tab'] ?? 'overview'; ?>
            <a class="nav-link <?= $module === 'development' && $devTab === 'overview' ? 'active' : '' ?>" href="development.php">
                <i class="bi bi-grid-1x2"></i>Übersicht
            </a>
            <a class="nav-link <?= $module === 'development' && $devTab === 'maintenance' ? 'active' : '' ?>" href="development.php?tab=maintenance">
                <i class="bi bi-calendar2-check"></i>Wartung
            </a>
            <a class="nav-link <?= $module === 'development' && $devTab === 'external' ? 'active' : '' ?>" href="development.php?tab=external">
                <i class="bi bi-cloud-arrow-down"></i>Externe Systeme
            </a>
            <a class="nav-link <?= $module === 'development' && $devTab === 'downtime' ? 'active' : '' ?>" href="development.php?tab=downtime">
                <i class="bi bi-broadcast-pin"></i>Downtimes
            </a>
            <a class="nav-link <?= $module === 'development' && $devTab === 'versions' ? 'active' : '' ?>" href="development.php?tab=versions">
                <i class="bi bi-tags"></i>Versionen
            </a>
            <a class="nav-link <?= $module === 'development' && $devTab === 'deployments' ? 'active' : '' ?>" href="development.php?tab=deployments">
                <i class="bi bi-cloud-upload"></i>Deployments
            </a>
            <a class="nav-link <?= $module === 'development' && $devTab === 'appointments' ? 'active' : '' ?>" href="development.php?tab=appointments">
                <i class="bi bi-calendar-event"></i>Termine
            </a>
            <hr class="mx-3 my-2">
            <?php endif; ?>

            <!-- ── Mitglieder ── -->
            <?php if (hasModule('mitglieder')): ?>
            <div class="nav-section-label px-3 mb-1"><?= t('nav.section.members') ?></div>
            <a class="nav-link <?= $activeNav === 'adapter_access' ? 'active' : '' ?>" href="adapter_access_admin.php">
                <i class="bi bi-person-check"></i>E-Mail Freischaltung
            </a>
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
                <?php if (hasModule('export')): ?>
                <a class="nav-link <?= $activeNav === 'export' ? 'active' : '' ?>" href="index.php?action=export">
                    <i class="bi bi-download"></i><?= t('nav.csv_export') ?>
                    <i class="bi bi-question-circle help-icon ms-1" title="<?= e(t('help.nav.export')) ?>"></i>
                </a>
                <?php endif; ?>
                <?php if (hasModule('history')): ?>
                <a class="nav-link <?= $module === 'history' ? 'active' : '' ?>" href="history.php">
                    <i class="bi bi-clock-history"></i><?= t('nav.member_history') ?>
                </a>
                <?php endif; ?>
                <a class="nav-link <?= $activeNav === 'frb_no_user' ? 'active' : '' ?>" href="frb_no_user.php">
                    <i class="bi bi-exclamation-circle-fill"></i><?= t('nav.frb_rework') ?>
                </a>
                <?php if (isAdmin()): ?>
                <a class="nav-link <?= $activeNav === 'member_duplicates' ? 'active' : '' ?>" href="member_duplicates.php">
                    <i class="bi bi-intersect"></i>Dubletten vergleichen
                </a>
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
                <?php if (hasModule('history')): ?>
                <a class="nav-link <?= $module === 'history' ? 'active' : '' ?>" href="history.php">
                    <i class="bi bi-clock-history"></i><?= t('nav.member_history') ?>
                </a>
                <?php endif; ?>
            <?php endif; ?>
            <hr class="mx-3 my-2">
            <?php endif; ?>

            <?php if (!hasModule('mitglieder') && hasModule('history')): ?>
            <div class="nav-section-label px-3 mb-1">Deep-Dive</div>
            <a class="nav-link <?= $module === 'history' ? 'active' : '' ?>" href="history.php">
                <i class="bi bi-clock-history"></i><?= t('nav.member_history') ?>
            </a>
            <hr class="mx-3 my-2">
            <?php endif; ?>

            <!-- ── Adressdaten ── -->
            <?php if (hasModule('adressdaten') || hasModule('address_database')): ?>
            <div class="nav-section-label px-3 mb-1">Adressdaten</div>
            <?php endif; ?>
            <?php if (isAdmin() || hasModule('adressdaten')): ?>
            <a class="nav-link <?= $module === 'adressdaten' ? 'active' : '' ?>" href="adressdaten.php">
                <i class="bi bi-mailbox2"></i>Adressprüfung
            </a>
            <?php endif; ?>
            <?php if (hasModule('address_database')): ?>
            <a class="nav-link <?= $module === 'address_database' ? 'active' : '' ?>" href="address_database.php">
                <i class="bi bi-database"></i>Adressdatenbank
            </a>
            <?php endif; ?>
            <?php if (isAdmin()): ?>
            <a class="nav-link <?= $module === 'address_api_log' ? 'active' : '' ?>" href="address_api_log.php">
                <i class="bi bi-journal-text"></i>API-Log
            </a>
            <?php endif; ?>
            <?php if (isAdmin() || hasModule('adressdaten') || hasModule('address_database')): ?>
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

            <!-- ── Bestellungen ── -->
            <?php if (hasModule('bestellungen')): ?>
            <div class="nav-section-label px-3 mb-1"><?= t('nav.section.orders') ?></div>
            <a class="nav-link <?= ($module === 'bestellungen' && !in_array($activeNav, ['bestellungen_live', 'manuelle_bestellung', 'manuelle_bestellung_admin'], true)) ? 'active' : '' ?>" href="bestellungen.php">
                <i class="bi bi-cart-fill"></i>Bestellungen
            </a>
            <a class="nav-link <?= $activeNav === 'bestellungen_live' ? 'active' : '' ?>" href="bestellungen_live.php">
                <i class="bi bi-activity"></i>Live-Übersicht
            </a>
            <a class="nav-link <?= $activeNav === 'manuelle_bestellung' ? 'active' : '' ?>" href="manuelle_bestellung.php">
                <i class="bi bi-cart-plus-fill"></i>Manuelle Bestellung
            </a>
            <?php if (isAdmin()): ?>
            <a class="nav-link <?= $activeNav === 'manuelle_bestellung_admin' ? 'active' : '' ?>" href="manuelle_bestellung_admin.php">
                <i class="bi bi-cart-plus"></i>Manuelle Bestellung (Admin)
            </a>
            <?php endif; ?>
            <hr class="mx-3 my-2">
            <?php endif; ?>

            <!-- ── BC (Business Central) ── -->
            <?php if (isAdmin() || hasModule('bc')): ?>
            <div class="nav-section-label px-3 mb-1">BC</div>
            <?php
                $bcItems = [
                    'contacts'          => ['Contacts',           'bi-person-vcard'],
                    'orders'            => ['Orders',             'bi-receipt'],
                    'companies'         => ['Companies',          'bi-building'],
                    'members'           => ['Members',            'bi-people'],
                    'subscriptions'     => ['Subscriptions',      'bi-envelope-paper'],
                ];
                $bcCur = $_GET['entity'] ?? 'contacts';
            ?>
            <?php foreach ($bcItems as $bcKey => $bcInfo): ?>
                <a class="nav-link <?= ($module === 'bc' && $bcCur === $bcKey) ? 'active' : '' ?>" href="bc_contacts.php?entity=<?= $bcKey ?>">
                    <i class="bi <?= $bcInfo[1] ?>"></i><?= $bcInfo[0] ?>
                </a>
            <?php endforeach; ?>
            <a class="nav-link <?= (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'bc_neue_mitglieder.php') ? 'active' : '' ?>" href="bc_neue_mitglieder.php">
                <i class="bi bi-person-lines-fill"></i>Neue Mitgliederdaten
            </a>
            <a class="nav-link <?= (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'bc_contacts_local.php') ? 'active' : '' ?>" href="bc_contacts_local.php">
                <i class="bi bi-database-down"></i>Contacts lokal
            </a>
            <a class="nav-link <?= (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'bc2usersync.php') ? 'active' : '' ?>" href="bc2usersync.php">
                <i class="bi bi-arrow-left-right"></i>BC2UserSync
            </a>
            <a class="nav-link <?= (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'check_bc_avail.php') ? 'active' : '' ?>" href="check_bc_avail.php">
                <i class="bi bi-activity"></i>Check-BC-Avail
            </a>
            <a class="nav-link <?= (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'check_bc_docs.php') ? 'active' : '' ?>" href="check_bc_docs.php">
                <i class="bi bi-journal-text"></i>BC-Doku
            </a>
            <hr class="mx-3 my-2">
            <?php endif; ?>

            <!-- ── Beauftragte ── -->
            <?php if (isAdmin() || hasModule('beauftragte') || hasModule('aktionspartner')): ?>
            <div class="nav-section-label px-3 mb-1">Beauftragte</div>
            <?php if (isAdmin() || hasModule('beauftragte')): ?>
            <a class="nav-link <?= $module === 'beauftragte' ? 'active' : '' ?>" href="beauftragte.php">
                <i class="bi bi-person-badge"></i>Beauftragte
            </a>
            <?php endif; ?>
            <?php if (isAdmin() || hasModule('aktionspartner')): ?>
            <a class="nav-link <?= $module === 'aktionspartner' ? 'active' : '' ?>" href="aktionspartner.php">
                <i class="bi bi-people-fill"></i>Aktionspartner
            </a>
            <a class="nav-link <?= $module === 'materialanforderungen' ? 'active' : '' ?>" href="materialanforderungen.php">
                <i class="bi bi-box-seam"></i>Materialanforderungen
            </a>
            <?php endif; ?>
            <?php if (isAdmin()): ?>
            <a class="nav-link <?= $module === 'beauftragte_tabellen' && ($_GET['table'] ?? 'adressen') === 'adressen' ? 'active' : '' ?>" href="beauftragte_tabellen.php?table=adressen">
                <i class="bi bi-geo-alt"></i>AP-Adressen
            </a>
            <a class="nav-link <?= $module === 'beauftragte_tabellen' && ($_GET['table'] ?? '') === 'aktionsmaterial' ? 'active' : '' ?>" href="beauftragte_tabellen.php?table=aktionsmaterial">
                <i class="bi bi-boxes"></i>AP-Aktionsmaterial
            </a>
            <a class="nav-link <?= $module === 'beauftragte_tabellen' && ($_GET['table'] ?? '') === 'bestellung' ? 'active' : '' ?>" href="beauftragte_tabellen.php?table=bestellung">
                <i class="bi bi-cart"></i>AP-Bestellungen
            </a>
            <a class="nav-link <?= $module === 'beauftragte_tabellen' && ($_GET['table'] ?? '') === 'lksk' ? 'active' : '' ?>" href="beauftragte_tabellen.php?table=lksk">
                <i class="bi bi-pin-map"></i>LK/SK
            </a>
            <a class="nav-link <?= $module === 'beauftragte_tabellen' && ($_GET['table'] ?? '') === 'landkreise' ? 'active' : '' ?>" href="beauftragte_tabellen.php?table=landkreise">
                <i class="bi bi-map"></i>Landkreise
            </a>
            <?php endif; ?>
            <hr class="mx-3 my-2">
            <?php endif; ?>

            <!-- ── Veranstaltungen ── -->
            <?php if (hasModule('veranstaltungen')): ?>
            <div class="nav-section-label px-3 mb-1">Veranstaltungen</div>
            <a class="nav-link <?= in_array($activeNav, ['veranstaltungen','events_admin']) ? 'active' : '' ?>" href="veranstaltungen.php">
                <i class="bi bi-calendar-event"></i>Verwaltung
            </a>
            <a class="nav-link <?= $activeNav === 'veranstaltungen_karte' ? 'active' : '' ?>" href="veranstaltungen_karte.php">
                <i class="bi bi-map"></i>Karte
            </a>
            <?php if (isAdmin()): ?>
            <a class="nav-link <?= $activeNav === 'veranstaltungen_api_test' ? 'active' : '' ?>" href="veranstaltungen_api_test.php">
                <i class="bi bi-bug"></i>API-Diagnose
            </a>
            <?php endif; ?>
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

            <!-- ── Tickets ── -->
            <?php if (hasModule('tickets')): ?>
            <div class="nav-section-label px-3 mb-1">Tickets</div>
            <?php if ($module === 'tickets'): ?>
                <?php $ticketTab = $_GET['tab'] ?? ''; ?>
                <a class="nav-link <?= $activeNav === 'ticket_create' ? 'active' : '' ?>" href="tickets.php?action=create">
                    <i class="bi bi-plus-lg"></i>Neues Ticket erfassen
                </a>
                <a class="nav-link <?= ($activeNav === 'ticket_list' && $ticketTab === '') ? 'active' : '' ?>" href="tickets.php">
                    <i class="bi bi-list-ul"></i>Alle Anfragen
                </a>
                <a class="nav-link <?= ($activeNav === 'ticket_list' && $ticketTab === 'new') ? 'active' : '' ?>" href="tickets.php?tab=new">
                    <i class="bi bi-inbox"></i>Neue Anfragen
                </a>
                <a class="nav-link <?= ($activeNav === 'ticket_list' && $ticketTab === 'in_progress') ? 'active' : '' ?>" href="tickets.php?tab=in_progress">
                    <i class="bi bi-hourglass-split"></i>In Bearbeitung
                </a>
                <a class="nav-link <?= ($activeNav === 'ticket_list' && $ticketTab === 'answered') ? 'active' : '' ?>" href="tickets.php?tab=answered">
                    <i class="bi bi-envelope-check"></i>Beantwortet
                </a>
                <a class="nav-link <?= ($activeNav === 'ticket_list' && $ticketTab === 'closed') ? 'active' : '' ?>" href="tickets.php?tab=closed">
                    <i class="bi bi-check-circle"></i>Abgeschlossen
                </a>
                <a class="nav-link <?= $activeNav === 'ticket_templates' ? 'active' : '' ?>" href="tickets.php?action=templates">
                    <i class="bi bi-file-earmark-text"></i>Standard-Antworten
                </a>
            <?php else: ?>
                <a class="nav-link" href="tickets.php">
                    <i class="bi bi-ticket-detailed-fill"></i>Tickets
                </a>
            <?php endif; ?>
            <hr class="mx-3 my-2">
            <?php endif; ?>

            <?php if (hasModule('management')): ?>
            <div class="nav-section-label px-3 mb-1">Management</div>
            <a class="nav-link <?= $module === 'management' ? 'active' : '' ?>" href="management.php">
                <i class="bi bi-speedometer2"></i>Management-Board
            </a>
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
            <a class="nav-link <?= $activeNav === 'newsletter' ? 'active' : '' ?>" href="newsletter.php">
                <i class="bi bi-envelope-open-fill"></i><?= t('nav.newsletter_analysis') ?>
            </a>
            <a class="nav-link <?= $activeNav === 'newsletter_abmeldung' ? 'active' : '' ?>" href="newsletter_abmeldung.php">
                <i class="bi bi-person-dash-fill"></i>Manuell abmelden
            </a>
            <a class="nav-link <?= $activeNav === 'newsletter_status' ? 'active' : '' ?>" href="newsletter_status.php">
                <i class="bi bi-search"></i>Status prüfen
            </a>
            <a class="nav-link <?= $activeNav === 'newsletter_logging' ? 'active' : '' ?>" href="newsletter_logging.php">
                <i class="bi bi-journal-text"></i>Logging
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
            <a class="nav-link <?= $activeNav === 'donation_forms' ? 'active' : '' ?>" href="donation_forms.php">
                <i class="bi bi-ui-checks"></i>Spendenformulare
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

            <!-- ── Mail ── -->
            <?php if (hasModule('mailer')): ?>
            <div class="nav-section-label px-3 mb-1">Mail</div>
            <a class="nav-link <?= $activeNav === 'mailer_monitor' ? 'active' : '' ?>" href="mailer_monitor.php">
                <i class="bi bi-envelope-fill"></i><?= t('nav.mailer') ?>
            </a>
            <a class="nav-link <?= $activeNav === 'mail_failures' ? 'active' : '' ?>" href="mail_failures.php">
                <i class="bi bi-envelope-exclamation-fill"></i>Fehlgeschlagene Mails
            </a>
            <a class="nav-link <?= $activeNav === 'smtp_server' ? 'active' : '' ?>" href="smtp_server.php">
                <i class="bi bi-hdd-network"></i>SMTP-Server
            </a>
            <hr class="mx-3 my-2">
            <?php endif; ?>

            <?php if (hasModule('adapter_services')): ?>
            <a class="nav-link <?= $activeNav === 'adapter_services' ? 'active' : '' ?>" href="adapter_services.php">
                <i class="bi bi-plug"></i>Adapter-Services
            </a>
            <hr class="mx-3 my-2">
            <?php endif; ?>
            <?php if (hasModule('restful_services')): ?>
            <div class="nav-section-label px-3 mb-1">RESTful Services</div>
            <a class="nav-link <?= $activeNav === 'restful_services' ? 'active' : '' ?>" href="restful_services.php">
                <i class="bi bi-arrow-down-up"></i>Event-Empfang
            </a>
            <hr class="mx-3 my-2">
            <?php endif; ?>
            <!-- ── System ── -->
            <?php if (isAdmin() || hasModule('ssl')): ?>
            <div class="nav-section-label px-3 mb-1"><?= t('nav.section.system') ?></div>
            <?php endif; ?>
            <?php if (hasModule('ssl')): ?>
            <a class="nav-link <?= $activeNav === 'ssl_monitor' ? 'active' : '' ?>" href="ssl_monitor.php">
                <i class="bi bi-shield-lock-fill"></i>SSL-Monitor
            </a>
            <?php endif; ?>
            <?php if (isAdmin()): ?>
            <a class="nav-link <?= $activeNav === 'konfiguration' ? 'active' : '' ?>" href="konfiguration.php">
                <i class="bi bi-sliders2"></i>Konfiguration
            </a>
            <a class="nav-link <?= $activeNav === 'monitor' ? 'active' : '' ?>" href="monitor.php">
                <i class="bi bi-activity"></i>Monitoring
            </a>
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
            <a class="nav-link <?= $activeNav === 'item_name_cleanup' ? 'active' : '' ?>" href="item_name_cleanup.php">
                <i class="bi bi-eraser"></i>Artikelnamen bereinigen
            </a>
            <a class="nav-link <?= $activeNav === 'daily_status' ? 'active' : '' ?>" href="daily_status.php">
                <i class="bi bi-envelope-paper-fill"></i>Tagesstatus
            </a>
            <a class="nav-link <?= $activeNav === 'uid_resequence' ? 'active' : '' ?>" href="uid_resequence.php">
                <i class="bi bi-sort-numeric-up"></i>UID-Neuvergabe
            </a>
            <a class="nav-link <?= $activeNav === 'uid_duplicates' ? 'active' : '' ?>" href="uid_duplicates.php">
                <i class="bi bi-files"></i>UID-Dubletten
            </a>
            <a class="nav-link <?= $module === 'login_monitor' ? 'active' : '' ?>" href="login_monitor.php">
                <i class="bi bi-shield-lock"></i>Login-Monitor
            </a>
            <hr class="mx-3 my-2">
            <?php endif; ?>

            <?php if (hasModule('ct')): ?>
            <a class="nav-link <?= $activeNav === 'ct' ? 'active' : '' ?>" href="ct.php">
                <i class="bi bi-clipboard2-pulse"></i>CT
            </a>
            <hr class="mx-3 my-2">
            <?php endif; ?>

            <!-- ── Logs ── -->
            <?php if (hasModule('logs')): ?>
            <div class="nav-section-label px-3 mb-1">Logs</div>
            <a class="nav-link <?= $module === 'logs' ? 'active' : '' ?>" href="logs.php">
                <i class="bi bi-terminal-fill"></i><?= t('nav.logs') ?>
            </a>
            <a class="nav-link <?= $module === 'log_analyse' ? 'active' : '' ?>" href="log_analyse.php">
                <i class="bi bi-cpu-fill"></i>Log-Analyse
            </a>
            <a class="nav-link <?= $module === 'logs_dir' ? 'active' : '' ?>" href="logs_dir.php">
                <i class="bi bi-folder2-open"></i>Log-Verzeichnis
            </a>
            <hr class="mx-3 my-2">
            <?php endif; ?>

            <?php if (hasModule('dokumentation')): ?>
            <a class="nav-link <?= $module === 'dokumentation' ? 'active' : '' ?>" href="dokumentation.php">
                <i class="bi bi-journal-richtext"></i>Dokumentation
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
    <?php endif; ?>

    <!-- Hauptbereich -->
    <div class="main-content">
        <div class="top-bar">
            <div>
                <h4 class="mb-0"><?= e($title) ?></h4>
            </div>
            <div class="d-flex align-items-center gap-3">
                <?php if (!$bestellerMode && $module === 'mitglieder'): ?>
                <form action="index.php" method="GET" class="d-flex" onsubmit="document.getElementById('user-search-progress').hidden = false; this.setAttribute('aria-busy', 'true');" style="min-width:320px;">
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
                <span id="user-search-progress" hidden role="status"><span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>User wird durchsucht …</span>
                <?php $sessExp = (int)(($_SESSION['login_time'] ?? time()) + (defined('DHS_SESSION_LIFETIME') ? DHS_SESSION_LIFETIME : 2592000)); ?>
                <span class="text-muted small session-clock" data-expires="<?= $sessExp ?>"
                      title="Verbleibende Anmeldezeit bis zur automatischen Abmeldung">
                    <i class="bi bi-clock-history me-1"></i><span class="session-clock-val">—</span>
                </span>
                <span class="text-muted small"><i class="bi bi-person-circle me-1"></i><?= e($_SESSION['admin_user'] ?? 'Admin') ?></span>
                <?php if ($bestellerMode): ?>
                <a class="btn btn-outline-secondary btn-sm" href="index.php?action=logout">
                    <i class="bi bi-box-arrow-left me-1"></i><?= t('nav.logout') ?>
                </a>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($module === 'bestellungen' && !in_array($activeNav, ['manuelle_bestellung', 'manuelle_bestellung_admin'], true)) { require_once __DIR__.'/lib/orders_navigation.php'; ordersNavigation($activeNav); } ?>

        <?php if ($criticalDevelopment): ?>
        <div class="development-critical-banner" role="alert">
            <i class="bi bi-exclamation-octagon-fill flex-shrink-0"></i>
            <strong class="flex-shrink-0">Kritischer Development-Hinweis:</strong>
            <span class="dev-critical-items"><?php foreach ($criticalDevelopment as $index => $item): ?><?= $index > 0 ? ' · ' : '' ?><a href="development.php?tab=<?= e($item['tab']) ?>"><?= e($item['title']) ?></a><?php endforeach; ?></span>
            <a class="ms-auto flex-shrink-0" href="development.php">Anzeigen <i class="bi bi-arrow-right"></i></a>
        </div>
        <?php endif; ?>

        <?php if (isLoggedIn() && hasModule('ct')): ?>
        <div id="ct-critical-banner" class="development-critical-banner" role="alert" <?= $ctEvents ? '' : 'hidden' ?>>
            <i class="bi bi-exclamation-octagon-fill flex-shrink-0"></i>
            <strong class="flex-shrink-0">Kritischer CT-Hinweis:</strong>
            <span class="dev-critical-items"><?php foreach (array_slice($ctEvents, 0, 3) as $index => $event): ?><?= $index > 0 ? ' · ' : '' ?><?= e((string)($event['source'] ?? '')) ?>: <?= e((string)($event['key'] ?? '')) ?> – <?= e((string)($event['message'] ?? '')) ?><?php endforeach; ?><?= count($ctEvents) > 3 ? ' · +' . (count($ctEvents) - 3) . ' weitere' : '' ?></span>
            <a class="ms-auto flex-shrink-0" href="ct.php">Anzeigen <i class="bi bi-arrow-right"></i></a>
        </div>
        <script>
        (function () {
            const banner = document.getElementById('ct-critical-banner');
            const label = banner.querySelector('.dev-critical-items');
            async function refresh() {
                try {
                    const response = await fetch('ct.php?action=events', {cache: 'no-store'});
                    if (!response.ok) return;
                    const data = await response.json();
                    if (!Array.isArray(data.active)) return;
                    const events = data.active.sort((a, b) => String(b.last_seen ?? '').localeCompare(String(a.last_seen ?? '')));
                    label.textContent = events.slice(0, 3).map(event => `${event.source}: ${event.key} – ${event.message}`).join(' · ')
                        + (events.length > 3 ? ` · +${events.length - 3} weitere` : '');
                    banner.hidden = events.length === 0;
                } catch (_) {
                    // Keep the last visible state if the poll fails.
                }
            }
            setInterval(refresh, 5000);
        })();
        </script>
        <?php endif; ?>

        <?php if ($ctFailure): ?>
        <div class="alert alert-danger d-flex align-items-center gap-2 py-2" role="alert">
            <i class="bi bi-exclamation-octagon-fill"></i>
            <span><strong>CT-Alarm:</strong> Der letzte Hintergrundtest ist fehlgeschlagen<?= $ctFailure['checked_at'] !== '' ? ' (' . e($ctFailure['checked_at']) . ')' : '' ?>.</span>
            <a class="ms-auto alert-link" href="ct.php">Details öffnen</a>
        </div>
        <?php endif; ?>

        <script>
        (function () {
            var el = document.querySelector('.session-clock');
            if (!el) return;
            var valEl = el.querySelector('.session-clock-val');
            var expires = parseInt(el.getAttribute('data-expires'), 10) * 1000;
            function pad(n) { return (n < 10 ? '0' : '') + n; }
            function tick() {
                var ms = expires - Date.now();
                if (ms <= 0) {
                    valEl.textContent = 'abgelaufen';
                    el.classList.remove('text-muted'); el.classList.add('text-danger');
                    return;
                }
                var s = Math.floor(ms / 1000);
                var d = Math.floor(s / 86400); s -= d * 86400;
                var h = Math.floor(s / 3600);  s -= h * 3600;
                var m = Math.floor(s / 60);    s -= m * 60;
                valEl.textContent = (d > 0 ? d + 'd ' : '') + pad(h) + ':' + pad(m) + ':' + pad(s);
                // Warnfarbe in der letzten Stunde
                if (ms < 3600 * 1000) { el.classList.remove('text-muted'); el.classList.add('text-danger'); }
            }
            tick();
            setInterval(tick, 1000);
        })();
        </script>

        <?php foreach ($flashMessages as $flash): ?>
        <div class="alert alert-<?= e($flash['type']) ?> alert-dismissible fade show" role="alert">
            <?= e($flash['message']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php endforeach; ?>
    <?php
}

function layoutCriticalDevelopment(): array {
    if (!function_exists('getDb') || !isLoggedIn()) return [];
    if (!isAdmin() && empty($_SESSION['show_development'])) return [];
    $definitions = [
        ['table' => 'development_maintenance', 'tab' => 'maintenance', 'date' => 'scheduled_at'],
        ['table' => 'development_external', 'tab' => 'external', 'date' => 'scheduled_at'],
        ['table' => 'development_downtime', 'tab' => 'downtime', 'date' => 'started_at'],
        ['table' => 'development_versions', 'tab' => 'versions', 'date' => 'released_at'],
    ];
    $items = [];
    try {
        $db = getDb();
        $tables = $db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('development_maintenance','development_external','development_downtime','development_versions')")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($definitions as $definition) {
            if (!in_array($definition['table'], $tables, true)) continue;
            $date = $definition['date'];
            $titleExpression = $definition['table'] === 'development_versions'
                ? "CONCAT(system_name, ' ', version)"
                : 'title';
            $stmt = $db->query("SELECT {$titleExpression} AS title, `{$date}` AS event_date FROM `{$definition['table']}` WHERE impact_level = 'critical' AND status IN ('planned','in_progress') ORDER BY `{$date}` ASC LIMIT 5");
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $items[] = ['title' => $row['title'], 'tab' => $definition['tab'], 'event_date' => $row['event_date']];
            }
        }
    } catch (Throwable) {
        return [];
    }
    usort($items, static fn(array $a, array $b): int => strcmp((string)$a['event_date'], (string)$b['event_date']));
    return array_slice($items, 0, 5);
}

function layoutCtStatus(): ?array {
    if (!isLoggedIn() || !hasModule('ct')) return null;
    $file = __DIR__ . '/data/ct_status.json';
    if (!is_readable($file)) return null;
    $state = json_decode((string)file_get_contents($file), true);
    if (!is_array($state) || !array_key_exists('ok', $state)) return null;
    return ['ok' => (bool)$state['ok'], 'checked_at' => (string)($state['checked_at'] ?? '')];
}

function layoutCtActiveEvents(): array {
    if (!isLoggedIn() || !hasModule('ct')) return [];
    require_once __DIR__ . '/ct_events.php';
    $active = ctEventsRead()['active'] ?? [];
    if (!is_array($active)) return [];
    $events = array_values(array_filter($active, 'is_array'));
    usort($events, static fn(array $a, array $b): int => strcmp((string)($b['last_seen'] ?? ''), (string)($a['last_seen'] ?? '')));
    return $events;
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
        var sidebar = document.querySelector('.sidebar');
        if (sidebar) {
            try {
                var position = sessionStorage.getItem('sidebarScrollTop');
                if (position !== null) sidebar.scrollTop = Number(position) || 0;
                sidebar.addEventListener('scroll', function () {
                    sessionStorage.setItem('sidebarScrollTop', String(sidebar.scrollTop));
                }, {passive: true});
                window.addEventListener('pagehide', function () {
                    sessionStorage.setItem('sidebarScrollTop', String(sidebar.scrollTop));
                });
            } catch (error) {}
        }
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
