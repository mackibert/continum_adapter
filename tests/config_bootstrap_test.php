<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';

function expectSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message);
    }
}

$path = tempnam(sys_get_temp_dir(), 'dhs-env-test-');
if ($path === false) {
    throw new RuntimeException('Could not create temporary test configuration.');
}
$invalidPath = tempnam(sys_get_temp_dir(), 'dhs-env-invalid-test-');
if ($invalidPath === false) {
    unlink($path);
    throw new RuntimeException('Could not create invalid test configuration.');
}

try {
    file_put_contents($path, implode("\n", [
        '# ignored',
        'DHS_ENV_TEST_PLAIN=plain-value',
        'DHS_ENV_TEST_QUOTED="value with spaces # and ="',
        'export DHS_ENV_TEST_EXPORTED=exported',
        '',
    ]));

    $values = dhsLoadEnvFile($path);
    expectSame('plain-value', $values['DHS_ENV_TEST_PLAIN'] ?? null, 'Plain value did not parse.');
    expectSame('value with spaces # and =', $values['DHS_ENV_TEST_QUOTED'] ?? null, 'Quoted value did not parse.');
    expectSame('exported', dhsEnvValue('DHS_ENV_TEST_EXPORTED'), 'Export declaration did not load.');

    file_put_contents($invalidPath, "INVALID KEY=value\n");
    try {
        dhsLoadEnvFile($invalidPath);
        throw new RuntimeException('Malformed key should have been rejected.');
    } catch (RuntimeException $exception) {
        if ($exception->getMessage() === 'Malformed key should have been rejected.') {
            throw $exception;
        }
    }
} finally {
    unlink($path);
    unlink($invalidPath);
    foreach (['DHS_ENV_TEST_PLAIN', 'DHS_ENV_TEST_QUOTED', 'DHS_ENV_TEST_EXPORTED'] as $key) {
        putenv($key);
        unset($_ENV[$key]);
    }
}

echo "config bootstrap tests passed\n";
