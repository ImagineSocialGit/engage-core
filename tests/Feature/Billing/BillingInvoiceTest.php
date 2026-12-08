<?php

namespace Tests\Feature\Billing;

use App\Http\Middleware\ForceStagingAccess;
use App\Models\User;
use App\Modules\Billing\Actions\IssueBillingInvoiceAction;
use App\Modules\Billing\Actions\RecordBillingPaymentAction;
use App\Modules\Billing\Actions\ReconcileInvoicePaymentAction;
use App\Modules\Billing\Actions\SaveBillingInvoiceDraftAction;
use App\Modules\Billing\Models\BillingInvoice;
use App\Modules\Billing\Models\BillingInvoiceSettings;
use App\Modules\Billing\Models\BillingManualPaymentMethod;
use App\Modules\Billing\Models\BillingPayment;
use App\Modules\Billing\Models\BillingPaymentRequest;
use App\Modules\Billing\Models\BillingPrice;
use App\Modules\Billing\Providers\BillingModuleServiceProvider;
use App\Modules\Billing\Services\BillingServiceTemplate;
use App\Modules\Billing\Services\BillingInvoiceDesign;
use App\Modules\Billing\Services\BillingInvoicePdfRenderer;
use App\Modules\Core\Access\Models\UserAccessProfile;
use App\Modules\Core\Access\Services\UserAccessService;
use App\Modules\Core\Access\Support\AccessCapabilityRegistry;
use App\Modules\Core\Models\Contact;
use App\Support\Modules\ModuleManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class BillingInvoiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('modules.enabled', ['billing']);
        config()->set('client.timezone', 'America/Chicago');
        $this->app->register(BillingModuleServiceProvider::class, force: true);
        // The neutral test host boots before Billing is selected in this test.
        $this->app->forgetInstance(AccessCapabilityRegistry::class);
        $this->app->forgetInstance(UserAccessService::class);
        $this->withoutMiddleware(ForceStagingAccess::class);
        $this->withoutVite();
    }

    public function test_draft_authoring_and_issue_create_one_existing_billing_obligation_and_preserve_snapshots(): void
    {
        $customer = Contact::factory()->create();
        $save = app(SaveBillingInvoiceDraftAction::class);
        $draft = $save->handle($customer, $this->payload());

        $this->assertTrue($draft->isDraft());
        $this->assertNull($draft->number);
        $this->assertNull($draft->outstandingCents());
        $this->assertSame(125025, $draft->total_cents);
        $this->assertSame(25, $draft->line_items[1]['amount_cents']);
        $this->assertSame(0, BillingPaymentRequest::query()->count());

        $input = $this->payload();
        $input['line_items'][0]['amount'] = '1350.10';
        $draft = $save->handle($customer, $input, $draft);
        $this->assertSame(135035, $draft->total_cents);

        $issue = app(IssueBillingInvoiceAction::class);
        $issued = $issue->handle($draft);
        $replayed = $issue->handle($draft);
        $this->assertFalse($issued->isDraft());
        $this->assertNotEmpty($issued->number);
        $this->assertSame($issued->number, $replayed->number);
        $this->assertSame($issued->billing_payment_request_id, $replayed->billing_payment_request_id);
        $this->assertSame(1, BillingPrice::query()->count());
        $this->assertSame(1, BillingPaymentRequest::query()->count());
        $this->assertSame(0, BillingPayment::query()->count());
        $this->assertTrue($issued->paymentRequest->context->is($issued));
        $this->assertTrue($issued->paymentRequest->contact->is($customer));
        $this->assertSame(135035, $issued->paymentRequest->total_cents);
        $this->assertSame(0, $issued->paymentRequest->due_now_cents);
        $this->assertSame(135035, $issued->outstandingCents());

        $customer->update(['name' => 'Changed customer']);
        $this->assertSame('Invoice recipient', $issued->fresh()->recipient['name']);

        try {
            $save->handle($customer, $this->payload(), $draft);
            $this->fail('A stale draft must not overwrite an issued invoice.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('invoice', $exception->errors());
        }
        $this->assertSame(135035, $issued->fresh()->total_cents);
    }

    public function test_payment_reconciliation_not_invoice_age_determines_status(): void
    {
        $this->travelTo(now('America/Chicago')->setDate(2026, 12, 3)->setTime(12, 0));
        $customer = Contact::factory()->create();
        $invoice = app(IssueBillingInvoiceAction::class)->handle(
            app(SaveBillingInvoiceDraftAction::class)->handle($customer, $this->payload()),
        );
        $this->assertSame(BillingInvoice::STATUS_OUTSTANDING, $invoice->status());
        $record = app(RecordBillingPaymentAction::class);
        $record->handle($invoice->paymentRequest, 'fixture', 'deposit', BillingPayment::STATUS_SUCCEEDED, 25025, 'USD');
        $this->assertSame(100000, $invoice->fresh()->outstandingCents());

        $this->travelTo(now('America/Chicago')->addDays(31));
        $this->assertSame(BillingInvoice::STATUS_OUTSTANDING, $invoice->fresh()->status());
        $record->handle($invoice->paymentRequest, 'fixture', 'balance', BillingPayment::STATUS_SUCCEEDED, 100000, 'USD');
        $this->assertSame(BillingInvoice::STATUS_PAID, $invoice->fresh()->status());
        $this->assertSame(0, $invoice->fresh()->outstandingCents());
    }

    public function test_owner_can_author_issue_and_print_but_member_cannot_access_the_workspace(): void
    {
        $owner = $this->user('owner');
        $member = $this->user('member');
        $customer = Contact::factory()->create();
        $this->actingAs($owner);
        $this->assertContains('crm.billing.invoices.index', array_column(app(ModuleManager::class)->navigationItems(), 'route'));
        $this->get(route('crm.billing.invoices.create', ['contact_id' => $customer->id]))->assertOk();
        $this->post(route('crm.billing.invoices.store'), ['contact_id' => $customer->id] + $this->payload())->assertRedirect();
        $invoice = BillingInvoice::query()->sole();
        $this->get(route('crm.billing.invoices.show', $invoice))->assertOk()->assertViewHas('invoice');
        $this->get(route('crm.billing.invoices.print', $invoice))->assertStatus(409);
        $this->post(route('crm.billing.invoices.issue', $invoice))->assertRedirect(route('crm.billing.invoices.show', $invoice));
        $this->get(route('crm.billing.invoices.print', $invoice))->assertOk()->assertViewIs('crm.billing.invoices.print');
        $this->patch(route('crm.billing.invoices.update', $invoice), $this->payload())->assertStatus(409);

        $this->actingAs($member);
        $this->assertNotContains('crm.billing.invoices.index', array_column(app(ModuleManager::class)->navigationItems(), 'route'));
        $this->get(route('crm.billing.invoices.index'))->assertForbidden();
        $this->get(route('crm.billing.invoices.print', $invoice))->assertForbidden();
        $this->post(route('crm.billing.invoices.store'), ['contact_id' => $customer->id] + $this->payload())->assertForbidden();
        $this->post(route('crm.billing.invoices.issue', $invoice))->assertForbidden();
    }

    public function test_invalid_amounts_are_rejected_and_legacy_draft_can_be_issued_without_due_date(): void
    {
        $owner = $this->user('owner');
        $customer = Contact::factory()->create();
        $input = $this->payload();
        $input['line_items'][0]['amount'] = '10.001';
        $this->actingAs($owner)->post(route('crm.billing.invoices.store'), ['contact_id' => $customer->id] + $input)
            ->assertSessionHasErrors('line_items.0.amount');
        $this->assertSame(0, BillingInvoice::query()->count());

        $invoice = app(SaveBillingInvoiceDraftAction::class)->handle($customer, $this->payload());
        $this->assertNull($invoice->due_date);
        // Simulate a draft saved before the new lifecycle was introduced.
        $invoice->forceFill(['due_date' => now('America/Chicago')->subDay()->toDateString()])->save();
        $this->post(route('crm.billing.invoices.issue', $invoice))->assertRedirect(route('crm.billing.invoices.show', $invoice));
        $this->assertFalse($invoice->fresh()->isDraft());
        $this->assertNull($invoice->fresh()->due_date);
        $this->assertSame(1, BillingPaymentRequest::query()->count());
    }

    public function test_settings_persist_defaults_and_saved_services_without_rewriting_invoice_snapshots(): void
    {
        $owner = $this->user('owner');
        $customer = Contact::factory()->create();
        $this->actingAs($owner);
        $this->get(route('crm.billing.invoices.settings.edit'))->assertOk();
        $data = [
            'issuer' => ['name' => 'Example business', 'email' => 'accounts@example.test'],
            'terms' => 'Payment by bank transfer', 'color' => '#334455',
            'services' => [['description' => 'Hosting', 'amount' => '200.05']],
            'logo' => UploadedFile::fake()->image('logo.png', 120, 60),
        ];
        $this->put(route('crm.billing.invoices.settings.update'), $data)->assertRedirect();
        $settings = BillingInvoiceSettings::current();
        $this->assertSame('Example business', $settings->issuer['name']);
        $this->assertNull($settings->due_days);
        $this->assertSame(20005, $settings->services[0]['amount_cents']);
        $this->assertStringStartsWith('data:image/png;base64,', $settings->branding['logo']);
        $this->get(route('crm.billing.invoices.create', ['contact_id' => $customer->id]))->assertOk()
            ->assertViewHas('settings', fn ($value) => $value->is($settings));

        $draft = app(SaveBillingInvoiceDraftAction::class)->handle($customer, $this->payload());
        $this->assertSame($settings->branding, $draft->branding);
        unset($data['logo']);
        $data['color'] = '#ff0000';
        $data['remove_logo'] = '1';
        $data['services'][0]['amount'] = '300';
        $this->put(route('crm.billing.invoices.settings.update'), $data)->assertRedirect();
        $this->assertNull(BillingInvoiceSettings::current()->branding['logo']);
        $edited = app(SaveBillingInvoiceDraftAction::class)->handle($customer, $this->payload(), $draft);
        $issued = app(IssueBillingInvoiceAction::class)->handle($edited);
        $this->assertSame($settings->branding, $issued->branding);
        $this->assertSame(125025, $issued->total_cents);
        $pdf = $this->get(route('crm.billing.invoices.pdf', $issued))->assertOk();
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertSame('#ff0000', app(SaveBillingInvoiceDraftAction::class)->handle($customer, $this->payload())->brandColor());

        $this->actingAs($this->user('member'))->get(route('crm.billing.invoices.settings.edit'))->assertForbidden();
        $this->put(route('crm.billing.invoices.settings.update'), $data)->assertForbidden();
    }

    public function test_saved_service_templates_are_optional_authoring_presets_and_snapshots_remain_independent(): void
    {
        $customer = Contact::factory()->create();
        $this->actingAs($this->user('owner'));
        $data = [
            'issuer' => ['name' => 'Issuer'], 'color' => '#123456',
            'services' => [
                ['description' => 'Legacy {{literal}}', 'amount' => '5.00'],
                ['name' => ' Hosting ', 'description' => '{{domain}} - Site hosting and updates', 'amount' => '10.00', 'parameterized' => '1'],
                ['description' => '{{product}} for {{customer}} ({{product}})', 'amount' => '4.25', 'parameterized' => '1'],
            ],
        ];
        $this->put(route('crm.billing.invoices.settings.update'), $data)->assertRedirect();
        $settings = BillingInvoiceSettings::current();
        $this->assertEquals(['description' => 'Legacy {{literal}}', 'amount_cents' => 500], $settings->services[0]);
        $options = BillingServiceTemplate::authoringOptions($settings->services);
        $this->assertSame([], $options[0]['variables']);
        $this->assertSame('Hosting', $options[1]['name']);
        $this->assertSame(['domain'], $options[1]['variables']);
        $this->assertSame('10.00', $options[1]['amount']);
        $this->assertSame(['product', 'customer'], $options[2]['variables']);
        $this->get(route('crm.billing.invoices.settings.edit'))->assertOk();
        $this->get(route('crm.billing.invoices.create', ['contact_id' => $customer->id]))->assertOk();

        $lines = [
            ['description' => 'example.com - Site hosting and updates', 'amount' => '10.00'],
            ['description' => 'example.org - Site hosting and updates', 'amount' => '10.00'],
            ['description' => 'example.net - Site hosting and updates', 'amount' => '11.00'],
        ];
        $this->post(route('crm.billing.invoices.store'), array_replace($this->payload(), [
            'contact_id' => $customer->id, 'line_items' => $lines,
        ]))->assertRedirect();
        $invoice = BillingInvoice::query()->sole();
        $this->assertSame(3100, $invoice->total_cents);
        $this->assertSame(array_column($lines, 'description'), array_column($invoice->line_items, 'description'));
        $this->get(route('crm.billing.invoices.edit', $invoice))->assertOk();
        $this->post(route('crm.billing.invoices.issue', $invoice))->assertRedirect();

        $data['services'][1]['description'] = '{{domain}} - New hosting plan';
        $data['services'][1]['amount'] = '20.00';
        $this->put(route('crm.billing.invoices.settings.update'), $data)->assertRedirect();
        $this->assertSame($invoice->line_items, $invoice->fresh()->line_items);
        $this->assertSame(3100, $invoice->fresh()->total_cents);

        foreach (['No variable', '{{Domain}}', '{{domain}', '{{{domain}}}', '{{domain}} {{bad-name}}'] as $invalid) {
            $data['services'][1]['description'] = $invalid;
            $this->put(route('crm.billing.invoices.settings.update'), $data)->assertSessionHasErrors('services.1.description');
        }
        $this->assertSame('{{domain}} - New hosting plan', BillingInvoiceSettings::current()->services[1]['description']);
    }

    public function test_invalid_settings_are_rejected_and_legacy_invoices_render_neutrally(): void
    {
        $this->actingAs($this->user('owner'));
        $data = [
            'issuer' => ['name' => 'Example business'],
            'color' => 'url(https://example.test)',
            'services' => [['description' => 'Hosting', 'amount' => '200.00']],
        ];
        $this->put(route('crm.billing.invoices.settings.update'), $data)->assertSessionHasErrors('color');
        $data['color'] = '#112233';
        $data['services'][0]['amount'] = '0';
        $this->put(route('crm.billing.invoices.settings.update'), $data)->assertSessionHasErrors('services');
        $this->assertFalse(BillingInvoiceSettings::current()->exists);

        $draft = app(SaveBillingInvoiceDraftAction::class)->handle(Contact::factory()->create(), $this->payload());
        // Reproduce the nullable snapshot of a pre-1B row.
        $draft->forceFill(['branding' => null])->save();
        $issued = app(IssueBillingInvoiceAction::class)->handle($draft);
        $this->assertSame(BillingInvoiceSettings::DEFAULT_COLOR, $issued->brandColor());
        $this->assertNull($issued->brandLogo());
        $this->assertNull($issued->fresh()->branding);
    }

    public function test_pdf_download_uses_real_renderer_and_is_restricted_to_issued_invoices(): void
    {
        $customer = Contact::factory()->create();
        $draft = app(SaveBillingInvoiceDraftAction::class)->handle($customer, $this->payload());
        $this->actingAs($this->user('owner'))->get(route('crm.billing.invoices.pdf', $draft))->assertStatus(409);
        $issued = app(IssueBillingInvoiceAction::class)->handle($draft);
        $response = $this->get(route('crm.billing.invoices.pdf', $issued))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'attachment; filename="'.$issued->number.'.pdf"');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->actingAs($this->user('member'))->get(route('crm.billing.invoices.pdf', $issued))->assertForbidden();
    }

    public function test_manual_payments_are_idempotent_and_reversals_preserve_evidence_and_reopen_the_balance(): void
    {
        $owner = $this->user('owner');
        $invoice = app(IssueBillingInvoiceAction::class)->handle(
            app(SaveBillingInvoiceDraftAction::class)->handle(Contact::factory()->create(), $this->payload()),
        );
        $store = route('crm.billing.invoices.payments.store', $invoice);
        $show = route('crm.billing.invoices.show', $invoice);
        $first = [
            'payment_token' => (string) Str::uuid(), 'amount' => '250.25', 'method' => 'check',
            'received_date' => BillingInvoice::today(), 'reference' => 'CHECK-101', 'notes' => 'Received by mail',
        ];
        $this->actingAs($owner)->post($store, $first)->assertRedirect($show);
        $this->post($store, $first)->assertRedirect($show);
        $payment = $invoice->paymentRequest->payments()->sole();
        $this->assertSame(ReconcileInvoicePaymentAction::PROVIDER_KEY, $payment->provider_key);
        $this->assertSame(BillingPayment::STATUS_SUCCEEDED, $payment->status);
        $this->assertSame(25025, $payment->amount_cents);
        $this->assertSame($owner->id, $payment->meta['recorded_by_user_id']);
        $this->assertSame('CHECK-101', $payment->meta['reference']);
        $this->assertSame(100000, $invoice->fresh()->outstandingCents());
        $this->assertSame(BillingInvoice::STATUS_OUTSTANDING, $invoice->fresh()->status());

        $this->from($show)->post($store, array_replace($first, ['amount' => '251.25']))->assertSessionHasErrors('payment_token');
        $this->post($store, array_replace($first, ['payment_token' => (string) Str::uuid(), 'amount' => '1000.01']))->assertSessionHasErrors('amount');
        $this->assertSame(1, $invoice->paymentRequest->payments()->count());
        $this->assertSame(100000, $invoice->fresh()->outstandingCents());

        $second = array_replace($first, ['payment_token' => (string) Str::uuid(), 'amount' => '1000.00', 'method' => 'ach']);
        $this->post($store, $second)->assertRedirect($show);
        $this->assertSame(BillingInvoice::STATUS_PAID, $invoice->fresh()->status());
        $this->assertSame(0, $invoice->fresh()->outstandingCents());
        $this->assertNotNull($invoice->paymentRequest->fresh()->settled_at);
        $this->get($show)->assertOk();

        $reverse = route('crm.billing.invoices.payments.reverse', [$invoice, $payment]);
        $this->post($reverse, ['reason' => ''])->assertSessionHasErrors('reason');
        $this->post($reverse, ['reason' => 'Recorded against the wrong receipt'])->assertRedirect($show);
        $reversed = $payment->fresh();
        $this->assertSame(BillingPayment::STATUS_CANCELED, $reversed->status);
        $this->assertSame($payment->amount_cents, $reversed->amount_cents);
        $this->assertSame($payment->external_id, $reversed->external_id);
        $this->assertSame($payment->meta['recorded_at'], $reversed->meta['recorded_at']);
        $this->assertSame($payment->meta['received_date'], $reversed->meta['received_date']);
        $this->assertSame($payment->meta['notes'], $reversed->meta['notes']);
        $this->assertSame($payment->meta['reference'], $reversed->meta['reference']);
        $this->assertSame($owner->id, $reversed->meta['reversal']['user_id']);
        $this->assertSame('Recorded against the wrong receipt', $reversed->meta['reversal']['reason']);
        $this->assertSame(25025, $invoice->fresh()->outstandingCents());
        $this->assertNull($invoice->paymentRequest->fresh()->settled_at);
        $this->post($reverse, ['reason' => 'Recorded against the wrong receipt'])->assertRedirect($show);
        $this->post($reverse, ['reason' => 'Different reason'])->assertSessionHasErrors('payment');
        $this->post($store, $first)->assertRedirect($show);
        $this->assertSame($reversed->meta, $payment->fresh()->meta);
        $this->assertSame(BillingPayment::STATUS_CANCELED, $payment->fresh()->status);
        $this->assertSame(2, $invoice->paymentRequest->payments()->count());
        $this->assertSame(25025, $invoice->fresh()->outstandingCents());
        $this->assertSame(BillingInvoice::STATUS_OUTSTANDING, $invoice->fresh()->status());
    }

    public function test_manual_reconciliation_rejects_drafts_invalid_input_other_invoices_and_provider_payments(): void
    {
        $save = app(SaveBillingInvoiceDraftAction::class);
        $issue = app(IssueBillingInvoiceAction::class);
        $customer = Contact::factory()->create();
        $draft = $save->handle($customer, $this->payload());
        $invoice = $issue->handle($save->handle($customer, $this->payload()));
        $other = $issue->handle($save->handle($customer, $this->payload()));
        $provider = app(RecordBillingPaymentAction::class)->handle(
            $invoice->paymentRequest, 'fixture', 'remote-001', BillingPayment::STATUS_SUCCEEDED, 100, 'USD',
        );
        $data = [
            'payment_token' => (string) Str::uuid(), 'amount' => '10.00', 'method' => 'cash',
            'received_date' => BillingInvoice::today(),
        ];
        $store = route('crm.billing.invoices.payments.store', $invoice);
        $this->actingAs($this->user('owner'));
        $this->post(route('crm.billing.invoices.payments.store', $draft), $data)->assertSessionHasErrors('invoice');
        $this->post($store, array_replace($data, ['amount' => '0']))->assertSessionHasErrors('amount');
        $this->post($store, array_replace($data, ['amount' => '1.001']))->assertSessionHasErrors('amount');
        $this->post($store, array_replace($data, ['method' => 'unknown']))->assertSessionHasErrors('method');
        $this->post($store, array_replace($data, ['received_date' => now('America/Chicago')->addDay()->toDateString()]))->assertSessionHasErrors('received_date');
        $this->post(route('crm.billing.invoices.payments.reverse', [$invoice, $provider]), ['reason' => 'Wrong'])->assertSessionHasErrors('payment');
        $this->post(route('crm.billing.invoices.payments.reverse', [$other, $provider]), ['reason' => 'Wrong'])->assertNotFound();
        $this->assertSame(BillingPayment::STATUS_SUCCEEDED, $provider->fresh()->status);
        $this->assertSame(125025 - 100, $invoice->fresh()->outstandingCents());
        $this->assertSame(1, BillingPayment::query()->count());

        $this->post($store, $data)->assertRedirect();
        $manual = $invoice->paymentRequest->payments()->where('provider_key', ReconcileInvoicePaymentAction::PROVIDER_KEY)->sole();
        $this->post(route('crm.billing.invoices.payments.reverse', [$other, $manual]), ['reason' => 'Wrong'])->assertNotFound();
        $this->actingAs($this->user('member'))->post($store, $data)->assertForbidden();
        $this->post(route('crm.billing.invoices.payments.reverse', [$invoice, $manual]), ['reason' => 'Wrong'])->assertForbidden();
        $this->assertSame(BillingPayment::STATUS_SUCCEEDED, $manual->fresh()->status);
        $this->assertSame(125025 - 1100, $invoice->fresh()->outstandingCents());
    }

    public function test_invoice_filters_use_the_authoritative_balance_without_due_dates(): void
    {
        $this->travelTo(now('America/Chicago')->setDate(2026, 12, 3)->setTime(12, 0));
        $save = app(SaveBillingInvoiceDraftAction::class);
        $issue = app(IssueBillingInvoiceAction::class);
        $customer = Contact::factory()->create();
        $draft = $save->handle($customer, $this->payload());
        $unpaid = $issue->handle($save->handle($customer, $this->payload()));
        $partial = $issue->handle($save->handle($customer, $this->payload()));
        $paid = $issue->handle($save->handle($customer, $this->payload()));
        $record = app(RecordBillingPaymentAction::class);
        $record->handle($partial->paymentRequest, 'fixture', 'partial-filter', BillingPayment::STATUS_SUCCEEDED, 25, 'USD');
        $record->handle($paid->paymentRequest, 'fixture', 'paid-filter', BillingPayment::STATUS_SUCCEEDED, $paid->total_cents, 'USD');
        $this->travelTo(now('America/Chicago')->addDay());
        $this->assertSame(BillingInvoice::STATUS_OUTSTANDING, $partial->fresh()->status());
        $this->actingAs($this->user('owner'));
        foreach ([
            'all' => [$paid, $partial, $unpaid, $draft], 'outstanding' => [$partial, $unpaid],
            'partially_paid' => [$partial], 'paid' => [$paid], 'draft' => [$draft],
        ] as $filter => $expected) {
            $ids = array_map(fn (BillingInvoice $invoice) => $invoice->id, $expected);
            $this->get(route('crm.billing.invoices.index', ['status' => $filter]))->assertOk()
                ->assertViewHas('invoices', fn ($paginator) => $paginator->getCollection()->pluck('id')->all() === $ids);
        }
        $this->get(route('crm.billing.invoices.index', ['status' => 'unknown']))->assertStatus(422);
        $this->get(route('crm.billing.invoices.index', ['status' => 'overdue']))->assertStatus(422);
    }

    public function test_manual_method_configuration_controls_new_payments_but_preserves_history_and_retries(): void
    {
        $owner = $this->user('owner');
        $invoice = app(IssueBillingInvoiceAction::class)->handle(
            app(SaveBillingInvoiceDraftAction::class)->handle(Contact::factory()->create(), $this->payload()),
        );
        $this->actingAs($owner);
        $this->assertTrue(BillingManualPaymentMethod::query()->findOrFail('check')->active);
        $create = route('crm.billing.invoices.settings.methods.store');
        $attributes = ['label' => 'Bank deposit', 'sort_order' => 1, 'active' => '1', 'reference_required' => '1'];
        $this->post($create, array_replace($attributes, ['label' => '']))->assertSessionHasErrors('label');
        $this->post($create, $attributes)->assertRedirect(route('crm.billing.invoices.settings.edit'));
        $method = BillingManualPaymentMethod::query()->where('label', 'Bank deposit')->sole();
        $key = $method->getKey();
        $update = route('crm.billing.invoices.settings.methods.update', $key);
        $show = route('crm.billing.invoices.show', $invoice);
        $store = route('crm.billing.invoices.payments.store', $invoice);
        $this->get($show)->assertOk()->assertViewHas('paymentMethods', fn ($methods) => $methods->first()->getKey() === $key);

        $receipt = [
            'payment_token' => (string) Str::uuid(), 'amount' => '10.00', 'method' => $key,
            'received_date' => BillingInvoice::today(),
        ];
        $this->post($store, $receipt)->assertSessionHasErrors('reference');
        $this->assertSame(0, $invoice->paymentRequest->payments()->count());
        $receipt['reference'] = 'DEP-001';
        $this->post($store, $receipt)->assertRedirect($show);
        $payment = $invoice->paymentRequest->payments()->sole();
        $this->assertSame($key, $payment->meta['method']);
        $this->assertSame('Bank deposit', $payment->meta['method_label']);

        $this->patch($update, array_replace($attributes, ['label' => 'Bank transfer', 'active' => '0', 'sort_order' => 20]))->assertRedirect();
        $this->assertFalse($method->fresh()->active);
        $this->assertSame($key, $method->fresh()->getKey());
        $this->get($show)->assertOk()->assertViewHas('paymentMethods', fn ($methods) => ! $methods->contains('key', $key));
        $this->post($store, $receipt)->assertRedirect($show);
        $this->post($store, array_replace($receipt, ['payment_token' => (string) Str::uuid()]))->assertSessionHasErrors('method');
        $this->assertSame(1, $invoice->paymentRequest->payments()->count());
        $this->assertSame('Bank deposit', BillingManualPaymentMethod::recordedLabel($payment->fresh()->meta));
        $this->assertSame('Check', BillingManualPaymentMethod::recordedLabel(['method' => 'check']));
        $this->patch($update, array_replace($attributes, ['label' => 'Bank transfer', 'reference_required' => '0']))->assertRedirect();
        $this->post($store, array_replace($receipt, ['payment_token' => (string) Str::uuid(), 'reference' => null]))->assertRedirect($show);
        $this->assertSame('Bank transfer', $invoice->paymentRequest->payments()->latest('id')->firstOrFail()->meta['method_label']);
        $this->assertSame('Bank deposit', $payment->fresh()->meta['method_label']);
        $this->assertSame(2000, $invoice->paymentRequest->fresh()->paid_cents);

        $this->actingAs($this->user('member'));
        $this->post($create, $attributes)->assertForbidden();
        $this->patch($update, $attributes)->assertForbidden();
    }

    public function test_legacy_issued_due_date_is_preserved_but_never_controls_status(): void
    {
        $invoice = app(IssueBillingInvoiceAction::class)->handle(
            app(SaveBillingInvoiceDraftAction::class)->handle(Contact::factory()->create(), $this->payload()),
        );
        $this->assertNull($invoice->due_date);
        $legacy = '2020-01-01';
        // Simulate a previously issued invoice; preserve the original document facts.
        $invoice->forceFill(['due_date' => $legacy])->save();
        $this->assertSame(BillingInvoice::STATUS_OUTSTANDING, $invoice->fresh()->status());
        $this->assertSame($legacy, app(IssueBillingInvoiceAction::class)->handle($invoice)->due_date->toDateString());
        $this->actingAs($this->user('owner'))->get(route('crm.billing.invoices.print', $invoice))->assertOk();
        $this->assertSame($legacy, $invoice->fresh()->due_date->toDateString());
    }

    public function test_invoice_design_preview_is_non_mutating_and_new_invoices_snapshot_saved_design(): void
    {
        $this->actingAs($this->user('owner'));
        $customer = Contact::factory()->create();
        $this->get(route('crm.billing.invoices.design.edit'))->assertOk();
        $this->assertFalse(BillingInvoiceSettings::current()->exists);
        $before = app(IssueBillingInvoiceAction::class)->handle(
            app(SaveBillingInvoiceDraftAction::class)->handle($customer, $this->payload()),
        );
        $legacy = $before->branding;
        $design = array_replace(BillingInvoiceDesign::options(null), [
            'layout' => 'split', 'font' => 'serif', 'density' => 'compact', 'line_style' => 'striped',
            'header_text' => 'Header <script>alert(1)</script>', 'footer_text' => 'Sample footer',
            'recipient_email' => false, 'issuer_address' => false,
        ]);
        $data = ['color' => '#123456', 'design' => $design, 'logo' => UploadedFile::fake()->image('logo.png', 120, 60)];
        $preview = $this->post(route('crm.billing.invoices.design.preview'), $data)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $preview->getContent());
        $this->assertStringStartsWith('inline;', $preview->headers->get('Content-Disposition'));
        $this->assertFalse(BillingInvoiceSettings::current()->exists);
        $this->assertSame(1, BillingInvoice::query()->count());
        $this->assertSame(1, BillingPaymentRequest::query()->count());
        $this->assertSame(0, BillingPayment::query()->count());
        // A preview download is also non-mutating.
        $download = $this->post(route('crm.billing.invoices.design.preview'), $data + ['download' => '1'])->assertOk();
        $this->assertStringStartsWith('attachment;', $download->headers->get('Content-Disposition'));
        $this->assertFalse(BillingInvoiceSettings::current()->exists);
        $this->post(route('crm.billing.invoices.design.update'), $data)->assertRedirect(route('crm.billing.invoices.design.edit'));
        $settings = BillingInvoiceSettings::current();
        $this->assertEquals($design, BillingInvoiceDesign::options($settings->branding));
        $this->assertStringStartsWith('data:image/png;base64,', $settings->branding['logo']);
        $this->assertSame($legacy, $before->fresh()->branding);
        $this->assertSame('classic', BillingInvoiceDesign::options($before->branding)['layout']);

        // General settings can be updated without touching presentation or its logo.
        $this->put(route('crm.billing.invoices.settings.update'), [
            'issuer' => ['name' => 'Current issuer'], 'terms' => 'Bank transfer',
            'services' => [['description' => 'Hosting', 'amount' => '10.00']],
        ])->assertRedirect();
        $this->assertEquals($settings->branding, BillingInvoiceSettings::current()->branding);
        $after = app(IssueBillingInvoiceAction::class)->handle(
            app(SaveBillingInvoiceDraftAction::class)->handle($customer, $this->payload()),
        );
        $this->assertEquals($settings->branding, $after->branding);
        $this->assertSame(125025, $after->total_cents);
        $html = view('crm.billing.invoices.document', ['invoice' => $after])->render();
        $this->assertStringContainsString('invoice-header-split', $html);
        $this->assertStringContainsString('invoice-font-serif', $html);
        $this->assertStringContainsString('invoice-row-alternate', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('customer@example.test', $html);
        $this->assertStringNotContainsString('100 Example Street', $html);
        $this->assertStringContainsString('billing@example.test', $html);
        $pdf = $this->get(route('crm.billing.invoices.pdf', $after))->assertOk();
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->get(route('crm.billing.invoices.print', $after))->assertOk();
        $this->get(route('crm.billing.invoices.design.preview'))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        // Saving a design does not change services, identity or payment instructions.
        $data['design']['layout'] = 'centered';
        unset($data['logo']);
        $this->post(route('crm.billing.invoices.design.update'), $data)->assertRedirect();
        $this->assertSame('Current issuer', BillingInvoiceSettings::current()->issuer['name']);
        $this->assertSame('Bank transfer', BillingInvoiceSettings::current()->terms);
        $this->assertSame(1000, BillingInvoiceSettings::current()->services[0]['amount_cents']);
        $this->assertEquals($settings->branding, $after->fresh()->branding);
    }

    public function test_invoice_design_rejects_invalid_choices_and_requires_billing_access(): void
    {
        $this->actingAs($this->user('owner'));
        $data = ['color' => '#123456', 'design' => BillingInvoiceDesign::options(null)];
        $bad = $data;
        $bad['design']['font'] = 'url(https://example.test/font)';
        $this->post(route('crm.billing.invoices.design.preview'), $bad)->assertStatus(422);
        $this->post(route('crm.billing.invoices.design.update'), $bad)->assertSessionHasErrors('design.font');
        $this->assertFalse(BillingInvoiceSettings::current()->exists);
        $this->actingAs($this->user('member'));
        $this->get(route('crm.billing.invoices.design.edit'))->assertForbidden();
        $this->get(route('crm.billing.invoices.design.preview'))->assertForbidden();
        $this->post(route('crm.billing.invoices.design.preview'), $data)->assertForbidden();
        $this->post(route('crm.billing.invoices.design.update'), $data)->assertForbidden();
        $this->actingAs($this->user('owner'));
        $draft = app(SaveBillingInvoiceDraftAction::class)->handle(Contact::factory()->create(), $this->payload());
        $this->expectException(\LogicException::class);
        app(BillingInvoicePdfRenderer::class)->renderSample($draft);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        UserAccessProfile::query()->create(['user_id' => $user->id, 'role_key' => $role, 'is_active' => true]);
        return $user;
    }

    private function payload(): array
    {
        return [
            'issuer' => ['name' => 'Invoice issuer', 'email' => 'billing@example.test', 'address' => '100 Example Street'],
            'recipient' => ['name' => 'Invoice recipient', 'email' => 'customer@example.test'],
            'line_items' => [
                ['description' => 'Website services', 'amount' => '1250'],
                ['description' => 'Adjustment service', 'amount' => '0.25'],
            ],
            'terms' => 'Payment by bank transfer',
        ];
    }
}