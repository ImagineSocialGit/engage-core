<?php

namespace Tests;

use App\Support\Modules\Migrations\MigrationScopeDefinition;
use App\Support\Modules\Migrations\ModuleMigrationPathPolicy;
use App\Support\Modules\Migrations\ModuleMigrationPlanner;
use App\Support\Modules\Migrations\ModuleMigrationRegistry;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    private static ?string $activeMigrationProfile = null;

    /**
     * Create the application with the complete non-vertical module schema,
     * plus any test-selected optional/vertical schema, registered before
     * RefreshDatabase and other test lifecycle traits run. Schema-mutating
     * test classes can opt into a smaller, owner-resolved migration profile.
     *
     * RefreshDatabase's static migrated flag is valid only while the selected
     * migration-path profile stays the same. Changing profiles invalidates that
     * cache once; tests sharing the same profile continue reusing the schema.
     *
     * @return Application
     */
    public function createApplication()
    {
        $app = parent::createApplication();
        $migrator = $app->make(Migrator::class);
        $paths = $app->make(ModuleMigrationPathPolicy::class);
        $registry = $app->make(ModuleMigrationRegistry::class);

        $isolatedModuleKeys = $this->isolatedTestMigrationModuleKeys();
        $migrationPaths = $isolatedModuleKeys === null
            ? $paths->completeTestModulePaths()
            : array_map(
                static fn (MigrationScopeDefinition $scope): string => $scope->path,
                $app->make(ModuleMigrationPlanner::class)->forModules($isolatedModuleKeys)->migrationScopes,
            );

        foreach ($this->additionalTestMigrationModuleKeys() as $moduleKey) {
            $migrationPaths[] = $registry->requireModule($moduleKey)->path;
        }

        $migrationPaths = array_values(array_unique($migrationPaths));

        foreach ($migrationPaths as $path) {
            $migrator->path(
                str_starts_with($path, DIRECTORY_SEPARATOR)
                    ? $path
                    : $app->basePath($path),
            );
        }

        $profile = hash('sha256', implode("\n", $migrationPaths));

        if (self::$activeMigrationProfile !== $profile) {
            RefreshDatabaseState::$migrated = false;
            self::$activeMigrationProfile = $profile;
        }

        return $app;
    }

    /**
     * Opt-in schema profile for tests that deliberately mutate database schema.
     * The platform foundation is still registered at startup. Resolve the
     * selected module dependency closure through the production planner;
     * never substitute a hand-maintained list of tables or migration files.
     * Null retains the complete non-vertical test schema.
     *
     * @return non-empty-list<string>|null
     */
    protected function isolatedTestMigrationModuleKeys(): ?array
    {
        return null;
    }

    /**
     * Optional schema-owning module keys needed by this test class in addition
     * to the complete non-vertical test schema.
     *
     * @return array<int, string>
     */
    protected function additionalTestMigrationModuleKeys(): array
    {
        return [];
    }
}
