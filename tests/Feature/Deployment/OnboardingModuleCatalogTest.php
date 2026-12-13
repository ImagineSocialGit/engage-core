<?php

namespace Tests\Feature\Deployment;

use Symfony\Component\Process\Process;
use Tests\TestCase;

class OnboardingModuleCatalogTest extends TestCase
{
    public function test_catalog_reports_the_platform_owned_builtin_modules_and_dependencies(): void
    {
        $process = new Process([PHP_BINARY, base_path('scripts/list-onboarding-modules.php')], base_path());
        $process->setTimeout(15);
        $process->mustRun();
        $catalog = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $catalog['schema']);
        $definitions = require base_path('config/modules.php');
        $actual = array_column($catalog['modules'], null, 'key');
        $this->assertSame(array_keys($definitions['modules']), array_keys($actual));
        foreach ($definitions['modules'] as $key => $definition) {
            $this->assertSame((bool) ($definition['always_on'] ?? false), $actual[$key]['always_on']);
            $this->assertSame(array_values(array_unique($definition['depends_on'] ?? [])), $actual[$key]['depends_on']);
            $this->assertSame($definition['name'], $actual[$key]['name']);
        }
    }
}
