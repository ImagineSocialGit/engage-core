<?php

namespace Tests\Feature\Clients;

use App\Support\Deployment\Credentials\CoreCredentialCallerKey;
use App\Support\Deployment\Credentials\CoreInternalCallerRegistry;
use App\Support\HumanVerification\DisposableHumanVerificationScope;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** Real non-testing Laravel subprocesses; no live client, database or provider credentials. */
final class ClientRuntimeInspectionTest extends TestCase
{
    private const CLIENT = 'runtime-fixture-core';

    private const CALLER = 'runtime-fixture-seo';

    private const ORIGIN = 'http://runtime-fixture-seo.test';

    private const SECRET = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const ROOT_ENV = <<<'ENV'
APP_ENV=local
APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=
CLIENT_KEY=runtime-fixture-core
APP_DEBUG=false
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=1
CACHE_STORE=array
SESSION_DRIVER=array
QUEUE_CONNECTION=sync
LOG_CHANNEL=stderr
ENV;

    private const CLIENT_ENV = <<<'ENV'
ROOT_DOMAIN=engagecore.test
APP_URL=http://engagecore.test
CRM_APP_URL=http://crm.engagecore.test
DB_DATABASE=runtime_fixture_local
DB_USERNAME=runtime_fixture_local
DB_PASSWORD=fixture_database_password_never_print
ENV;

    private string $root;

    private string $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->source = dirname(__DIR__, 3);
        $this->root = sys_get_temp_dir().'/engage-runtime-inspection-'.bin2hex(random_bytes(12));
        self::assertTrue(mkdir($this->root, 0700));
        $fs = new Filesystem();
        foreach (['app', 'database', 'resources', 'routes', 'vendor', 'public'] as $path) {
            self::assertTrue(symlink($this->source.'/'.$path, $this->root.'/'.$path));
        }
        foreach (['bootstrap/cache', 'scripts', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs', 'client/'.self::CLIENT.'/config'] as $path) {
            $fs->ensureDirectoryExists($this->root.'/'.$path, 0700);
        }
        self::assertTrue($fs->copyDirectory($this->source.'/config', $this->root.'/config'));
        foreach (['bootstrap/app.php', 'bootstrap/providers.php', 'artisan', 'composer.json', 'scripts/inspect-client-runtime.php'] as $path) {
            self::assertTrue(copy($this->source.'/'.$path, $this->root.'/'.$path));
        }
        $this->write('.env', self::ROOT_ENV."\n");
        $this->writeClient(self::CLIENT_ENV."\n");
        $this->write('client/'.self::CLIENT.'/config/client.php', '<?php return '.var_export(['key' => self::CLIENT, 'name' => 'Runtime fixture'], true).';');
        $this->write('client/'.self::CLIENT.'/config/forms.php', '<?php return '.var_export([
            'external_intake' => ['authorized_callers' => [self::CALLER => [
                'source_platform' => 'seo', 'source_origin' => self::ORIGIN,
                'source' => self::CALLER, 'provider' => self::CALLER,
                'allowed_forms' => ['fixture_inquiry'], 'domains' => ['runtime-fixture-seo.test'],
            ]]],
        ], true).';');
    }

    protected function tearDown(): void
    {
        if (isset($this->root)) {
            (new Filesystem())->deleteDirectory($this->root);
        }
        parent::tearDown();
    }

    public static function capabilityCombinations(): iterable
    {
        $package = getenv('ENGAGE_TEST_DONATIONS_PACKAGE_ROOT');
        // Core's ordinary test suite never depends on an external checkout.
        // The explicitly requested package matrix uses actual package source.
        if ($package === false || $package === '') {
            yield 'core only' => [false, false, null];
            yield 'forms only' => [true, false, null];
            return;
        }
        yield 'installed but neither selected' => [false, false, $package];
        yield 'forms only' => [true, false, $package];
        yield 'donations only' => [false, true, $package];
        yield 'both selected' => [true, true, $package];
    }

