<?php

namespace Tests\Feature\SourceIntegrity;

use Tests\Support\AssertsPhpRuntimeSourceOutputSafety;
use Tests\TestCase;

final class PhpRuntimeSourceOutputSafetyTest extends TestCase
{
    use AssertsPhpRuntimeSourceOutputSafety;

    public function test_first_party_pure_php_runtime_sources_cannot_emit_bytes_outside_php_tags(): void
    {
        $this->assertRuntimePhpSourceOutputSafety([
            app_path(),
            base_path('bootstrap'),
            base_path('config'),
            base_path('routes'),
        ]);
    }
}
