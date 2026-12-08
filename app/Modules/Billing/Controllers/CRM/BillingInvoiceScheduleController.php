<?php

namespace App\Modules\Billing\Controllers\CRM;

use App\Http\Controllers\Controller;
use App\Modules\Billing\Actions\UpdateBillingInvoiceScheduleAction;
use App\Modules\Billing\Models\BillingInvoiceSettings;
use App\Modules\Billing\Models\BillingInvoiceSchedule;
use App\Modules\Billing\Models\BillingPaymentRequest;
use App\Modules\Billing\Services\BillingInvoiceScheduleService;
use App\Modules\Core\Access\Services\ContactVisibility;
use App\Modules\Core\Models\Contact;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class BillingInvoiceScheduleController extends Controller
{
    public function index(): View
    {
        return view('crm.billing.schedules.index', [
            'schedules' => BillingInvoiceSchedule::query()->latest('id')->paginate(30),
        ]);
    }

    public function show(BillingInvoiceSchedule $schedule, BillingInvoiceScheduleService $service): View
    {
        $totals = BillingPaymentRequest::query()->whereIn('id', $schedule->invoices()->select('billing_payment_request_id'))
            ->selectRaw('COALESCE(SUM(total_cents), 0) as issued_cents, COALESCE(SUM(paid_cents), 0) as paid_cents')->firstOrFail();
        return view('crm.billing.schedules.show', [
            'schedule' => $schedule,
            'preview' => $service->preview($schedule),
            'issuedCents' => (int) $totals->issued_cents, 'paidCents' => (int) $totals->paid_cents,
            'customerAvailable' => $schedule->contact()->exists(),
            'invoices' => $schedule->invoices()->with('paymentRequest')->latest('schedule_sequence')->paginate(30),
        ]);
    }

    public function edit(Request $request, BillingInvoiceSchedule $schedule, ContactVisibility $visibility): View
    {
        abort_if($schedule->isTerminal(), 409);
        $contact = $visibility->apply(Contact::query(), $request->user())->findOrFail($schedule->contact_id);

        return view('crm.billing.invoices.edit', [
            'invoice' => null, 'schedule' => $schedule, 'contact' => $contact,
            'settings' => BillingInvoiceSettings::current(),
        ]);
    }

    public function revise(Request $request, BillingInvoiceSchedule $schedule, ContactVisibility $visibility, UpdateBillingInvoiceScheduleAction $action): RedirectResponse
    {
        $contact = $visibility->apply(Contact::query(), $request->user())->findOrFail($schedule->contact_id);
        $action->handle($schedule, $contact, $request->all());

        return redirect()->route('crm.billing.schedules.show', $schedule);
    }

    public function update(Request $request, BillingInvoiceSchedule $schedule, ContactVisibility $visibility, BillingInvoiceScheduleService $service): RedirectResponse
    {
        $input = $request->validate(['status' => ['required', 'in:active,paused,canceled']]);
        if ($input['status'] === BillingInvoiceSchedule::STATUS_ACTIVE) {
            $visibility->apply(Contact::query(), $request->user())->findOrFail($schedule->contact_id);
        }
        $service->transition($schedule, $input['status']);
        return redirect()->route('crm.billing.schedules.show', $schedule);
    }
}