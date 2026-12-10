<?php

namespace Tests\Feature\Messaging;

use App\Models\User;
use App\Modules\Messaging\Contracts\ReusableMessageTemplateAuthoringOptionContributor;
use App\Modules\Messaging\Data\ReusableMessageTemplateAuthoringContext;
use App\Modules\Messaging\Data\ReusableMessageTemplateAuthoringOption;
use App\Modules\Messaging\Models\MessageComposerDraft;
use App\Modules\Messaging\Models\MessageTemplate;
use App\Modules\Messaging\Models\MessageTemplatePreset;
use App\Modules\Messaging\Models\ScheduledMessage;
use App\Modules\Messaging\Payloads\EmailPayload;
use App\Modules\Messaging\Payloads\SmsPayload;
use App\Modules\Messaging\Services\ReusableMessageTemplateAuthoringGuide;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class MessageComposerDraftTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config()->set('modules.enabled', ['messaging', 'broadcasts', 'webinars']);
        config()->set('messaging.channel_availability.email.surfaces.route_send_message_points', true);
        config()->set('messaging.channel_availability.sms.surfaces.route_send_message_points', true);
        config()->set('messaging.channel_availability.email.runtime_supported', true);
        config()->set('messaging.channel_availability.sms.runtime_supported', true);
        config()->set('messaging.channel_availability.email.purpose_scopes', ['*' => true]);
        config()->set('messaging.channel_availability.sms.purpose_scopes', ['*' => true]);

        $this->app->instance(ReusableMessageTemplateAuthoringGuide::class, new ReusableMessageTemplateAuthoringGuide([
            new class implements ReusableMessageTemplateAuthoringOptionContributor {
                public function options(): iterable
                {
                    foreach ([['broadcasts', 'email'], ['broadcasts', 'sms'], ['webinars', 'email']] as [$module, $channel]) {
                        yield new ReusableMessageTemplateAuthoringOption(
                            key: "{$module}.test.{$channel}",
                            label: ucfirst($module).' '.strtoupper($channel),
                            description: 'Test registered use.',
                            channel: $channel,
                            context: new ReusableMessageTemplateAuthoringContext(
                                contextKey: $module,
                                purpose: 'marketing',
                                scope: 'general',
                                dispatchKey: 'flow_route_send_message',
                                messageType: 'test_message',
                                payloadClass: $channel === 'email' ? EmailPayload::class : SmsPayload::class,
                                queue: 'marketing',
                                moduleKey: $module,
                                moduleLabel: ucfirst($module),
                                surface: 'route_send_message_points',
                                groupKey: "{$module}:test:{$channel}",
                                groupLabel: 'Test messages',
                                usageType: 'test_reuse',
                            ),
                        );
                    }
                }
            },
        ]));
    }

    public function test_panel_navigation_saves_incomplete_copy_and_publishes_once_through_existing_action(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $templateCount = MessageTemplate::query()->count();
        $scheduledCount = ScheduledMessage::query()->count();
        $draft = $this->start();

        $this->get(route('crm.messaging.composer.show', $draft->getKey()))
            ->assertOk()->assertViewHas('panel', 'context');
        $this->move($draft, 'next', ['related_to' => 'broadcasts']);
        $this->assertSame('setup', $draft->panel);
        $this->get(route('crm.messaging.composer.show', $draft->getKey()))
            ->assertViewHas('options', fn (array $options): bool => array_column($options, 'key') === ['broadcasts.test.email', 'broadcasts.test.sms']);

        $this->move($draft, 'next', ['authoring_option' => 'broadcasts.test.email']);
        $this->assertSame('content', $draft->panel);
        $this->move($draft, 'save', ['name' => 'Quarterly update', 'body' => 'Partial copy']);
        $this->assertSame('content', $draft->panel);
        $this->assertSame('Partial copy', $draft->body);
        $this->assertSame($templateCount, MessageTemplate::query()->count());
        $this->assertSame($scheduledCount, ScheduledMessage::query()->count());

        $this->get(route('crm.messaging.composer.index'))
            ->assertOk()->assertViewHas('drafts', fn ($drafts): bool => $drafts->getCollection()->contains('id', $draft->getKey()));
        $this->get(route('crm.messaging.composer.show', $draft->getKey()))
            ->assertViewHas('draft', fn (MessageComposerDraft $saved): bool => $saved->body === 'Partial copy');

        $this->move($draft, 'back', ['name' => 'Quarterly update', 'body' => 'Copy retained']);
        $this->assertSame('setup', $draft->panel);
        $this->move($draft, 'next', ['authoring_option' => 'broadcasts.test.email']);
        $this->assertSame('Copy retained', $draft->body);
        $this->move($draft, 'next', ['name' => 'Quarterly update', 'subject' => 'Hello', 'body' => 'New copy']);
        $this->assertSame('review', $draft->panel);
        $this->get(route('crm.messaging.composer.show', $draft->getKey()))
            ->assertOk()->assertViewHas('panel', 'review');

        $publish = ['revision' => $draft->revision, 'panel' => 'review', 'intent' => 'publish'];
        $this->patch(route('crm.messaging.composer.update', $draft->getKey()), $publish)->assertRedirect();
        $this->assertNull($draft->fresh());
        $preset = MessageTemplatePreset::query()->where('name', 'Quarterly update')->sole();
        $template = MessageTemplate::query()->where('key', $preset->key)->sole();
        $this->assertSame(['subject' => 'Hello', 'body' => 'New copy'], $template->currentPayload());
        $this->assertSame(1, $template->versions()->count());
        $this->assertSame($user->getKey(), $template->currentVersion->created_by);
        $this->assertSame($scheduledCount, ScheduledMessage::query()->count());
        $this->patch(route('crm.messaging.composer.update', $draft->getKey()), $publish)->assertNotFound();
        $this->assertSame($templateCount + 1, MessageTemplate::query()->count());
    }

    public function test_contextual_launch_skips_known_setup_and_rejects_stale_or_forged_transitions(): void
    {
        $this->actingAs(User::factory()->create());
        $draft = $this->start(['use' => 'webinars.test.email']);
        $this->assertSame('content', $draft->panel);
        $this->assertSame('webinars', $draft->related_to);
        $this->assertSame('webinars.test.email', $draft->authoring_option);

        $url = route('crm.messaging.composer.update', $draft->getKey());
        $this->patch($url, ['revision' => $draft->revision, 'panel' => 'review', 'intent' => 'publish'])->assertStatus(409);
        $this->patch($url, ['revision' => $draft->revision, 'panel' => 'content', 'intent' => 'publish'])->assertStatus(422);
        $this->from(route('crm.messaging.composer.show', $draft->getKey()))
            ->patch($url, ['revision' => $draft->revision, 'panel' => 'content', 'intent' => 'next', 'name' => 'Incomplete'])
            ->assertSessionHasErrors(['subject', 'body']);
        $revision = $draft->revision;
        $this->move($draft, 'save', ['name' => 'Saved']);
        $this->patch($url, ['revision' => $revision, 'panel' => 'content', 'intent' => 'save', 'name' => 'Stale'])->assertStatus(409);
        $this->assertSame('Saved', $draft->fresh()->name);
        $this->move($draft, 'back', ['name' => 'Saved']);
        $this->from(route('crm.messaging.composer.show', $draft->getKey()))
            ->patch($url, ['revision' => $draft->revision, 'panel' => 'setup', 'intent' => 'next', 'authoring_option' => 'broadcasts.test.email'])
            ->assertSessionHasErrors('authoring_option');
        $this->assertSame('webinars.test.email', $draft->fresh()->authoring_option);
    }

    public function test_drafts_are_private_and_can_be_discarded_only_by_their_owner(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        $draft = $this->start();
        $this->actingAs(User::factory()->create());
        $id = $draft->getKey();
        $this->get(route('crm.messaging.composer.index'))->assertViewHas('drafts', fn ($drafts): bool => $drafts->total() === 0);
        $this->get(route('crm.messaging.composer.show', $id))->assertNotFound();
        $this->patch(route('crm.messaging.composer.update', $id), ['revision' => $draft->revision, 'panel' => 'context', 'intent' => 'save'])->assertNotFound();
        $this->delete(route('crm.messaging.composer.destroy', $id), ['revision' => $draft->revision])->assertNotFound();
        $this->actingAs($owner)->delete(route('crm.messaging.composer.destroy', $id), ['revision' => $draft->revision])->assertRedirect(route('crm.messaging.composer.index'));
        $this->assertNull($draft->fresh());
    }

    public function test_availability_changes_recover_to_a_valid_panel_without_losing_copy(): void
    {
        $this->actingAs(User::factory()->create());
        $draft = $this->start(['use' => 'broadcasts.test.sms']);
        $this->move($draft, 'save', ['name' => 'SMS draft', 'body' => 'Keep this copy']);
        config()->set('messaging.channel_availability.sms.surfaces.route_send_message_points', false);
        $this->get(route('crm.messaging.composer.show', $draft->getKey()))
            ->assertViewHas('panel', 'setup')
            ->assertViewHas('options', fn (array $options): bool => array_column($options, 'key') === ['broadcasts.test.email']);
        $this->assertSame('Keep this copy', $draft->fresh()->body);
        $this->from(route('crm.messaging.composer.index'))->post(route('crm.messaging.composer.store'), ['use' => 'broadcasts.test.sms'])->assertSessionHasErrors('use');

        config()->set('modules.enabled', ['messaging', 'webinars']);
        $this->get(route('crm.messaging.composer.show', $draft->getKey()))
            ->assertViewHas('panel', 'context')
            ->assertViewHas('contexts', fn (array $contexts): bool => array_keys($contexts) === ['webinars']);
        config()->set('modules.enabled', ['webinars']);
        $this->get(route('crm.messaging.composer.show', $draft->getKey()))->assertNotFound();
    }

    public function test_sms_publication_uses_only_sms_copy_and_never_schedules_a_delivery(): void
    {
        $this->actingAs(User::factory()->create());
        $scheduledCount = ScheduledMessage::query()->count();
        $draft = $this->start(['use' => 'broadcasts.test.sms']);
        $this->get(route('crm.messaging.composer.show', $draft->getKey()))
            ->assertOk()->assertViewHas('option', fn ($option): bool => $option->channel === 'sms');
        $this->move($draft, 'next', ['name' => 'SMS update', 'subject' => 'Ignored', 'body' => 'Text copy']);
        $this->patch(route('crm.messaging.composer.update', $draft->getKey()), [
            'revision' => $draft->revision, 'panel' => 'review', 'intent' => 'publish',
        ])->assertRedirect();
        $preset = MessageTemplatePreset::query()->where('name', 'SMS update')->sole();
        $template = MessageTemplate::query()->where('key', $preset->key)->sole();
        $this->assertSame('sms', $template->channel);
        $this->assertSame(['message' => 'Text copy'], $template->currentPayload());
        $this->assertSame($scheduledCount, ScheduledMessage::query()->count());
    }

    public function test_invalid_tokens_do_not_publish_or_consume_the_draft(): void
    {
        $this->actingAs(User::factory()->create());
        $draft = $this->start(['use' => 'broadcasts.test.email']);
        $this->move($draft, 'next', ['name' => 'Invalid copy', 'subject' => 'Hello', 'body' => '{unregistered_composer_field}']);
        $this->from(route('crm.messaging.composer.show', $draft->getKey()))
            ->patch(route('crm.messaging.composer.update', $draft->getKey()), ['revision' => $draft->revision, 'panel' => 'review', 'intent' => 'publish'])
            ->assertSessionHasErrors('message');
        $this->assertSame('review', $draft->fresh()->panel);
        $this->assertFalse(MessageTemplate::query()->where('name', 'Invalid copy')->exists());
    }

    private function start(array $input = []): MessageComposerDraft
    {
        $response = $this->post(route('crm.messaging.composer.store'), $input);
        $draft = MessageComposerDraft::query()->latest('id')->firstOrFail();
        $response->assertRedirect(route('crm.messaging.composer.show', $draft->getKey()));

        return $draft;
    }

    private function move(MessageComposerDraft $draft, string $intent, array $input): void
    {
        $this->patch(route('crm.messaging.composer.update', $draft->getKey()), [
            'revision' => $draft->revision,
            'panel' => $draft->panel,
            'intent' => $intent,
            ...$input,
        ])->assertRedirect(route('crm.messaging.composer.show', $draft->getKey()))->assertSessionHasNoErrors();
        $draft->refresh();
    }
}