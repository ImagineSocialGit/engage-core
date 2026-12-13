<?php

namespace App\Modules\Core\Deployment;

use App\Integrations\HumanVerification\Turnstile\TurnstileHumanVerificationProvider;
use App\Support\Deployment\Contracts\DeploymentPlanContributor;
use App\Support\Deployment\Contracts\DeploymentEnvironmentDefinitionContributor;
use App\Support\Deployment\Credentials\CoreInternalCallerRegistry;
use App\Support\Environment\Data\EnvironmentVariableDefinition;
use App\Support\Deployment\Contracts\DeploymentSetupContributor;
use App\Support\Deployment\Data\DeploymentSetupStep;
use App\Support\Deployment\Data\EnvironmentRequirement;
use App\Support\HumanVerification\DisposableHumanVerificationScope;
use App\Support\HumanVerification\HumanVerificationManager;

final class CoreDeploymentPlanContributor implements DeploymentPlanContributor, DeploymentSetupContributor, DeploymentEnvironmentDefinitionContributor
{
    /**
     * Source-only catalog of public provider-issued test fixtures. These are
     * never resolved from runtime configuration and are not live credentials.
     * Discovery does not admit a client, install a scope or enable test mode.
     *
     * @return list<array<string, mixed>>
     */
    public static function disposableProviderProfiles(): array
    {
        return [[
            'key' => 'core.turnstile.disposable-browser',
            'owner' => 'core',
            'setup_step' => 'core.turnstile',
            'environment' => 'staging',
            'scope' => [
                'environment_key' => DisposableHumanVerificationScope::ENVIRONMENT_KEY,
                'value_format' => 'client-key:comma-separated-hostnames',
            ],
            'public_test_inputs' => [
                'TURNSTILE_SITE_KEY' => TurnstileHumanVerificationProvider::DISPOSABLE_SITE_KEY,
                'TURNSTILE_SECRET_KEY' => TurnstileHumanVerificationProvider::DISPOSABLE_SECRET_KEY,
            ],
        ]];
    }

    public function owner(): string
    {
        return 'core';
    }

    public function environmentDefinitions(): iterable
    {
        // Runtime metadata is declared through Core's existing dynamic catalog;
        // reference .env templates remain independent of generated caller state.
        yield new EnvironmentVariableDefinition(
            key: CoreInternalCallerRegistry::ENVIRONMENT_KEY,
            scope: EnvironmentVariableDefinition::SCOPE_CLIENT,
            owner: $this->owner(),
            secret: false,
        );
        // Reviewed deployment admission is runtime metadata, not a client
        // setting or a reference-template value.
        yield new EnvironmentVariableDefinition(
            key: DisposableHumanVerificationScope::ENVIRONMENT_KEY,
            scope: EnvironmentVariableDefinition::SCOPE_ROOT,
            owner: $this->owner(),
            secret: false,
        );
    }