    #[DataProvider('capabilityCombinations')]
    public function test_real_runtime_accepts_fresh_pending_and_delivered_client_environment(bool $forms, bool $donations, ?string $package): void
    {
        $this->selectModules($forms, $donations, $package);
        $this->assertContext();
        $registry = CoreInternalCallerRegistry::decode(null, self::CLIENT, 'local');
        $keys = [];
        foreach (['forms.external_intake' => $forms, 'donations.external_checkout' => $donations] as $purpose => $enabled) {
            if ($enabled) {
                $registry = $registry->withCaller($purpose, 'seo', self::CALLER, self::ORIGIN);
                $keys[] = CoreCredentialCallerKey::forCaller($purpose, 'seo', self::CALLER);
            }
        }
        $pending = self::CLIENT_ENV."\n".CoreInternalCallerRegistry::ENVIRONMENT_KEY.'='.$registry->encode()."\n";
        $this->writeClient($pending);
        $this->assertContext();
        $this->assertManagedCredentialPlan($keys, 'missing');
        $this->assertSuccessful($this->runProcess(['artisan', 'engage:environment:sync', '--write-missing']));
        self::assertSame($pending, file_get_contents($this->clientEnvPath()));
        foreach ($keys as $key) {
            foreach (['', 'invalid-signing-material'] as $value) {
                $this->writeClient($pending.$key.'='.$value."\n");
                $plan = $this->runProcess(['artisan', 'engage:deployment-plan', '--installation', '--json']);
                self::assertSame(1, $plan->getExitCode());
                $report = json_decode($plan->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                self::assertFalse($report['installation_ready']);
                self::assertFalse($report['ready']);
                $requirements = array_column($report['environment_requirements'], null, 'key');
                self::assertSame('invalid', $requirements[$key]['status']);
                self::assertStringNotContainsString('invalid-signing-material', $plan->getOutput().$plan->getErrorOutput());
            }
        }
        $delivered = $pending;
        foreach ($keys as $key) {
            self::assertNotNull($key);
            $delivered .= $key.'='.self::SECRET."\n";
        }
        $this->writeClient($delivered);
        $this->assertContext();
        $this->assertContext(); // Fresh-process retry, not an in-memory shortcut.
        $this->assertOwnersAndCredentials($keys);
        $this->assertManagedCredentialPlan($keys, 'ready');

        // Use the real Artisan cache builder and exercise the same probe again.
        $this->assertSuccessful($this->runProcess(['artisan', 'config:cache']));
        $this->assertContext();
        $this->assertOwnersAndCredentials($keys);
        $this->assertManagedCredentialPlan($keys, 'ready');
        self::assertSame($delivered, file_get_contents($this->clientEnvPath()));
        self::assertSame(self::ROOT_ENV."\n", file_get_contents($this->root.'/.env'));

        $this->writeClient($delivered."UNOWNED_RUNTIME_FIXTURE_KEY=".self::SECRET."\n");
        $this->assertRejected('UNOWNED_RUNTIME_FIXTURE_KEY'); // Cached runtime must still validate ownership.
    }

    public function test_unknown_and_root_owned_values_and_unselected_caller_keys_are_rejected(): void
    {
        $this->selectModules(false, false, null);
        foreach (['APP_KEY', DisposableHumanVerificationScope::ENVIRONMENT_KEY, 'UNOWNED_RUNTIME_FIXTURE_KEY', CoreCredentialCallerKey::forCaller('forms.external_intake', 'seo', self::CALLER)] as $key) {
            $this->writeClient(self::CLIENT_ENV."\n".$key.'='.self::SECRET."\n");
            $this->assertRejected($key);
        }
    }

    public function test_cached_selection_drift_and_malformed_root_are_not_accepted(): void
    {
        $this->selectModules(true, false, null);
        $this->assertSuccessful($this->runProcess(['artisan', 'config:cache']));
        $this->write('.env', str_replace(self::CLIENT, 'different-client', self::ROOT_ENV)."\n");
        $probe = $this->runProcess(['scripts/inspect-client-runtime.php', '--check']);
        self::assertSame(1, $probe->getExitCode());
        self::assertStringNotContainsString('CLIENT ENV OK', $probe->getOutput());

        $this->write('.env', self::ROOT_ENV."\nAPP_NAME=bad unquoted ".self::SECRET."\n");
        $probe = $this->runProcess(['scripts/inspect-client-runtime.php', '--check']);
        self::assertSame(2, $probe->getExitCode());
        self::assertStringContainsString('ROOT_ENV_PARSE_ERROR', $probe->getErrorOutput());
        self::assertStringNotContainsString(self::SECRET, $probe->getOutput().$probe->getErrorOutput());
    }

    public function test_launch_validation_and_read_only_audit_use_actual_runtime_contract(): void
    {
        $this->selectModules(true, false, null);
        $registry = CoreInternalCallerRegistry::decode(null, self::CLIENT, 'local')
            ->withCaller('forms.external_intake', 'seo', self::CALLER, self::ORIGIN);
        $pending = self::CLIENT_ENV."\n".CoreInternalCallerRegistry::ENVIRONMENT_KEY.'='.$registry->encode()."\n";
        $this->writeClient($pending);
        $shell = <<<'BASH'
set -euo pipefail
APP_PATH=$1
PHP_BIN=$2
note() { :; }
fail() { echo "$*" >&2; exit 1; }
source "$3/scripts/operations/lib/launch_environment.sh"
source "$3/scripts/operations/lib/launch_audit.sh"
audit_reset
AUDIT_APP_COMMANDS_AVAILABLE=true
AUDIT_CHECKOUT_ACTIVE=true
if [[ "$4" == check ]]; then
    validate_client_env_contract
else
    audit_client_environment_contract
    [[ "$AUDIT_APP_BOOTSTRAP_READY" == true ]]
fi
BASH;
        foreach (['check', 'audit'] as $mode) {
            $this->assertSuccessful($this->shell($shell, $mode));
        }
        $this->writeClient($pending.'UNOWNED_RUNTIME_FIXTURE_KEY='.self::SECRET."\n");
        foreach (['check', 'audit'] as $mode) {
            $probe = $this->shell($shell, $mode);
            self::assertSame(1, $probe->getExitCode());
            self::assertStringNotContainsString(self::SECRET, $probe->getOutput().$probe->getErrorOutput());
        }
    }

    private function selectModules(bool $forms, bool $donations, ?string $package): void
    {
        $enabled = ['tasks', 'workflow'];
        if ($forms) {
            $enabled[] = 'forms';
        }
        if ($donations) {
            $enabled[] = 'donations';
        }
        $this->write('client/'.self::CLIENT.'/config/modules.php', '<?php return '.var_export(['enabled' => $enabled], true).';');
        if ($package === null) {
            return;
        }
        $package = realpath($package);
        self::assertNotFalse($package, 'Explicit Donations package checkout must exist.');
        $descriptor = json_decode(file_get_contents($package.'/engage-package.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('imagine-social/engage-donations', $descriptor['name']);
        $client = 'client/'.self::CLIENT;
        (new Filesystem())->ensureDirectoryExists($this->root.'/'.$client.'/vendor/imagine-social', 0700);
        self::assertTrue(symlink($package, $this->root.'/'.$client.'/vendor/imagine-social/engage-donations'));
        // Host Composer autoloader plus the real optional package's PSR-4 map.
        // No second framework, no package installation or provider stubs.
        $this->write($client.'/vendor/autoload.php', <<<'AUTOLOAD'
<?php
$loader = new \Composer\Autoload\ClassLoader();
$loader->addPsr4('ImagineSocial\\EngageDonations\\', __DIR__.'/imagine-social/engage-donations/src');
$loader->register();
AUTOLOAD);
        $this->write($client.'/config/client_packages.php', '<?php return [\'modules\' => [\'donations\' => \\ImagineSocial\\EngageDonations\\DonationsPackage::moduleDefinition()], \'migrations\' => [\'donations\' => \\ImagineSocial\\EngageDonations\\DonationsPackage::migrationScope()], \'environment\' => '.var_export($descriptor['environment'], true).'];');
    }

    /** @param list<string> $keys */
    private function assertManagedCredentialPlan(array $keys, string $status): void
    {
        sort($keys);
        $pending = $status === 'missing' ? $keys : [];
        $strict = $this->runProcess(['artisan', 'engage:deployment-plan', '--json']);
        $install = $this->runProcess(['artisan', 'engage:deployment-plan', '--installation', '--json']);
        self::assertSame($pending === [] ? 0 : 1, $strict->getExitCode(), $strict->getOutput().$strict->getErrorOutput());
        $this->assertSuccessful($install);
        $report = json_decode($install->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(json_decode($strict->getOutput(), true, flags: JSON_THROW_ON_ERROR), $report);
        self::assertTrue($report['installation_ready']);
        self::assertSame($pending === [], $report['ready']);
        self::assertSame($pending, $report['pending_managed_credentials']);
        $requirements = array_column($report['environment_requirements'], null, 'key');
        $managed = [];
        foreach ($requirements as $key => $requirement) {
            if ($requirement['provisioned_after_installation']) {
                $managed[] = $key;
                self::assertSame('required', $requirement['requirement']);
                self::assertSame($status, $requirement['status']);
            }
        }
        sort($managed);
        self::assertSame($keys, $managed);
        self::assertStringNotContainsString(self::SECRET, $install->getOutput().$install->getErrorOutput());
    }

    /** @param list<string> $keys */
    private function assertOwnersAndCredentials(array $keys): void
    {
        // Compare within a real booted process; never emit credential material.
        $code = <<<'CODE'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$expected = array_slice($argv, 1);
$observed = [];
foreach (app()->tagged(\App\Support\Deployment\Credentials\CoreCredentialRuntimeContributor::TAG) as $contributor) {
    foreach ($contributor->runtimeBindings() as $binding) {
        $key = $binding->secretEnvironmentKey;
        $definition = \App\Support\Environment\EnvironmentVariableCatalog::definition($key);
        if (!$definition->secret || $definition->scope !== 'client'
            || $definition->owner !== $binding->owner
            || env($key) !== str_repeat('a', 64)
            || $binding->resolveSecret() !== str_repeat('a', 64)) {
            exit(1);
        }
        $observed[] = $key;
    }
}
sort($expected);
sort($observed);
if ($expected !== $observed) {
    exit(1);
}
CODE;
        $this->assertSuccessful($this->runProcess(['-r', $code, ...$keys]));
    }

    private function assertContext(): void
    {
        $probe = $this->runProcess(['scripts/inspect-client-runtime.php', '--context']);
        $this->assertSuccessful($probe);
        self::assertSame([
            '__CLIENT_KEY__='.self::CLIENT,
            '__ROOT_DOMAIN__=engagecore.test',
            '__APP_URL__=http://engagecore.test',
            '__CRM_APP_URL__=http://crm.engagecore.test',
            '__DB_DATABASE__=runtime_fixture_local',
            '__DB_USERNAME__=runtime_fixture_local',
        ], explode("\n", trim($probe->getOutput())));
        self::assertStringNotContainsString(self::SECRET, $probe->getErrorOutput());
        self::assertStringNotContainsString('fixture_database_password_never_print', $probe->getErrorOutput());
    }

    private function assertRejected(string $key): void
    {
        $probe = $this->runProcess(['scripts/inspect-client-runtime.php', '--check']);
        self::assertSame(1, $probe->getExitCode());
        self::assertStringContainsString($key, $probe->getErrorOutput());
        self::assertSame('', $probe->getOutput());
        self::assertStringNotContainsString(self::SECRET, $probe->getErrorOutput());
    }

    private function assertSuccessful(Process $process): void
    {
        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
    }

    private function write(string $path, string $contents): void
    {
        self::assertNotFalse(file_put_contents($this->root.'/'.$path, $contents));
        self::assertTrue(chmod($this->root.'/'.$path, 0600));
    }

    private function clientEnvPath(): string
    {
        return $this->root.'/client/'.self::CLIENT.'/.env';
    }

    private function writeClient(string $contents): void
    {
        $this->write('client/'.self::CLIENT.'/.env', $contents);
    }

    private function runProcess(array $arguments): Process
    {
        // Explicitly discard PHPUnit's APP_ENV=testing and all inherited
        // workstation credentials/cache overrides. Only synthetic files apply.
        $process = new Process(['env', '-i', 'PATH=/usr/bin:/bin', PHP_BINARY, ...$arguments], $this->root, timeout: 30);
        $process->run();

        return $process;
    }

    private function shell(string $code, string $mode): Process
    {
        $process = new Process(['env', '-i', 'PATH=/usr/bin:/bin', 'bash', '-c', $code, 'fixture', $this->root, PHP_BINARY, $this->source, $mode], $this->root, timeout: 30);
        $process->run();

        return $process;
    }
}
