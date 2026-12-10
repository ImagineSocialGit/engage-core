<?php

namespace Tests\Feature\Messaging;

use App\Models\User;
use App\Modules\Billing\Models\BillingInvoice;
use App\Modules\Billing\Models\BillingPaymentRequest;
use App\Modules\Commerce\Models\CommerceOrder;
use App\Modules\Messaging\Actions\CreateReusableMessageTemplateAction;
use App\Modules\Messaging\Models\MessageComposerDraft;
use App\Modules\Messaging\Models\ScheduledMessage;
use App\Modules\Messaging\Services\MessageComposerFlow;
use App\Modules\Messaging\Services\MessageComposerPreviousMessages;
use App\Modules\Messaging\Services\MessageTemplateTokenValidator;
use App\Modules\Messaging\Services\ReusableMessageTemplateAuthoringGuide;
use App\Providers\ModuleIntegrationServiceProvider;
use App\Support\ModuleIntegrations\Billing\Messaging\BillingMessageAmountTokenValueProvider;
use App\Support\ModuleIntegrations\Commerce\Messaging\CommerceMessageAmountTokenValueProvider;
use App\Support\ModuleIntegrations\Scheduling\Messaging\SchedulingAppointmentTokenContextProvider;
use App\Support\ModuleIntegrations\Scheduling\Messaging\SchedulingAppointmentTokenSourceProvider;
use App\Support\TokenContracts\TokenContractRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class BusinessMessageAuthoringIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config()->set('modules.enabled', ['messaging', 'billing', 'forms', 'commerce', 'scheduling']);
        // The neutral test host boots without these business modules. Register their
        // optional bridges using the real integration provider, as at app bootstrap.
        (new ModuleIntegrationServiceProvider($this->app))->register();
        $this->app->tag(SchedulingAppointmentTokenContextProvider::class, 'token.context_providers');
        $this->app->tag(SchedulingAppointmentTokenSourceProvider::class, 'token.source_providers');
        $this->app->forgetInstance(ReusableMessageTemplateAuthoringGuide::class);
        $this->app->forgetInstance(TokenContractRegistry::class);
        $this->app->forgetInstance(MessageTemplateTokenValidator::class);
    }

    public function test_all_enabled_business_contexts_publish_reusable_messages_without_delivery(): void
    {
        $flow = app(MessageComposerFlow::class);
        $registry = app(TokenContractRegistry::class);
        $this->assertEqualsCanonicalizing(['billing', 'forms', 'commerce', 'scheduling'], array_keys($flow->contexts()));
        $this->assertSame([], $registry->validateModelColumns());
        $count = ScheduledMessage::query()->count();
        $tokens = [
            'billing' => 'invoice.number', 'forms' => 'form.name',
            'commerce' => 'order.number', 'scheduling' => 'appointment_date',
        ];

        foreach ($tokens as $module => $token) {
            $options = $flow->optionsFor($module);
            $this->assertNotEmpty($options);
            $this->assertNotEmpty($flow->contextDetails()[$module]['help']);
            $seen = [];
            foreach ($options as $option) {
                $context = $option->context;
                $this->assertNotEmpty($option->composerPurposeHelp);
                $this->assertContains($token, $registry->authorableTokens($context->dispatchKey));
                $identity = $context->groupKey.':'.$option->channel;
                $this->assertNotContains($identity, $seen);
                $seen[] = $identity;
                if ($option->channel !== 'email') {
                    continue;
                }
                $preset = app(CreateReusableMessageTemplateAction::class)->handle(
                    name: $option->key,
                    channel: $option->channel,
                    payload: ['subject' => 'Hello {first_name}', 'body' => 'Reference: {'.$token.'}'],
                    context: $context,
                );
                $version = $preset->canonicalTemplate->currentVersion;
                $candidate = app(MessageComposerPreviousMessages::class)->find($module, $version->getKey());
                $this->assertNotNull($candidate);
                $this->assertTrue($candidate['available']);
                $this->assertSame($option->key, $candidate['option']);
                $this->assertNull(app(MessageComposerPreviousMessages::class)->find('broadcasts', $version->getKey()));
            }
        }
        $this->assertSame($count, ScheduledMessage::query()->count());
    }

    public function test_context_launch_preserves_creation_method_choice_and_rejects_unavailable_context(): void
    {
        $this->actingAs(User::factory()->create());
        $this->post(route('crm.messaging.composer.store'), ['related_to' => 'billing'])->assertRedirect();
        $draft = MessageComposerDraft::query()->sole();
        $this->assertSame('billing', $draft->related_to);
        $this->assertSame('context', $draft->panel);
        $this->assertNull($draft->authoring_option);
        $this->get(route('crm.messaging.composer.show', $draft->getKey()))->assertOk();
        config()->set('modules.enabled', ['messaging', 'forms']);
        $this->post(route('crm.messaging.composer.store'), ['related_to' => 'billing'])->assertSessionHasErrors('related_to');
        $this->assertSame(['forms'], array_keys(app(MessageComposerFlow::class)->contexts()));
        config()->set('messaging.channel_availability.email.surfaces.form_submissions', false);
        $this->assertSame([], app(MessageComposerFlow::class)->contexts());
    }

    public function test_money_fields_use_explicit_records_and_not_unbound_context(): void
    {
        $invoice = new BillingInvoice(['total_cents' => 15001, 'currency' => 'USD']);
        $billing = app(BillingMessageAmountTokenValueProvider::class);
        $this->assertSame('USD 150.01', $billing->value('invoice.total', ['invoice' => $invoice]));
        $this->assertNull($billing->value('invoice.total', []));
        $this->assertNull($billing->value('invoice.outstanding_balance', ['invoice' => $invoice]));
        $invoice->issued_at = now();
        $invoice->setRelation('paymentRequest', new BillingPaymentRequest(['total_cents' => 15001, 'paid_cents' => 7500]));
        $this->assertSame('USD 75.01', $billing->value('invoice.outstanding_balance', ['invoice' => $invoice]));
        $order = new CommerceOrder(['total_cents' => 4200, 'currency' => 'USD']);
        $this->assertSame('USD 42.00', app(CommerceMessageAmountTokenValueProvider::class)->value('order.total', ['order' => $order]));
    }
}
