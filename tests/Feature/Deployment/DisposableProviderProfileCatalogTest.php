<?php

namespace Tests\Feature\Deployment;

use App\Integrations\HumanVerification\Turnstile\TurnstileHumanVerificationProvider as Turnstile;
use App\Modules\Core\Deployment\CoreDeploymentPlanContributor;
use App\Support\Environment\Data\EnvironmentVariableDefinition;
use App\Support\Environment\EnvironmentVariableCatalog;
use App\Support\HumanVerification\DisposableHumanVerificationScope;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class DisposableProviderProfileCatalogTest extends TestCase
{
    public function test_explicit_source_only_catalog_exports_public_fixtures_not_runtime_values(): void
    {
        $process = new Process([
            PHP_BINARY,
            base_path('scripts/list-disposable-provider-profiles.php'),
            '--public-test-fixtures',
        ], base_path(), [
            'APP_ENV' => 'production',
            'TURNSTILE_SITE_KEY' => 'runtime-site-never-export',
            'TURNSTILE_SECRET_KEY' => 'runtime-secret-never-export',
            'STAGING_DISPOSABLE_HUMAN_VERIFICATION_SCOPE' => 'invalid-runtime-scope-never-read',
        ]);
        $process->setTimeout(15);
        $process->mustRun();
        $output = $process->getOutput();
        $catalog = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $catalog['schema']);
        $this->assertTrue($catalog['public_test_fixtures_only']);
        $this->assertSame(CoreDeploymentPlanContributor::disposableProviderProfiles(), $catalog['profiles']);
        $this->assertStringNotContainsString('never-export', $output);
        $this->assertStringNotContainsString('never-read', $output);
        $profiles = array_column($catalog['profiles'], null, 'key');
        $profile = $profiles['core.turnstile.disposable-browser'];
        $this->assertSame('staging', $profile['environment']);
        $this->assertSame(DisposableHumanVerificationScope::ENVIRONMENT_KEY, $profile['scope']['environment_key']);
        $this->assertSame([
            'TURNSTILE_SITE_KEY' => Turnstile::DISPOSABLE_SITE_KEY,
            'TURNSTILE_SECRET_KEY' => Turnstile::DISPOSABLE_SECRET_KEY,
        ], $profile['public_test_inputs']);

        $scope = EnvironmentVariableCatalog::definition($profile['scope']['environment_key']);
        $this->assertSame($profile['owner'], $scope->owner);
        $this->assertSame(EnvironmentVariableDefinition::SCOPE_ROOT, $scope->scope);
        $this->assertFalse($scope->secret);
        foreach ($profile['public_test_inputs'] as $key => $value) {
            $definition = EnvironmentVariableCatalog::definition($key);
            $this->assertSame($profile['owner'], $definition->owner);
            $this->assertSame(EnvironmentVariableDefinition::SCOPE_CLIENT, $definition->scope);
            $this->assertNotSame('', $value);
        }
        $this->assertTrue(EnvironmentVariableCatalog::definition('TURNSTILE_SECRET_KEY')->secret);
    }

    public function test_catalog_requires_explicit_public_fixture_discovery(): void
    {
        $process = new Process([PHP_BINARY, base_path('scripts/list-disposable-provider-profiles.php')], base_path());
        $process->run();
        $this->assertSame(2, $process->getExitCode());
        $this->assertSame('', $process->getOutput());
    }

    public function test_fixture_profile_matches_selected_setup_contract_without_exporting_values_in_plan(): void
    {
        $previousEnvironment = app()->environment();
        try {
            $this->app->instance('env', 'staging');
            config()->set([
                'app.env' => 'staging',
                'human_verification.enabled' => true,
                'staging.disposable_human_verification_scope' => null,
            ]);
            $profile = CoreDeploymentPlanContributor::disposableProviderProfiles()[0];
            $steps = iterator_to_array(app(CoreDeploymentPlanContributor::class)->setupSteps());
            $step = collect($steps)->first(fn ($step) => $step->key === $profile['setup_step']);
            $this->assertNotNull($step);
            $this->assertSame(array_keys($profile['public_test_inputs']), $step->environmentKeys);
            $normal = json_encode($step->toArray(), JSON_THROW_ON_ERROR);
            foreach ($profile['public_test_inputs'] as $value) {
                $this->assertStringNotContainsString($value, $normal);
            }

            config()->set([
                'client.key' => 'fixture-core',
                'staging.runtime_client_key' => 'fixture-core',
                'staging.disposable_human_verification_scope' => 'fixture-core:forms.fixture.staging.example.org',
            ]);
            $steps = iterator_to_array(app(CoreDeploymentPlanContributor::class)->setupSteps());
            $step = collect($steps)->first(fn ($step) => $step->key === $profile['setup_step']);
            $this->assertNotNull($step);
            $this->assertSame(array_keys($profile['public_test_inputs']), $step->environmentKeys);
            $scoped = json_encode($step->toArray(), JSON_THROW_ON_ERROR);
            foreach ($profile['public_test_inputs'] as $value) {
                $this->assertStringNotContainsString($value, $scoped);
            }
        } finally {
            $this->app->instance('env', $previousEnvironment);
        }
    }
}
