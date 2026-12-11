<?php

namespace App\Support\Clients;

use App\Support\Environment\EnvironmentVariableCatalog;
use App\Support\Runtime\ExternalSelectedEnvironment;
use Dotenv\Dotenv;
use Illuminate\Support\Env;
use RuntimeException;

final class ClientEnvironmentLoader
{
    /** @var list<string> Keys owned by a prior selected client/manifest in this PHP process. */
    private static array $previousOwnedKeys = [];

    public function load(string $basePath, bool $deferUnknownKeys = false): void
    {
        $clientKey = $this->clientKey();

        if ($clientKey === null) {
            if (ExternalSelectedEnvironment::enabled()) {
                throw new RuntimeException('External runtime configuration requires a selected client.');
            }

            return;
        }

        if (! preg_match('/^[a-z0-9][a-z0-9_-]*$/', $clientKey)) {
            throw new RuntimeException(
                "CLIENT_KEY [{$clientKey}] contains invalid characters."
            );
        }

        /*
         * Clear every legal client-owned key before looking for the selected
         * client's environment file. This prevents stale root/process values or
         * values from a previously selected client from leaking through even
         * when the newly selected client does not have a .env file yet.
         */
        $allowed = self::clientOwnedKeys();

        // A linked development package may remove an ENV declaration while
        // a long-lived PHP process is still running. Clear keys that were
        // client-owned earlier as well as the currently registered keys.
        foreach (array_unique([...self::$previousOwnedKeys, ...$allowed]) as $key) {
            $this->clearEnvironmentValue($key);
        }

        self::$previousOwnedKeys = $allowed;

        $clientDirectory = rtrim($basePath, DIRECTORY_SEPARATOR)
            .DIRECTORY_SEPARATOR.'client'
            .DIRECTORY_SEPARATOR.$clientKey;

        $externalPath = ExternalSelectedEnvironment::clientPath();
        $environmentPath = $externalPath ?? $clientDirectory.DIRECTORY_SEPARATOR.'.env';

        if ($externalPath === null && ! is_file($environmentPath)) {
            return;
        }

        if (! is_readable($environmentPath)) {
            throw new RuntimeException(sprintf(
                'Selected client environment [%s] is not readable by the current process.',
                $environmentPath,
            ));
        }

        $values = Dotenv::createArrayBacked(
            dirname($environmentPath),
            basename($environmentPath),
        )->safeLoad();

        $unsupportedKeys = array_values(array_diff(array_keys($values), $allowed));

        // During early bootstrap only statically owned values can be injected.
        // Root-owned keys are always invalid, even in the deferred pass. Unknown
        // values remain private in this local map until strict post-registration
        // ownership validation; they never become process environment inputs.
        if ($deferUnknownKeys) {
            $rootOwned = EnvironmentVariableCatalog::rootOwnedKeys();
            $rejected = array_values(array_intersect($unsupportedKeys, $rootOwned));
        } else {
            $rejected = $unsupportedKeys;
        }

        sort($rejected);

        if ($rejected !== []) {
            throw new ClientEnvironmentOwnershipException(sprintf(
                'Client environment [%s] contains root-owned or unsupported key(s): %s.',
                $environmentPath,
                implode(', ', $rejected),
            ));
        }

        foreach ($values as $key => $value) {
            if (in_array($key, $allowed, true)) {
                $this->setEnvironmentValue($key, $value);
            } else {
                // A stale inherited unknown value must not act as a fallback.
                $this->clearEnvironmentValue($key);
            }
        }
    }

    /**
     * Bootstrap-safe client ownership authority.
     *
     * @return array<int, string>
     */
    public static function clientOwnedKeys(): array
    {
        return EnvironmentVariableCatalog::clientOwnedKeys();
    }

    private function clientKey(): ?string
    {
        $clientKey = Env::get('CLIENT_KEY');

        if (! is_string($clientKey)) {
            return null;
        }

        $clientKey = trim($clientKey);

        return $clientKey !== ''
            ? $clientKey
            : null;
    }

    private function clearEnvironmentValue(string $key): void
    {
        putenv($key);

        unset($_ENV[$key], $_SERVER[$key]);
    }

    private function setEnvironmentValue(string $key, string $value): void
    {
        putenv("{$key}={$value}");

        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }
}