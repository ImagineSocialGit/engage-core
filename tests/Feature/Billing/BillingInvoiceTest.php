<?php

namespace Tests\Feature\Billing;

use App\Http\Middleware\ForceStagingAccess;
use App\Models\User;
use App\Modules\Billing\Actions\IssueBillingInvoiceAction;
use App\Modules\Billing\Actions\RecordBillingPaymentAction;
use App\Modules\Billing\Actions\SaveBillingInvoiceDraftAction;
use App\Modules\Billing\Models\BillingInvoice;
use App\Modules\Billing\Models\BillingPayment;
use App\Modules\Billing\Models\BillingPaymentRequest;
use App\Modules\Billing\Models\BillingPrice;
use App\Modules\Billing\Providers\BillingModuleServiceProvider;
use App\Modules\Core\Access\Models\UserAccessProfile;
use App\Modules\Core\Access\Services\UserAccessService;
use App\Modules\Core\Access\Support\AccessCapabilityRegistry;
use App\Modules\Core\Models\Contact;
use App\Support\Modules\ModuleManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    public function test_payment_reconciliation_and_local_due_date_determine_invoice_status(): void
    {
        $this->travelTo(now('America/Chicago')->setDate(2026, 12, 3)->setTime(12, 0));
        $customer = Contact::factory()->create();
        $invoice = app(IssueBillingInvoiceAction::class)->handle(
            app(SaveBillingInvoiceDraftAction::class)->handle($customer, $this->payload()),
        );
        $this->assertSame(BillingInvoice::STATUS_ISSUED, $invoice->status());
        $record = app(RecordBillingPaymentAction::class);
        $record->handle($invoice->paymentRequest, 'fixture', 'deposit', BillingPayment::STATUS_SUCCEEDED, 25025, 'USD');
        $this->assertSame(100000, $invoice->fresh()->outstandingCents());

        $this->travelTo(now('America/Chicago')->addDays(31));
        $this->assertSame(BillingInvoice::STATUS_OVERDUE, $invoice->fresh()->status());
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

    public function test_invalid_amounts_and_past_due_issue_leave_no_payment_obligation(): void
    {
        $owner = $this->user('owner');
        $customer = Contact::factory()->create();
        $input = $this->payload();
        $input['line_items'][0]['amount'] = '10.001';
        $this->actingAs($owner)->post(route('crm.billing.invoices.store'), ['contact_id' => $customer->id] + $input)
            ->assertSessionHasErrors('line_items.0.amount');
        $this->assertSame(0, BillingInvoice::query()->count());

        $input = $this->payload();
        $input['due_date'] = now('America/Chicago')->subDay()->toDateString();
        $invoice = app(SaveBillingInvoiceDraftAction::class)->handle($customer, $input);
        $this->post(route('crm.billing.invoices.issue', $invoice))->assertSessionHasErrors('due_date');
        $this->assertTrue($invoice->fresh()->isDraft());
        $this->assertSame(0, BillingPaymentRequest::query()->count());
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
            'due_date' => now('America/Chicago')->addDays(30)->toDateString(),
            'terms' => 'Net 30',
        ];
    }
}