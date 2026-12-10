<?php

namespace Tests\Feature\Messaging;

use App\Modules\Broadcasts\Messaging\BroadcastReusableMessageTemplateAuthoringContributor;
use App\Modules\Campaigns\Messaging\AnnualTouchReusableMessageTemplateAuthoringContributor;
use App\Modules\Messaging\Services\MessageComposerFlow;
use App\Modules\Messaging\Services\ReusableMessageTemplateAuthoringGuide;
use App\Modules\Webinars\Messaging\WebinarPostEventReusableMessageTemplateAuthoringContributor;
use App\Support\ModuleIntegrations\Messaging\FlowRoutes\FlowRouteReusableMessageTemplateAuthoringContributor;
use Tests\TestCase;

final class MessageComposerContributionTest extends TestCase
{
    public function test_current_contributors_expose_business_guidance_and_keep_route_uses_contextual(): void
    {
        config()->set('modules.enabled', ['messaging', 'broadcasts', 'campaigns', 'webinars', 'flow_routes']);
        foreach (['email', 'sms'] as $channel) {
            config()->set("messaging.channel_availability.{$channel}.runtime_supported", true);
            config()->set("messaging.channel_availability.{$channel}.purpose_scopes", ['*' => true]);
            foreach (['broadcasts', 'campaigns', 'webinar_registrations', 'route_send_message_points'] as $surface) {
                config()->set("messaging.channel_availability.{$channel}.surfaces.{$surface}", true);
            }
        }
        $this->app->instance(ReusableMessageTemplateAuthoringGuide::class, new ReusableMessageTemplateAuthoringGuide([
            app(BroadcastReusableMessageTemplateAuthoringContributor::class),
            app(AnnualTouchReusableMessageTemplateAuthoringContributor::class),
            app(WebinarPostEventReusableMessageTemplateAuthoringContributor::class),
            app(FlowRouteReusableMessageTemplateAuthoringContributor::class),
        ]));
        $flow = app(MessageComposerFlow::class);
        $contexts = $flow->contextDetails();
        $this->assertEqualsCanonicalizing(['broadcasts', 'campaigns', 'webinars'], array_keys($contexts));
        foreach ($contexts as $key => $details) {
            $this->assertNotEmpty($details['label']);
            $this->assertNotEmpty($details['help']);
            $purposes = $flow->purposes($key);
            $this->assertCount(1, $purposes);
            $purpose = reset($purposes);
            $this->assertNotEmpty($purpose['label']);
            $this->assertNotEmpty($purpose['help']);
            $this->assertEqualsCanonicalizing(['email', 'sms'], array_keys($purpose['channels']));
        }
        $this->assertCount(2, $flow->purposes('flow_routes'));
        $this->assertNotNull($flow->find('flow_routes.transactional.email'));
        config()->set('modules.enabled', ['messaging', 'webinars']);
        $this->assertSame(['webinars'], array_keys($flow->contexts()));
        $this->assertNull($flow->find('flow_routes.transactional.email'));
    }
}