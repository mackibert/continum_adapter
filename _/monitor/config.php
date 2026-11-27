<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/config/bootstrap.php';

return [
  'db_ionos' => [
    'dsn'  => dhsRequiredEnv('DHS_MIGRATED_MONITOR_CONFIG_PHP_F730CC07_DSN_1'),
    'user' => dhsRequiredEnv('DHS_MIGRATED_MONITOR_CONFIG_PHP_F730CC07_USER_1'),
    'pass' => dhsRequiredEnv('DHS_MIGRATED_MONITOR_CONFIG_PHP_F730CC07_PASS_1'),
  ],
  'db' => [
    'dsn'  => dhsRequiredEnv('DHS_MIGRATED_MONITOR_CONFIG_PHP_F730CC07_DSN_2'),
    'user' => dhsRequiredEnv('DHS_MIGRATED_MONITOR_CONFIG_PHP_F730CC07_USER_2'),
    'pass' => dhsRequiredEnv('DHS_MIGRATED_MONITOR_CONFIG_PHP_F730CC07_PASS_2'),
  ],

  // Einfacher Shared Secret Schutz für ingest + APIs
  // (alternativ: Basic Auth über Apache, wenn du das schon nutzt)
  //'api_key' => 'sk_' . bin2hex(random_bytes(32)),
  'api_key' => dhsRequiredEnv('DHS_MIGRATED_MONITOR_CONFIG_PHP_F730CC07_API_KEY_1'),

  // Logs, die wir erlauben (Whitelist!)
  'log_paths' => [
    'adapter_app'   => '/data/app/vhosts/adapter/_/logs/app.log',
    'adapter_error' => '/data/app/vhosts/adapter/_/logs/error.log',
    'apache_error'  => '/var/log/apache2/error.log',
    'apache_access' => '/var/log/apache2/access.log',
'cron_status_ping' => '/data/app/vhosts/adapter/_/logs/cron_status_ping.log',
  'git_cron'         => '/data/app/vhosts/adapter/_/logs/git_cron_log.log',
  'mailer_sync'      => '/data/app/vhosts/adapter/_/logs/mailer_sync.log',
  'gob_order'        => '/data/app/vhosts/adapter/_/logs/cron_gob_order.md',
  'ba_bestellungen'  => '/data/app/vhosts/adapter/_/logs/cron_ba_bestellungen.log',
  'event_sync'       => '/data/app/vhosts/adapter/_/logs/cron_event_sync.log',
  'event_catcher'    => '/data/app/vhosts/adapter/_/logs/cron_event_catcher.log',
  'morningnews'      => '/data/app/vhosts/adapter/_/logs/cron_morningnews.log',
  'nav_sync'         => '/data/app/vhosts/adapter/_/logs/cron_nav_sync.log',
  'nav_sync_neu'     => '/data/app/vhosts/adapter/_/logs/cron_nav_sync_neu.log',
  'nav_sync_neu_last'=> '/data/app/vhosts/adapter/_/logs/cron_nav_sync_neu.last',
  'sprechstunde'     => '/data/app/vhosts/adapter/_/logs/Sprechstunde.log',
  'sprechstunde_err' => '/data/app/vhosts/adapter/_/logs/Sprechstunde.error',
  'sprechstunde_last'=> '/data/app/vhosts/adapter/_/logs/Sprechstunde.last',
  'cron_stats'       => '/data/app/vhosts/adapter/_/logs/cron_stats.log',
  'cron_stats_last'  => '/data/app/vhosts/adapter/_/logs/cron_stats.last',
  'cron_status'      => '/data/app/vhosts/adapter/_/logs/cron_status.log',
  'cron_status_last' => '/data/app/vhosts/adapter/_/logs/cron_status.last',
  'cron_report'      => '/data/app/vhosts/adapter/_/logs/cron_report.log',
  'cron_report_last' => '/data/app/vhosts/adapter/_/logs/cron_report.last',
  'cron_z2cleanup'   => '/data/app/vhosts/adapter/_/logs/cron_z2cleanup.log',
  'cron_z2cleanup_last'=> '/data/app/vhosts/adapter/_/logs/cron_z2cleanup.last',
  'cron_z2'          => '/data/app/vhosts/adapter/_/logs/cron_z2.log',
  'cron_z2_last'     => '/data/app/vhosts/adapter/_/logs/cron_z2.last',
  'cron_ord_beauftragte' => '/data/app/vhosts/adapter/_/logs/cron_ordernumber_beauftragte.log',
  'cron_ord_beauftragte_last' => '/data/app/vhosts/adapter/_/logs/cron_ordernumber_beauftragte.last',
  'cron_ord'         => '/data/app/vhosts/adapter/_/logs/cron_ordernumber.log',
  'cron_ord_last'    => '/data/app/vhosts/adapter/_/logs/cron_ordernumber.last',
  'cron_ord_companies'=> '/data/app/vhosts/adapter/_/logs/cron_ordernumber_companies.log',
  'cron_ord_companies_last'=> '/data/app/vhosts/adapter/_/logs/cron_ordernumber_companies.last',
  'cron_tcheck'      => '/data/app/vhosts/adapter/_/logs/cron_tcheck.log',
  'apache_error'     => '/var/log/apache2/error.log',
  'apache_access'    => '/var/log/apache2/access.log',
  ],

  // Cron SLA (Sekunden): wann gilt ein Job als "überfällig"
  'cron_sla_seconds_default' => 3600,
];
