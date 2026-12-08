<?php

namespace Tests\Feature\Billing;

use App\Http\Middleware\ForceStagingAccess;
use App\Models\User;
use App\Modules\Billing\Actions\CreateBillingInvoiceScheduleAction;
use App\Modules\Billing\Actions\RecordBillingPaymentAction;
use App\Modules\Billing\Console\Commands\GenerateScheduledBillingInvoicesCommand;
use App\Modules\Billing\Models\BillingInvoice;
use App\Modules\Billing\Models\BillingInvoiceSchedule;
use App\Modules\Billing\Models\BillingInvoiceSettings;
use App\Modules\Billing\Models\BillingPayment;
use App\Modules\Billing\Models\BillingPaymentRequest;
use App\Modules\Billing\Providers\BillingModuleServiceProvider;
use App\Modules\Billing\Services\BillingInvoiceScheduleService;
use App\Modules\Core\Access\Models\UserAccessProfile;
use App\Modules\Core\Access\Services\UserAccessService;
use App\Modules\Core\Access\Support\AccessCapabilityRegistry;
use App\Modules\Core\Models\Contact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\TestCase;

final class BillingInvoiceScheduleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('modules.enabled', ['billing']);
        config()->set('client.timezone', 'America/Chicago');
        $this->app->register(BillingModuleServiceProvider::class, force: true);
        $this->app->forgetInstance(AccessCapabilityRegistry::class);
        $this->app->forgetInstance(UserAccessService::class);
        $this->withoutMiddleware(ForceStagingAccess::class);
        $this->withoutVite();
        $this->travelTo(now('America/Chicago')->setDate(2026, 12, 8)->setTime(12, 0));
    }

    public function test_owner_can_preview_activate_and_reconcile_an_installment_arrangement(): void
    {
        $owner = $this->user('owner');
        $contact = Contact::factory()->create();
        $payload = $this->payload($contact);
        $this->actingAs($owner)->get(route('crm.billing.invoices.create', ['contact_id' => $contact->id]))->assertOk();
        $this->post(route('crm.billing.invoices.store'), $payload)->assertRedirect();
        $schedule = BillingInvoiceSchedule::query()->sole();
        $this->post(route('crm.billing.invoices.store'), $payload)->assertRedirect(route('crm.billing.schedules.show', $schedule));
        $this->assertSame(1, BillingInvoiceSchedule::query()->count());
        $this->assertSame(BillingInvoiceSchedule::STATUS_PAUSED, $schedule->status);
        $this->assertSame(0, BillingInvoice::query()->count());
        $this->get(route('crm.billing.schedules.index'))->assertOk();
        $this->get(route('crm.billing.schedules.show', $schedule))->assertOk()
            ->assertViewHas('preview', fn ($rows) => array_column($rows, 'date') === ['2026-12-15', '2027-01-15', '2027-02-15', '2027-03-15']
                && array_sum(array_column($rows, 'total_cents')) === 20001);
        $this->post(route('crm.billing.invoices.store'), array_replace($payload, ['schedule_label' => 'Different']))->assertSessionHasErrors('schedule_token');
        $this->patch(route('crm.billing.schedules.update', $schedule), ['status' => 'active'])->assertRedirect();
        $this->assertNull(app(BillingInvoiceScheduleService::class)->generateNext($schedule->id));
        // Branding and customer snapshots were captured when the arrangement was authored.
        $contact->update(['name' => 'Changed name']);
        BillingInvoiceSettings::query()->create(['id' => 1, 'issuer' => ['name' => 'New issuer'], 'branding' => ['color' => '#abcdef'], 'services' => []]);
        $this->travelTo(now('America/Chicago')->setDate(2026, 12, 15)->setTime(0, 1));
        $this->assertSame(0, $this->runGenerator());
        $first = BillingInvoice::query()->sole();
        $this->assertSame(5001, $first->total_cents);
        $this->assertSame('2026-12-15', $first->scheduled_on->toDateString());
        $this->assertSame('2026-12-15', $first->issue_date->toDateString());
        $this->assertSame('Recipient', $first->recipient['name']);
        $this->assertSame(BillingInvoiceSettings::DEFAULT_COLOR, $first->brandColor());
        $this->assertSame(BillingInvoice::STATUS_OUTSTANDING, $first->status());
        $this->assertNull($first->due_date);
        $this->assertSame(0, $this->runGenerator());
        $this->assertSame(1, BillingInvoice::query()->count());
        $this->get(route('crm.billing.invoices.print', $first))->assertOk();
        app(RecordBillingPaymentAction::class)->handle($first->paymentRequest, 'fixture', 'first-installment', BillingPayment::STATUS_SUCCEEDED, 5001, 'USD');
        $this->get(route('crm.billing.schedules.show', $schedule))->assertOk()->assertViewHas('paidCents', 5001);
        $this->patch(route('crm.billing.schedules.update', $schedule), ['status' => 'paused'])->assertRedirect();
        $this->travelTo(now('America/Chicago')->setDate(2027, 3, 16)->setTime(12, 0));
        $this->assertSame(0, $this->runGenerator());
        $this->assertSame(1, BillingInvoice::query()->count());
        $this->patch(route('crm.billing.schedules.update', $schedule), ['status' => 'active'])->assertRedirect();
        $this->assertSame(0, $this->runGenerator());
        $schedule->refresh();
        $this->assertSame(BillingInvoiceSchedule::STATUS_COMPLETED, $schedule->status);
        $this->assertSame(4, $schedule->generated_count);
        $this->assertNull($schedule->next_on);
        $this->assertSame(20001, (int) $schedule->invoices()->sum('total_cents'));
        $this->assertSame(4, BillingPaymentRequest::query()->count());
        $this->assertSame(1, BillingPayment::query()->count());
        $this->assertSame('2027-01-15', $schedule->invoices()->where('schedule_sequence', 2)->sole()->scheduled_on->toDateString());
        $this->assertSame('2027-03-16', $schedule->invoices()->where('schedule_sequence', 2)->sole()->issue_date->toDateString());
        $this->assertSame(0, $this->runGenerator());
        $this->assertSame(4, $schedule->invoices()->count());
        $this->patch(route('crm.billing.schedules.update', $schedule), ['status' => 'active'])->assertSessionHasErrors('schedule');
    }

    public function test_explicit_annual_dates_respect_inclusive_end_and_local_timezone(): void
    {
        $owner = $this->user('owner');
        $contact = Contact::factory()->create();
        $input = array_replace($this->payload($contact), [
            'arrangement' => 'recurring', 'starts_on' => '2026-12-08', 'ends_on' => '2027-06-15',
            'recurrence_mode' => 'annual_dates', 'annual_dates' => '03-15, 06-15, 09-15, 12-15',
        ]);
        $schedule = app(CreateBillingInvoiceScheduleAction::class)->handle($contact, $owner, $input);
        $service = app(BillingInvoiceScheduleService::class);
        $this->assertSame(['2026-12-15', '2027-03-15', '2027-06-15'], array_column($service->preview($schedule), 'date'));
        $service->transition($schedule, 'active');
        $this->travelTo(now('UTC')->setDate(2026, 12, 15)->setTime(3, 0)); // Still Dec 14 in Chicago.
        $this->assertSame(0, $this->runGenerator());
        $this->assertSame(0, $schedule->invoices()->count());
        $this->travelTo(now('America/Chicago')->setDate(2027, 6, 15)->setTime(0, 1));
        $this->assertSame(0, $this->runGenerator());
        $this->assertSame(3, $schedule->invoices()->count());
        $this->assertSame(60003, (int) $schedule->invoices()->sum('total_cents'));
        $this->assertSame(BillingInvoiceSchedule::STATUS_COMPLETED, $schedule->fresh()->status);
    }

    public function test_cancellation_customer_removal_and_module_gating_prevent_generation(): void
    {
        $owner = $this->user('owner');
        $contact = Contact::factory()->create();
        $create = app(CreateBillingInvoiceScheduleAction::class);
        $service = app(BillingInvoiceScheduleService::class);
        $schedule = $create->handle($contact, $owner, $this->payload($contact));
        $service->transition($schedule, 'active');
        $this->actingAs($this->user('member'))->get(route('crm.billing.schedules.show', $schedule))->assertForbidden();
        $this->patch(route('crm.billing.schedules.update', $schedule), ['status' => 'canceled'])->assertForbidden();
        $this->travelTo(now('America/Chicago')->setDate(2026, 12, 15)->setTime(12, 0));
        config()->set('modules.enabled', []);
        $this->assertSame(0, $this->runGenerator());
        $this->assertSame(0, $schedule->invoices()->count());
        config()->set('modules.enabled', ['billing']);
        $this->assertSame(0, $this->runGenerator());
        $service->transition($schedule, 'canceled');
        $this->travelTo(now('America/Chicago')->setDate(2027, 1, 16)->setTime(12, 0));
        $this->assertSame(0, $this->runGenerator());
        $this->assertSame(1, $schedule->invoices()->count());
        $other = $create->handle($contact, $owner, array_replace($this->payload($contact), ['starts_on' => '2027-01-16']));
        $service->transition($other, 'active');
        $contact->delete();
        $this->assertSame(0, $this->runGenerator());
        $this->assertSame(BillingInvoiceSchedule::STATUS_PAUSED, $other->fresh()->status);
        $this->assertSame(0, $other->invoices()->count());
    }

    public function test_expanded_service_lines_are_copied_into_recurring_invoices_not_resolved_from_current_settings(): void
    {
        $owner = $this->user('owner');
        $contact = Contact::factory()->create();
        $this->actingAs($owner);
        $settings = [
            'issuer' => ['name' => 'Issuer'], 'color' => '#123456',
            'services' => [['name' => 'Hosting', 'description' => '{{domain}} - Hosting', 'amount' => '10.00', 'parameterized' => '1']],
        ];
        $this->put(route('crm.billing.invoices.settings.update'), $settings)->assertRedirect();
        $lines = [
            ['description' => 'example.com - Hosting', 'amount' => '10.00'],
            ['description' => 'example.org - Hosting', 'amount' => '10.00'],
        ];
        $this->post(route('crm.billing.invoices.store'), array_replace($this->payload($contact), [
            'arrangement' => 'recurring', 'interval' => 3, 'line_items' => $lines,
        ]))->assertRedirect();
        $schedule = BillingInvoiceSchedule::query()->sole();
        $this->patch(route('crm.billing.schedules.update', $schedule), ['status' => 'active'])->assertRedirect();
        $settings['services'][0]['amount'] = '25.00';
        $settings['services'][0]['description'] = '{{domain}} - New hosting';
        $this->put(route('crm.billing.invoices.settings.update'), $settings)->assertRedirect();
        $this->travelTo(now('America/Chicago')->setDate(2026, 12, 15)->setTime(12, 0));
        $this->assertSame(0, $this->runGenerator());
        $invoice = $schedule->invoices()->sole();
        $this->assertSame(2000, $invoice->total_cents);
        $this->assertSame(array_column($lines, 'description'), array_column($invoice->line_items, 'description'));
        $this->assertSame([1000, 1000], array_column($invoice->line_items, 'amount_cents'));
    }

    public function test_invalid_schedule_never_creates_an_invoice_or_arrangement(): void
    {
        $owner = $this->user('owner');
        $contact = Contact::factory()->create();
        $this->actingAs($owner);
        $this->post(route('crm.billing.invoices.store'), array_replace($this->payload($contact), ['line_items' => [['description' => 'Tiny', 'amount' => '0.01']]]))->assertSessionHasErrors('installment_count');
        $this->post(route('crm.billing.invoices.store'), array_replace($this->payload($contact), ['arrangement' => 'recurring', 'recurrence_mode' => 'annual_dates', 'annual_dates' => '02-30']))->assertSessionHasErrors('annual_dates');
        $this->post(route('crm.billing.invoices.store'), array_replace($this->payload($contact), ['starts_on' => '2026-12-07']))->assertSessionHasErrors('starts_on');
        $this->assertSame(0, BillingInvoiceSchedule::query()->count());
        $this->assertSame(0, BillingInvoice::query()->count());
    }

    private function runGenerator(): int
    {
        $command = app(GenerateScheduledBillingInvoicesCommand::class);
        $command->setLaravel($this->app);
        return (new CommandTester($command))->execute([]);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        UserAccessProfile::query()->create(['user_id' => $user->id, 'role_key' => $role, 'is_active' => true]);
        return $user;
    }

    private function payload(Contact $contact): array
    {
        return [
            'contact_id' => $contact->id,
            'arrangement' => 'installments', 'schedule_token' => (string) Str::uuid(), 'schedule_label' => 'Website project',
            'starts_on' => '2026-12-15', 'recurrence_mode' => 'interval', 'interval' => 1, 'interval_unit' => 'months', 'installment_count' => 4,
            'issuer' => ['name' => 'Issuer'], 'recipient' => ['name' => 'Recipient'],
            'line_items' => [['description' => 'Design', 'amount' => '100.01'], ['description' => 'Development', 'amount' => '100.00']],
            'terms' => 'Payment by transfer',
        ];
    }
}