<?php

use App\Support\Clients\ClientEnvironmentOwnershipException;
use App\Support\Runtime\ExternalSelectedEnvironment;
use Dotenv\Dotenv;
use Dotenv\Exception\InvalidFileException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Env;

// Operational inspection only: use the real application/provider lifecycle,
// not a standalone ownership catalog that has not registered selected owners.
if (PHP_SAPI !== 'cli' || $argc !== 2 || ! in_array($argv[1], ['--check', '--context'], true)) {
    fwrite(STDERR, "Usage: php scripts/inspect-client-runtime.php --check|--context\n");
    exit(1);
}

$root = dirname(__DIR__);
ini_set('display_errors', '0');
ob_start();
try {
    require $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    try {
        // Preserve the old audit's root syntax diagnostic without importing
        // root values into a different environment-loading lifecycle.
        $persisted = Dotenv::createArrayBacked($app->environmentPath(), $app->environmentFile())->load();
    } catch (InvalidFileException $exception) {
        ob_end_clean();
        fwrite(STDERR, "ROOT_ENV_PARSE_ERROR\n");
        exit(2);
    }

    $app->make(Kernel::class)->bootstrap();

    $client = $persisted['CLIENT_KEY'] ?? null;
    $environment = $persisted['APP_ENV'] ?? null;
    if (! is_string($client) || $client === ''
        || ! in_array($environment, ['local', 'staging', 'production'], true)
        || $app->environment() !== $environment
        || Env::get('APP_ENV') !== $environment
        || Env::get('CLIENT_KEY') !== $client
        || config('client.key') !== $client
    ) {
        throw new RuntimeException('Selected runtime identity does not match the persisted root environment.');
    }

    $selectedPath = ExternalSelectedEnvironment::clientPath() ?? $root.'/client/'.$client.'/.env';
    if (config('client.env_path') !== $selectedPath || ! is_file($selectedPath) || ! is_readable($selectedPath)) {
        throw new RuntimeException('Selected client environment path is missing or does not match the runtime.');
    }

    $connection = (string) config('database.default');
    $context = [
        'CLIENT_KEY' => config('client.key'),
        'ROOT_DOMAIN' => config('app.root_domain'),
        'APP_URL' => config('app.url'),
        'CRM_APP_URL' => config('app.crm_url'),
        'DB_DATABASE' => config("database.connections.{$connection}.database"),
        'DB_USERNAME' => config("database.connections.{$connection}.username"),
    ];
    foreach ($context as $value) {
        if ($value !== null && (! is_scalar($value) || preg_match('/[\r\n]/', (string) $value))) {
            throw new RuntimeException('Invalid runtime context.');
        }
    }
    ob_end_clean();
} catch (ClientEnvironmentOwnershipException $exception) {
    ob_end_clean();
    fwrite(STDERR, $exception->getMessage().PHP_EOL);
    exit(1);
} catch (Throwable $exception) {
    ob_end_clean();
    // Arbitrary exceptions (including Dotenv parser exceptions) may contain
    // credential values. Never print their messages or stack traces here.
    fwrite(STDERR, 'Selected client runtime bootstrap/identity check failed ('.get_class($exception).').'.PHP_EOL);
    exit(1);
}

if ($argv[1] === '--check') {
    echo "CLIENT ENV OK\n";
} else {
    foreach ($context as $key => $value) {
        echo '__'.$key.'__='.(string) $value.PHP_EOL;
    }
}
