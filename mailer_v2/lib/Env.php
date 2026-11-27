<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/bootstrap.php';

function loadEnv(string $file): void
{
    dhsLoadRootEnv();
}