    public function environmentRequirements(): iterable
    {
        yield EnvironmentRequirement::optional(
            CoreInternalCallerRegistry::ENVIRONMENT_KEY,
            'Deployment-owned internal caller metadata; packages declare and consume their own supported connections.',
        );

        yield EnvironmentRequirement::optional(
            DisposableHumanVerificationScope::ENVIRONMENT_KEY,
            'Root-owned reviewed disposable staging browser test scope; absent in ordinary deployments.',
        );

        // Runtime identity and encryption must always be explicit.
        yield EnvironmentRequirement::required(
            'APP_ENV',
            'The runtime environment must be explicit so development-only and production-only safety rules cannot depend on Laravel defaults.',
        );
        yield EnvironmentRequirement::required(
            'APP_KEY',
            'Laravel encryption and signed runtime state require an application key.',
        );
        yield EnvironmentRequirement::required(
            'CLIENT_KEY',
            'The persisted active client must match the client selected by the current committed build/runtime.',
            expectedValue: (string) config('client.key', ''),
        );

        // Shared machine/process settings have safe Core defaults and should not
        // be copied into real .env files unless an environment intentionally overrides them.
        foreach ([
            'APP_NAME',
            'APP_DEBUG',
            'APP_LOCALE',
            'APP_FALLBACK_LOCALE',
            'APP_FAKER_LOCALE',
            'APP_MAINTENANCE_DRIVER',
            'APP_MAINTENANCE_STORE',
            'APP_PREVIOUS_KEYS',
            'CRM_LOGIN_MAX_ATTEMPTS',
            'CRM_LOGIN_DECAY_SECONDS',
            'PUBLIC_HUMAN_VERIFICATION_PROVIDER',
            'PUBLIC_HUMAN_VERIFICATION_GRANT_TTL_SECONDS',
            'TURNSTILE_TIMEOUT_SECONDS',
            'TURNSTILE_CONNECT_TIMEOUT_SECONDS',
            'TURNSTILE_RETRY_ATTEMPTS',
            'TURNSTILE_RETRY_SLEEP_MILLISECONDS',
            'LOG_CHANNEL',
            'LOG_STACK',
            'LOG_DEPRECATIONS_CHANNEL',
            'LOG_DEPRECATIONS_TRACE',
            'LOG_LEVEL',
            'LOG_DAILY_DAYS',
            'DB_PORT',
            'DB_SOCKET',
            'DB_CHARSET',
            'DB_COLLATION',
            'CACHE_STORE',
            'CACHE_EXTERNAL_API_RESPONSE_SECONDS',
            'CACHE_IMAGE_MANIFEST_SECONDS',
            'SESSION_DRIVER',
            'SESSION_LIFETIME',
            'SESSION_ENCRYPT',
            'SESSION_PATH',
            'SESSION_HTTP_ONLY',
            'SESSION_SAME_SITE',
            'SESSION_SECURE_COOKIE',
            'QUEUE_CONNECTION',
            'QUEUE_FAILED_DRIVER',
            'CONTACT_INGESTION_QUEUE',
            'CONTACT_ENRICHMENT_QUEUE',
            'REDIS_PORT',
            'REDIS_DB',
            'REDIS_CACHE_DB',
            'REDIS_MAX_RETRIES',
            'REDIS_BACKOFF_ALGORITHM',
            'REDIS_BACKOFF_BASE',
            'REDIS_BACKOFF_CAP',
            'WEBHOOK_INBOX_CLAIM_LEASE_SECONDS',
            'HORIZON_WAIT_THRESHOLD_DEFAULT',
            'HORIZON_MASTER_MEMORY_LIMIT',
            'HORIZON_MAX_PROCESSES',
            'HORIZON_MEMORY',
            'HORIZON_TRIES',
            'HORIZON_TIMEOUT',
            'HORIZON_PRODUCTION_MAX_PROCESSES',
            'HORIZON_STAGING_MAX_PROCESSES',
            'HORIZON_LOCAL_MAX_PROCESSES',
            'HORIZON_PRODUCTION_BULK_MAX_PROCESSES',
            'HORIZON_STAGING_BULK_MAX_PROCESSES',
            'HORIZON_LOCAL_BULK_MAX_PROCESSES',
            'HORIZON_BALANCE_MAX_SHIFT',
            'HORIZON_BALANCE_COOLDOWN',
            'HORIZON_SUPERVISOR_1_QUEUES',
            'HORIZON_NAME',
            'HORIZON_DOMAIN',
            'HORIZON_PATH',
        ] as $key) {
            yield EnvironmentRequirement::defaulted(
                $key,
                'Core provides a default; persist this key only when the deployment intentionally overrides that default.',
            );
        }

        // Staging access checks only the root-owned password hash. The old
        // plaintext key is intentionally ignored by config/staging.php.
        $staging = app()->environment('staging');

        foreach (['STAGING_USER', 'STAGING_PASSWORD_HASH'] as $key) {
            yield $staging
                ? EnvironmentRequirement::required(
                    $key,
                    'Staging browser access requires the root-owned username and password hash.',
                )
                : EnvironmentRequirement::optional(
                    $key,
                    'Only the staging browser access gate uses this root-owned credential.',
                );
        }

        yield EnvironmentRequirement::optional(
            'STAGING_PASSWORD',
            'Deprecated plaintext staging password is ignored; use STAGING_PASSWORD_HASH instead.',
        );

        // Client deployment identity remains explicit in every environment.
        foreach ([
            'ROOT_DOMAIN' => 'The client public root domain anchors generated URLs and domain policy.',
            'APP_URL' => 'The client application origin must be explicit for generated links.',
            'CRM_APP_URL' => 'The CRM origin must be explicit; Engage does not assume a crm. hostname.',
            'DB_DATABASE' => 'Each client deployment requires an explicit database identity.',
            'DB_USERNAME' => 'Each client deployment requires an explicit database user.',
            'DB_PASSWORD' => 'Each client deployment requires database credentials.',
        ] as $key => $reason) {
            yield EnvironmentRequirement::required($key, $reason);
        }

        $liveRuntime = in_array(app()->environment(), ['staging', 'production'], true);

        // Ansible provisions the server, database identity, Redis ACL and CA
        // before Core's application-only deployment lifecycle begins.
        foreach ([
            'DB_CONNECTION' => ['Live Core uses the Ansible-provisioned MySQL database.', 'mysql'],
            'DB_HOST' => ['Live Core requires its explicitly allocated remote MySQL host.', null],
            'MYSQL_ATTR_SSL_CA' => ['The private MySQL server requires certificate-verified TLS.', null],
            'REDIS_CLIENT' => ['Live Core uses PhpRedis for queues, cache, locks and Horizon.', 'phpredis'],
            'REDIS_HOST' => ['Live Core requires its allocated remote Redis host.', null],
            'REDIS_USERNAME' => ['Live Core must authenticate with its assigned Redis ACL user.', null],
            'REDIS_PASSWORD' => ['Live Core must authenticate using its protected Redis credential.', null],
            'REDIS_SCHEME' => ['Live Core requires TLS-only Redis transport.', 'tls'],
            'REDIS_TLS_CA' => ['Live Core must trust the provisioned Redis certificate authority.', null],
        ] as $key => [$reason, $expectedValue]) {
            if ($liveRuntime) {
                yield EnvironmentRequirement::required(
                    $key,
                    $reason,
                    expectedValue: $expectedValue,
                );
            } elseif ($key === 'REDIS_TLS_CA') {
                yield EnvironmentRequirement::optional(
                    $key,
                    'Local Redis may use TCP; configure a trusted CA when opting into TLS.',
                );
            } else {
                yield EnvironmentRequirement::defaulted(
                    $key,
                    'Local development may use the standard machine defaults.',
                );
            }
        }

        foreach ([
            'CACHE_PREFIX' => 'Client cache keys must be isolated when infrastructure is shared.',
            'REDIS_PREFIX' => 'Client Redis keys must be isolated when infrastructure is shared.',
            'HORIZON_PREFIX' => 'Client Horizon keys must be isolated when infrastructure is shared.',
        ] as $key => $reason) {
            yield $liveRuntime
                ? EnvironmentRequirement::required($key, $reason)
                : EnvironmentRequirement::optional(
                    $key,
                    'Local/testing may intentionally share developer infrastructure without a per-client namespace; persist this client override only when local isolation is desired.',
                );
        }

        foreach ([
            'SESSION_DOMAIN',
            'PROJECT_STATE_ADMIN_EMAIL',
            'PUBLIC_HUMAN_VERIFICATION_ENABLED',
        ] as $key) {
            yield EnvironmentRequirement::optional(
                $key,
                'This is a client-owned Core override and is only needed when the corresponding optional behavior is intentionally enabled.',
            );
        }

        if (app(HumanVerificationManager::class)->requiresConfiguration()) {
            yield EnvironmentRequirement::required(
                'TURNSTILE_SITE_KEY',
                'Public human verification is required by the selected runtime, so the browser-facing Turnstile site key must be configured for this client environment.',
            );
            yield EnvironmentRequirement::required(
                'TURNSTILE_SECRET_KEY',
                'Public human verification is required by the selected runtime, so the Turnstile server-validation secret must be configured for this client environment.',
            );
        } else {
            yield EnvironmentRequirement::optional(
                'TURNSTILE_SITE_KEY',
                'Configure this client-owned public key when public human verification is enabled.',
            );
            yield EnvironmentRequirement::optional(
                'TURNSTILE_SECRET_KEY',
                'Configure this client-owned secret when public human verification is enabled.',
            );
        }
    }

