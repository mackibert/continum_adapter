<?php
require_once dirname(__DIR__) . '/config/bootstrap.php';

/**
 * PHP-Adapter Konfiguration
 *
 * Laufzeitwerte kommen ausschließlich aus der Root-.env.
 */

$defaults = [
    'db' => [
        'dsn'      => dhsRequiredEnv('PHP_ADAPTER_DB_DSN'),
        'user'     => dhsRequiredEnv('PHP_ADAPTER_DB_USER'),
        'password' => dhsRequiredEnv('PHP_ADAPTER_DB_PASSWORD'),
        'options'  => [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ],
    ],

    // ─── Authentifizierung ───────────────────────────────────────────────────
    'auth' => [
        'basic_user'     => dhsRequiredEnv('PHP_ADAPTER_AUTH_BASIC_USER'),
        'basic_password' => dhsRequiredEnv('PHP_ADAPTER_AUTH_BASIC_PASSWORD'),
        'jwt_secret' => dhsEnvValue('PHP_ADAPTER_AUTH_JWT_SECRET', ''),
    ],
    'debug'        => filter_var(dhsEnvValue('PHP_ADAPTER_DEBUG', 'true'), FILTER_VALIDATE_BOOLEAN),
    'log_file'     => dhsEnvValue('PHP_ADAPTER_LOG_FILE', __DIR__ . '/logs/api.log'),
    'log_max_size' => (int) dhsEnvValue('PHP_ADAPTER_LOG_MAX_SIZE', (string) (10 * 1024 * 1024)),
    'cors_origin' => dhsEnvValue('PHP_ADAPTER_CORS_ORIGIN', '*'),
    'springboot_url' => dhsRequiredEnv('PHP_ADAPTER_SPRINGBOOT_URL'),
    'data_dir' => dhsEnvValue('PHP_ADAPTER_DATA_DIR', __DIR__ . '/data'),
    'mail' => [
        'smtp_host'     => dhsRequiredEnv('PHP_ADAPTER_MAIL_SMTP_HOST'),
        'smtp_port'     => (int) dhsEnvValue('PHP_ADAPTER_MAIL_SMTP_PORT', '587'),
        'smtp_user'     => dhsRequiredEnv('PHP_ADAPTER_MAIL_SMTP_USER'),
        'smtp_password' => dhsRequiredEnv('PHP_ADAPTER_MAIL_SMTP_PASSWORD'),
        'from_address'  => dhsEnvValue('PHP_ADAPTER_MAIL_FROM_ADDRESS', ''),
        'from_name'     => dhsEnvValue('PHP_ADAPTER_MAIL_FROM_NAME', ''),
        'recipients_intern' => array_values(array_filter(array_map(
            'trim',
            explode(',', dhsEnvValue('PHP_ADAPTER_MAIL_RECIPIENTS_INTERN', ''))
        ))),
        'recipients_versand' => array_values(array_filter(array_map(
            'trim',
            explode(',', dhsEnvValue('PHP_ADAPTER_MAIL_RECIPIENTS_VERSAND', ''))
        ))),
        'template_intern' => dhsEnvValue('PHP_ADAPTER_MAIL_TEMPLATE_INTERN', __DIR__ . '/data/mail_template_intern.html'),
        'template_lieferschein' => dhsEnvValue('PHP_ADAPTER_MAIL_TEMPLATE_LIEFERSCHEIN', __DIR__ . '/data/mail_template_lieferschein.html'),
        'phpmailer_path' => dhsRequiredEnv('PHP_ADAPTER_MAIL_PHPMAILER_PATH'),
    ],
];

return $defaults;
