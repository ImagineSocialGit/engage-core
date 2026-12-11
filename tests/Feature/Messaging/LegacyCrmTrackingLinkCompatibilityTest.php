<?php

namespace Tests\Feature\Messaging;

use App\Modules\Messaging\Models\ScheduledMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The hostname and path of already delivered signed links are a public contract. */
final class LegacyCrmTrackingLinkCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    private const LEGACY_ORIGIN = 'https://crm.existing.example.test';

    public function createApplication()
    {
        // Routes are registered during bootstrap, not when config is changed later.
        $key = 'CRM_APP_URL';
        $previous = getenv($key);
        $previousEnv = $_ENV[$key] ?? null;
        $previousServer = $_SERVER[$key] ?? null;

        putenv($key.'='.self::LEGACY_ORIGIN);
        $_ENV[$key] = self::LEGACY_ORIGIN;
        $_SERVER[$key] = self::LEGACY_ORIGIN;

        try {
            return parent::createApplication();
        } finally {
            putenv($previous === false ? $key : $key.'='.$previous);
            if ($previousEnv === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $previousEnv;
            }
            if ($previousServer === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $previousServer;
            }
        }
    }

    public function test_already_delivered_legacy_crm_tracking_links_still_redirect(): void
    {
        config()->set('modules.enabled', ['core', 'messaging']);
        config()->set('messaging.cta_tracking.enabled', true);

        $message = ScheduledMessage::factory()->forContact()->create(['send_at' => now()]);
        $destination = 'https://example.test/replay';

        // Construct the historical signed URL independently of today's route generator.
        $unsigned = self::LEGACY_ORIGIN.'/messaging/click/'.$message->getKey().'/replay?'
            .http_build_query(['destination' => $destination], '', '&', PHP_QUERY_RFC3986);
        $legacyUrl = $unsigned.'&signature='.hash_hmac('sha256', $unsigned, (string) config('app.key'));

        $this->assertSame(self::LEGACY_ORIGIN, config('app.crm_url'));
        $this->get($legacyUrl)->assertRedirect($destination);
        $this->get(str_replace('signature=', 'signature=0', $legacyUrl))->assertForbidden();
    }
}
