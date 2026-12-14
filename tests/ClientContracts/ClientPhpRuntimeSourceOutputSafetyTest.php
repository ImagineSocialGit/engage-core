<?php

namespace Tests\ClientContracts;

use Tests\Support\AssertsPhpRuntimeSourceOutputSafety;
use Tests\Support\SelectedClientContractRoot;
use Tests\TestCase;

final class ClientPhpRuntimeSourceOutputSafetyTest extends TestCase
{
    use AssertsPhpRuntimeSourceOutputSafety;

    public function test_selected_client_pure_php_runtime_sources_cannot_emit_bytes_outside_php_tags(): void
    {
        $this->assertRuntimePhpSourceOutputSafety([SelectedClientContractRoot::path()]);
    }
}
