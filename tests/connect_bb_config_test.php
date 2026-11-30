<?php
declare(strict_types=1);

if (!function_exists('mysqli_connect') && !function_exists('mysqli_query')) {
    function mysqli_connect(string $host, string $username, string $password, string $database): object
    {
        return new stdClass();
    }

    function mysqli_query(object $connection, string $query): bool
    {
        return true;
    }
} else {
    throw new RuntimeException('Run this test with php -d disable_functions=mysqli_connect,mysqli_query.');
}

putenv('SMTP_USER=test-user');
putenv('SMTP_PASS=test-password');
$_ENV['SMTP_USER'] = 'test-user';
$_ENV['SMTP_PASS'] = 'test-password';

require dirname(__DIR__) . '/_/helper/connect_bb.php';

if ($mailuser !== 'test-user' || $mail_user !== 'test-user'
    || $mailpassword !== 'test-password' || $mail_password !== 'test-password') {
    throw new RuntimeException('connect_bb.php did not use the shared SMTP credentials.');
}

echo "connect_bb configuration test passed\n";
