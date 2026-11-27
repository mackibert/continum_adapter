<?php
declare(strict_types=1);

require_once dirname(__DIR__, 4) . '/config/bootstrap.php';

function loadEnv(string $file): void
{
    dhsLoadRootEnv();
}
