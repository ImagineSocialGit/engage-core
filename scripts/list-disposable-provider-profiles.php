<?php

declare(strict_types=1);

use App\Modules\Core\Deployment\CoreDeploymentPlanContributor;

// Explicit source-only discovery. Never bootstrap the selected application's
// environment or expose real configured provider credentials in this command.
if ($argc !== 2 || $argv[1] !== '--public-test-fixtures') {
    fwrite(STDERR, "Explicit --public-test-fixtures is required.\n");
    exit(2);
}

try {
    require dirname(__DIR__).'/vendor/autoload.php';

    echo json_encode([
        'schema' => 1,
        'public_test_fixtures_only' => true,
        'profiles' => CoreDeploymentPlanContributor::disposableProviderProfiles(),
    ], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, "Unable to discover built-in disposable provider profiles.\n");
    exit(1);
}
