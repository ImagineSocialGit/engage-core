<?php

namespace Tests\Feature\Install;

use App\Models\User;
use App\Modules\Forms\Providers\FormsModuleServiceProvider;
use App\Support\Deployment\DeploymentPlanResolver;
use App\Support\Modules\Migrations\ModuleInstallation;
use App\Support\Modules\Migrations\ModuleMigrationRegistry;
use App\Support\SetupValidation\Contributors\ModuleMigrationsSetupValidationContributor;
use App\Support\SetupValidation\SetupValidationManager;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\Support\UsesSyntheticDeploymentEnvironment;
use Tests\TestCase;

class EngageInstallCommandTest extends TestCase
{
    use UsesSyntheticDeploymentEnvironment;
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropAllTables();
        $this->useSyntheticDeploymentEnvironment();
    }

    public function test_incomplete_deployment_environment_refuses_install_before_database_mutation(): void
    {
        config()->set('modules.enabled', ['tasks']);
        $this->useSyntheticDeploymentEnvironment(
            rootOverrides: ['APP_KEY' => ''],
        );

        $this->assertSame(1, Artisan::call('engage:install', [
            '--modules' => 'tasks',
            '--no-create-user' => true,
        ]));

        $output = Artisan::output();

        $this->assertStringContainsString('Deployment preflight', $output);
        $this->assertStringContainsString(
            'Installation refused because deployment environment requirements are incomplete.',
            $output,
        );
        $this->assertStringContainsString('APP_KEY', $output);
        $this->assertStringContainsString('No database changes were made.', $output);
        $this->assertStringContainsString('php artisan engage:deployment-plan', $output);
        $this->assertFalse(Schema::hasTable('migrations'));
        $this->assertFalse(Schema::hasTable('module_installations'));
        $this->assertSame(1, Artisan::call('engage:install', [
            '--modules' => 'tasks', '--no-create-user' => true, '--installation-only' => true,
        ]));
        $this->assertFalse(Schema::hasTable('migrations'));
    }

    public function test_installation_only_allows_pending_managed_caller_but_not_final_readiness(): void
    {
        config()->set('modules.enabled', ['forms']);
        // The test application has already booted its default modules. Activate
        // the real Forms provider before configuring its selected caller fixture.
        $this->app->register(FormsModuleServiceProvider::class);
        config()->set('client.preset', 'managed_caller_test');
        config()->set('presets.packages.managed_caller_test', [
            'name' => 'Managed caller test',
            'groups' => ['contact_statuses' => ['default'], 'forms' => ['managed_caller_test']],
        ]);
        config()->set('presets.modules.forms.forms', [
            'groups' => ['managed_caller_test' => ['fixture_inquiry']],
            'definitions' => ['fixture_inquiry' => [
                'key' => 'fixture_inquiry', 'name' => 'Fixture inquiry',
                'category' => \App\Modules\Forms\Models\FormDefinition::CATEGORY_INTAKE,
                'is_public' => true,
                'schema' => ['sections' => [[
                    'key' => 'contact', 'label' => 'Contact',
                    'fields' => [['key' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true]],
                ]]],
                'rules' => [], 'layout' => [], 'settings' => ['submit_action' => 'create_submission'], 'meta' => [],
            ]],
        ]);
        $this->app->forgetInstance(\App\Support\Presets\PresetContributionRegistry::class);
        $this->app->forgetInstance(\App\Support\Presets\PresetCompositionResolver::class);
        $key = \App\Support\Deployment\Credentials\CoreCredentialCallerKey::forCaller('forms.external_intake', 'seo', 'test-seo');
        config()->set('forms.external_intake.enabled', true);
        config()->set('forms.external_intake.clients', [
            'test-seo' => [
                'source_platform' => 'seo', 'source_origin' => 'http://test-seo.test',
                'secret_env_key' => $key, 'source' => 'test-seo', 'provider' => 'test-seo',
                'allowed_forms' => ['fixture_inquiry'], 'domains' => ['test-seo.test'],
            ],
        ]);
        $this->useSyntheticDeploymentEnvironment(clientOverrides: ['FORMS_EXTERNAL_INTAKE_ENABLED' => 'true']);
        $this->app->instance(SetupValidationManager::class, new SetupValidationManager([
            app(ModuleMigrationsSetupValidationContributor::class),
            app(\App\Modules\Forms\Validation\FormsSetupValidationContributor::class),
        ]));
        $plan = app(DeploymentPlanResolver::class)->resolve();
        $this->assertContains($key, $plan->pendingManagedCredentialKeys());
        $this->assertTrue($plan->installationReady());
        $this->assertFalse($plan->ready());
        $options = ['--no-create-user' => true];
        $this->assertSame(1, Artisan::call('engage:install', $options), Artisan::output());
        $this->assertFalse(Schema::hasTable('migrations'));
        $this->useSyntheticDeploymentEnvironment(clientOverrides: ['FORMS_EXTERNAL_INTAKE_ENABLED' => 'true', $key => '']);
        $this->assertSame(1, Artisan::call('engage:install', $options + ['--installation-only' => true]));
        $this->assertFalse(Schema::hasTable('migrations'));
        $this->useSyntheticDeploymentEnvironment(clientOverrides: ['FORMS_EXTERNAL_INTAKE_ENABLED' => 'true']);
        $this->assertSame(0, Artisan::call('engage:install', $options + ['--installation-only' => true]), Artisan::output());
        $form = app(\App\Modules\Forms\Services\PublishedFormResolver::class)->require('fixture_inquiry', publicOnly: true);
        $this->assertNotNull($form);
        $this->assertSame(1, Artisan::call('engage:deployment-plan'));
        $this->assertSame(1, Artisan::call('setup:validate'));
        $this->assertSame(0, Artisan::call('engage:deployment-plan', ['--installation' => true]));
        $this->assertSame(0, Artisan::call('setup:validate', ['--installation' => true]));
        // Pending credentials cannot suppress a missing published Form.
        config()->set('forms.external_intake.clients.test-seo.allowed_forms', ['missing_form']);
        $this->assertSame(1, Artisan::call('setup:validate', ['--installation' => true]));
        $this->assertStringContainsString('forms.external_intake.allowed_form_unavailable', Artisan::output());
        config()->set('forms.external_intake.clients.test-seo.allowed_forms', ['fixture_inquiry']);
        $this->useSyntheticDeploymentEnvironment(clientOverrides: ['FORMS_EXTERNAL_INTAKE_ENABLED' => 'true', $key => str_repeat('K', 64)]);
        $this->app->instance(SetupValidationManager::class, new SetupValidationManager([
            app(ModuleMigrationsSetupValidationContributor::class),
            app(\App\Modules\Forms\Validation\FormsSetupValidationContributor::class),
        ]));
        $this->assertSame(0, Artisan::call('engage:deployment-plan'));
        $this->assertSame(0, Artisan::call('setup:validate'));
    }

    public function test_install_builds_platform_and_selected_scheduling_schema_without_location_then_runs_final_stages(): void
    {
        config()->set('modules.enabled', ['scheduling']);
        $this->useMigrationOnlySetupValidation();

        $this->assertFalse(Schema::hasTable('migrations'));

        $this->assertSame(0, Artisan::call('engage:install', [
            '--modules' => 'scheduling',
            '--no-create-user' => true,
        ]));

        $output = Artisan::output();

        $this->assertStringContainsString('Deployment preflight', $output);
        $this->assertStringContainsString('Environment requirements: ready', $output);
        $this->assertStringContainsString('[1/4] Platform migrations', $output);
        $this->assertStringContainsString('[2/4] Module installation', $output);
        $this->assertStringContainsString('[3/4] Preset synchronization', $output);
        $this->assertStringContainsString('[4/4] Setup validation', $output);
        $this->assertStringContainsString('Resolved modules: core, scheduling', $output);
        $this->assertStringContainsString('Preset package [basic] synced.', $output);
        $this->assertStringContainsString('Setup validation passed with no findings.', $output);
        $this->assertStringContainsString('CRM user creation skipped.', $output);
        $this->assertStringContainsString('Engage installation completed successfully.', $output);
        $this->assertStringNotContainsString('location', $output);

        $this->assertTrue(Schema::hasTable('module_installations'));
        $this->assertTrue(Schema::hasTable('contacts'));
        $this->assertTrue(Schema::hasTable('appointments'));
        $this->assertFalse(Schema::hasTable('locations'));
        $this->assertDatabaseHas('module_installations', [
            'module_key' => 'core',
            'status' => ModuleInstallation::STATUS_INSTALLED,
        ]);
        $this->assertDatabaseHas('module_installations', [
            'module_key' => 'scheduling',
            'status' => ModuleInstallation::STATUS_INSTALLED,
        ]);
        $this->assertDatabaseMissing('module_installations', [
            'module_key' => 'location',
        ]);
        $this->assertDatabaseMissing('migrations', [
            'migration' => '2026_04_15_195856_create_locations_table',
        ]);
    }

    public function test_install_without_modules_defaults_to_configured_enabled_schema_scopes(): void
    {
        config()->set('modules.enabled', ['tasks']);
        $this->useMigrationOnlySetupValidation();

        $this->assertSame(0, Artisan::call('engage:install', [
            '--no-create-user' => true,
        ]));

        $output = Artisan::output();

        $this->assertStringContainsString('Requested modules: core, tasks', $output);
        $this->assertStringContainsString('Resolved modules: core, tasks', $output);
        $this->assertDatabaseHas('module_installations', [
            'module_key' => 'core',
            'status' => ModuleInstallation::STATUS_INSTALLED,
        ]);
        $this->assertDatabaseHas('module_installations', [
            'module_key' => 'tasks',
            'status' => ModuleInstallation::STATUS_INSTALLED,
        ]);
        $this->assertDatabaseMissing('module_installations', [
            'module_key' => 'scheduling',
        ]);
        $this->assertFalse(Schema::hasTable('appointments'));
    }

    public function test_explicit_selection_rejects_omitted_configured_schema_before_database_mutation(): void
    {
        config()->set('modules.enabled', [
            'tasks',
            'scheduling',
        ]);

        $this->assertSame(1, Artisan::call('engage:install', [
            '--modules' => 'scheduling',
            '--no-create-user' => true,
        ]));

        $this->assertStringContainsString(
            'Installer module selection does not cover configured enabled schema scopes: [tasks].',
            Artisan::output(),
        );
        $this->assertFalse(Schema::hasTable('migrations'));
        $this->assertFalse(Schema::hasTable('module_installations'));
    }

    public function test_preset_failure_stops_before_validation_and_same_install_command_can_be_rerun(): void
    {
        config()->set('modules.enabled', ['scheduling']);
        $this->useMigrationOnlySetupValidation();

        $this->assertSame(1, Artisan::call('engage:install', [
            '--modules' => 'scheduling',
            '--preset' => 'missing_package',
            '--no-create-user' => true,
        ]));

        $failedOutput = Artisan::output();

        $this->assertStringContainsString(
            'Engage installation failed during [preset synchronization].',
            $failedOutput,
        );
        $this->assertStringNotContainsString('[4/4] Setup validation', $failedOutput);
        $this->assertDatabaseHas('module_installations', [
            'module_key' => 'core',
            'status' => ModuleInstallation::STATUS_INSTALLED,
        ]);
        $this->assertDatabaseHas('module_installations', [
            'module_key' => 'scheduling',
            'status' => ModuleInstallation::STATUS_INSTALLED,
        ]);

        $migrationCountBeforeRetry = DB::table('migrations')->count();

        $this->assertSame(0, Artisan::call('engage:install', [
            '--modules' => 'scheduling',
            '--preset' => 'basic',
            '--no-create-user' => true,
        ]));

        $this->assertStringContainsString(
            'Engage installation completed successfully.',
            Artisan::output(),
        );
        $this->assertSame(
            $migrationCountBeforeRetry,
            DB::table('migrations')->count(),
        );
    }

    public function test_failed_partial_platform_migration_is_cleaned_up_and_same_install_command_can_be_rerun(): void
    {
        config()->set('modules.enabled', ['tasks']);
        $this->useMigrationOnlySetupValidation();

        $scope = app(ModuleMigrationRegistry::class)->platform();
        $filename = '2099_01_01_000090_test_interrupted_platform_install_recovery.php';
        $migrationPath = base_path($scope->path.'/'.$filename);
        $markerPath = storage_path(
            'framework/testing/interrupted-platform-install-recovery-ready',
        );
        $table = 'interrupted_platform_install_recovery';

        File::ensureDirectoryExists(dirname($markerPath));
        File::delete([$migrationPath, $markerPath]);
        File::put(
            $migrationPath,
            $this->interruptedInstallMigrationSource($table, $markerPath),
        );

        try {
            $this->assertSame(1, Artisan::call('engage:install', [
                '--modules' => 'tasks',
                '--no-create-user' => true,
            ]));

            $this->assertFalse(Schema::hasTable($table));
            $this->assertDatabaseMissing('migrations', [
                'migration' => pathinfo($filename, PATHINFO_FILENAME),
            ]);
            $this->assertSame(0, ModuleInstallation::query()->count());

            File::put($markerPath, 'ready');

            $this->assertSame(0, Artisan::call('engage:install', [
                '--modules' => 'tasks',
                '--no-create-user' => true,
            ]));

            $this->assertTrue(Schema::hasTable($table));
            $this->assertDatabaseHas('migrations', [
                'migration' => pathinfo($filename, PATHINFO_FILENAME),
            ]);
            $this->assertDatabaseHas('module_installations', [
                'module_key' => 'core',
                'status' => ModuleInstallation::STATUS_INSTALLED,
            ]);
            $this->assertDatabaseHas('module_installations', [
                'module_key' => 'tasks',
                'status' => ModuleInstallation::STATUS_INSTALLED,
            ]);
        } finally {
            File::delete([$migrationPath, $markerPath]);
        }
    }

    public function test_failed_partial_module_migration_is_cleaned_up_and_same_install_command_can_be_rerun(): void
    {
        config()->set('modules.enabled', ['tasks']);
        $this->useMigrationOnlySetupValidation();

        $scope = app(ModuleMigrationRegistry::class)->requireModule('core');
        $filename = '2099_01_01_000091_test_interrupted_module_install_recovery.php';
        $migrationPath = base_path($scope->path.'/'.$filename);
        $markerPath = storage_path(
            'framework/testing/interrupted-module-install-recovery-ready',
        );
        $table = 'interrupted_module_install_recovery';

        File::ensureDirectoryExists(dirname($markerPath));
        File::delete([$migrationPath, $markerPath]);
        File::put(
            $migrationPath,
            $this->interruptedInstallMigrationSource($table, $markerPath),
        );

        try {
            $this->assertSame(1, Artisan::call('engage:install', [
                '--modules' => 'tasks',
                '--no-create-user' => true,
            ]));

            $this->assertFalse(Schema::hasTable($table));
            $this->assertDatabaseMissing('migrations', [
                'migration' => pathinfo($filename, PATHINFO_FILENAME),
            ]);
            $this->assertDatabaseHas('module_installations', [
                'module_key' => 'core',
                'status' => ModuleInstallation::STATUS_FAILED,
            ]);
            $this->assertDatabaseMissing('module_installations', [
                'module_key' => 'tasks',
            ]);

            File::put($markerPath, 'ready');

            $this->assertSame(0, Artisan::call('engage:install', [
                '--modules' => 'tasks',
                '--no-create-user' => true,
            ]));

            $this->assertTrue(Schema::hasTable($table));
            $this->assertDatabaseHas('migrations', [
                'migration' => pathinfo($filename, PATHINFO_FILENAME),
            ]);
            $this->assertDatabaseHas('module_installations', [
                'module_key' => 'core',
                'status' => ModuleInstallation::STATUS_INSTALLED,
            ]);
            $this->assertDatabaseHas('module_installations', [
                'module_key' => 'tasks',
                'status' => ModuleInstallation::STATUS_INSTALLED,
            ]);
        } finally {
            File::delete([$migrationPath, $markerPath]);
        }
    }

    public function test_install_can_create_the_initial_user_without_internal_notifications(): void
    {
        config()->set('modules.enabled', ['tasks']);
        $this->useMigrationOnlySetupValidation();

        $this->artisan('engage:install', [
            '--modules' => 'tasks',
            '--create-user' => true,
        ])
            ->expectsQuestion('Name', 'Install Admin')
            ->expectsQuestion('Email', 'INSTALL.ADMIN@example.com')
            ->expectsQuestion('Password', 'password')
            ->expectsQuestion('Confirm password', 'password')
            ->expectsConfirmation('Try again?', 'yes')
            ->expectsQuestion('Password', 'Install-Test-Password-42!')
            ->expectsQuestion('Confirm password', 'Install-Test-Password-42!')
            ->assertExitCode(0);

        $user = User::query()
            ->where('email', 'install.admin@example.com')
            ->sole();

        $this->assertSame('Install Admin', $user->name);
        $this->assertTrue(Hash::check(
            'Install-Test-Password-42!',
            $user->password,
        ));
        $this->assertFalse(Schema::hasTable('team_members'));
    }

    public function test_default_local_login_is_rejected_before_nonlocal_installation_mutates_schema(): void
    {
        $this->assertSame(1, Artisan::call('engage:install', ['--local-default-user' => true]));
        $this->assertFalse(Schema::hasTable('users'));
        $this->assertFalse(Schema::hasTable('migrations'));
    }

    public function test_local_install_creates_the_standard_login_without_interactive_input(): void
    {
        config()->set('modules.enabled', ['tasks']);
        $this->useMigrationOnlySetupValidation();
        $this->app->instance('env', 'local');
        config()->set('app.env', 'local');
        $this->useSyntheticDeploymentEnvironment(rootOverrides: ['APP_ENV' => 'local']);

        $this->assertSame(0, Artisan::call('engage:install', [
            '--modules' => 'tasks',
            '--installation-only' => true,
            '--local-default-user' => true,
        ]), Artisan::output());

        $user = User::query()->where('email', \App\Support\Users\CrmUserManager::LOCAL_DEFAULT_EMAIL)->sole();
        $this->assertTrue(Hash::check('password', $user->password));
    }

    public function test_mutually_exclusive_user_options_fail_before_database_mutation(): void
    {
        config()->set('modules.enabled', ['tasks']);

        $this->assertSame(1, Artisan::call('engage:install', [
            '--create-user' => true,
            '--no-create-user' => true,
        ]));

        $this->assertStringContainsString(
            'Installer options --create-user and --no-create-user are mutually exclusive.',
            Artisan::output(),
        );
        $this->assertFalse(Schema::hasTable('migrations'));
        $this->assertFalse(Schema::hasTable('users'));
    }

    protected function tearDown(): void
    {
        /*
        * This test class deliberately destroys and reconstructs the schema
        * outside RefreshDatabase. Ensure the next RefreshDatabase test does
        * not mistake whatever schema this test left behind for the complete
        * migrated test schema.
        */
        RefreshDatabaseState::$migrated = false;

        parent::tearDown();
    }

    private function interruptedInstallMigrationSource(
        string $table,
        string $markerPath,
    ): string {
        $tableLiteral = var_export($table, true);
        $markerLiteral = var_export($markerPath, true);

        return <<<PHP
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create({$tableLiteral}, function (Blueprint \$table): void {
            \$table->id();
        });

        if (! is_file({$markerLiteral})) {
            throw new \RuntimeException('Intentional interrupted install migration failure.');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists({$tableLiteral});
    }
};
PHP;
    }

    private function useMigrationOnlySetupValidation(): void
    {
        $this->app->instance(
            SetupValidationManager::class,
            new SetupValidationManager([
                app(ModuleMigrationsSetupValidationContributor::class),
            ]),
        );
    }
}