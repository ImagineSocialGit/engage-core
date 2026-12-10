<?php

namespace Tests\Feature\Modules;

use App\Http\Middleware\ForceStagingAccess;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ModuleRouteMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    public function test_disabled_webinar_module_returns_404_for_crm_webinar_routes(): void
    {
        config()->set('modules.enabled', [
            'messaging',
            'inbound_messaging',
            'internal_notifications',
            'tasks',
            'campaigns',
        ]);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->withoutMiddleware(ForceStagingAccess::class)
            ->get(route('crm.webinar-series.index'))
            ->assertNotFound();
    }

    public function test_enabled_webinar_module_allows_crm_webinar_routes(): void
    {
        config()->set('modules.enabled', [
            'messaging',
            'inbound_messaging',
            'internal_notifications',
            'tasks',
            'campaigns',
            'webinars',
        ]);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->withoutMiddleware(ForceStagingAccess::class)
            ->get(route('crm.webinar-series.index'))
            ->assertOk();
    }

    public function test_disabled_message_templates_module_returns_404_for_crm_message_template_routes(): void
    {
        config()->set('modules.enabled', []);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->withoutMiddleware(ForceStagingAccess::class)
            ->get(route('crm.messaging.message-templates.index'))
            ->assertNotFound();
    }

    public function test_enabled_message_templates_module_allows_crm_message_template_routes(): void
    {
        config()->set('modules.enabled', [
            'messaging',
        ]);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->withoutMiddleware(ForceStagingAccess::class)
            ->get(route('crm.messaging.message-templates.index'))
            ->assertOk();
    }

    public function test_disabled_flow_routes_module_returns_404_for_crm_route_binding_routes(): void
    {
        config()->set('modules.enabled', [
            'workflow',
        ]);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->withoutMiddleware(ForceStagingAccess::class)
            ->get(route('crm.flow-routes.bindings.index'))
            ->assertNotFound();
    }

    public function test_enabled_flow_routes_module_allows_crm_route_binding_routes(): void
    {
        config()->set('modules.enabled', [
            'workflow',
            'flow_routes',
        ]);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->withoutMiddleware(ForceStagingAccess::class)
            ->get(route('crm.flow-routes.bindings.index'))
            ->assertOk();
    }

    public function test_disabled_inbound_messaging_module_returns_404_for_sms_webhook(): void
    {
        config()->set('modules.enabled', [
            'messaging',
            'internal_notifications',
            'tasks',
            'campaigns',
            'webinars',
        ]);

        $this->withoutMiddleware(ForceStagingAccess::class);

        $response = $this->post('http://webhooks.'.config('app.root_domain').'/sms/telnyx');

        $response->assertNotFound();
    }
    public function test_disabled_media_module_returns_404_for_crm_media_workspace(): void
    {
        config()->set('modules.enabled', []);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->withoutMiddleware(ForceStagingAccess::class)
            ->get(route('crm.media.index'))
            ->assertNotFound();
    }

    public function test_enabled_media_module_allows_crm_media_workspace(): void
    {
        config()->set('modules.enabled', ['media']);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->withoutMiddleware(ForceStagingAccess::class)
            ->get(route('crm.media.index'))
            ->assertOk();
    }

    public function test_disabled_tasks_module_returns_404_for_crm_task_workspace(): void
    {
        config()->set('modules.enabled', []);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->withoutMiddleware(ForceStagingAccess::class)
            ->get(route('crm.tasks.index'))
            ->assertNotFound();
    }

    public function test_enabled_tasks_module_allows_crm_task_workspace(): void
    {
        config()->set('modules.enabled', [
            'tasks',
        ]);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->withoutMiddleware(ForceStagingAccess::class)
            ->get(route('crm.tasks.index'))
            ->assertOk();
    }

}