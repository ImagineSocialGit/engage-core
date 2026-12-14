<?php

namespace Tests\ClientContracts;

use Tests\Support\AssertsWebinarRegistrationConsentContract;
use Tests\Support\SelectedClientContractRoot;
use Tests\TestCase;

final class ClientWebinarRegistrationConsentContentConfigTest extends TestCase
{
    use AssertsWebinarRegistrationConsentContract;

    public function test_selected_client_and_each_series_resolve_renderable_registration_contracts(): void
    {
        $directory = SelectedClientContractRoot::path().'/config/webinars/register';
        $clientPath = $directory.'/content.php';
        $this->assertFileExists($clientPath);
        $clientContent = require $clientPath;
        $this->assertIsArray($clientContent, $clientPath);

        $this->assertRenderableRegistrationContract(
            $this->resolveRegistrationContent($clientContent),
            $clientPath,
        );

        // A client may have no series-specific configuration. Its base
        // contract is still asserted, so this test never becomes assertionless.
        $seriesPaths = glob($directory.'/*/content.php');
        $this->assertIsArray($seriesPaths);

        foreach ($seriesPaths as $seriesPath) {
            $seriesContent = require $seriesPath;
            $this->assertIsArray($seriesContent, $seriesPath);

            $this->assertRenderableRegistrationContract(
                $this->resolveRegistrationContent(
                    $clientContent,
                    $seriesContent,
                    basename(dirname($seriesPath)),
                ),
                $seriesPath,
            );
        }
    }
}