    public function setupSteps(): iterable
    {
        if (! in_array(app()->environment(), ['staging', 'production'], true)
            || ! app(HumanVerificationManager::class)->requiresConfiguration()
        ) {
            return;
        }

        $disposable = DisposableHumanVerificationScope::current() !== null;

        yield new DeploymentSetupStep(
            key: 'core.turnstile',
            title: 'Cloudflare Turnstile',
            reason: $disposable
                ? 'The reviewed disposable staging scope requires the documented test credentials, not a live provider widget.'
                : 'Public human verification is required by the selected runtime, so the live browser-facing hosts need a Turnstile widget and matching credentials.',
            instructions: $disposable ? [
                'Use only the documented Cloudflare always-pass visible test site key and matching test secret key for the reviewed disposable staging scope.',
                'Do not create a live provider widget or copy real client credentials into this disposable runtime.',
            ] : [
                'Open the client Cloudflare Turnstile account and create or select the widget for this environment.',
                'Authorize the client public browser hostnames that will render protected forms or booking/registration surfaces. Do not add the webhooks host merely because it shares the root domain.',
                'Copy the site key and secret key only after the widget hostnames match this deployment.',
            ],
            environmentKeys: [
                'TURNSTILE_SITE_KEY',
                'TURNSTILE_SECRET_KEY',
            ],
            verification: [
                'Run php artisan setup:validate and confirm the human-verification contributor is clean.',
                $disposable
                    ? 'Complete an authenticated disposable staging browser submission; this does not prove live hostname or action enforcement.'
                    : 'Complete one staging-safe browser submission through a protected public surface.',
            ],
            priority: 20,
        );
    }
}