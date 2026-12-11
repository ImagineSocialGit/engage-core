<?php

namespace Tests\Support;

use App\Support\Deployment\Credentials\CoreCredentialCallerKey;
use App\Support\Deployment\EnvironmentFileRepository;
use App\Support\Environment\Data\EnvironmentVariableDefinition;

/** Shared valid caller setup; individual tests still exercise real HTTP authentication. */
trait UsesExternalFormsCaller
{
    private const SECRET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-';

    /**
     * @param list<string> $allowedForms
     * @param list<string>|null $domains
     */
    protected function configureExternalFormsCaller(
        string $clientId,
        string $origin,
        array $allowedForms,
        ?array $domains = null,
    ): void
    {
        $path = $this->temporaryFormsEnvironmentFile();
        $rootPath = $this->temporaryFormsEnvironmentFile();

        $key = CoreCredentialCallerKey::forCaller('forms.external_intake', 'artist', $clientId);
        self::assertNotNull($key);
        $contents = $key.'='.self::SECRET."\n";
        self::assertSame(strlen($contents), file_put_contents($path, $contents));
        config()->set('client.env_path', $path);

        // Keep root-file validation real, but never inspect the developer's .env.
        // Only the root path is substituted; the production reader still parses
        // both files and the actual credential resolver performs authentication.
        $this->app->instance(EnvironmentFileRepository::class, new class ($rootPath) extends EnvironmentFileRepository
        {
            public function __construct(private readonly string $rootPath) {}

            public function pathForScope(string $scope): string
            {
                return $scope === EnvironmentVariableDefinition::SCOPE_ROOT
                    ? $this->rootPath
                    : parent::pathForScope($scope);
            }
        });

        config()->set('forms.external_intake', [
            'enabled' => true,
            'max_body_bytes' => 262144,
            'max_timestamp_drift_seconds' => 300,
            'nonce_ttl_seconds' => 600,
            'unauthenticated_rate_limit_per_minute' => 120,
            'client_rate_limit_per_minute' => 60,
            'clients' => [
                $clientId => [
                    'source_platform' => 'artist',
                    'source_origin' => $origin,
                    'secret_env_key' => $key,
                    'domains' => $domains ?? [(string) parse_url($origin, PHP_URL_HOST)],
                    'source' => $clientId,
                    'provider' => $clientId,
                    'allowed_forms' => $allowedForms,
                ],
            ],
        ]);
    }

    private function temporaryFormsEnvironmentFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'engage-forms-test-');
        self::assertNotFalse($path);
        $this->beforeApplicationDestroyed(static function () use ($path): void {
            if (is_file($path)) {
                unlink($path);
            }
        });

        return $path;
    }
}
