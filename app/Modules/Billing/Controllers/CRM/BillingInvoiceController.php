<?php

namespace App\Modules\Billing\Controllers\CRM;

use App\Http\Controllers\Controller;
use App\Modules\Billing\Actions\CreateBillingInvoiceScheduleAction;
use App\Modules\Billing\Actions\IssueBillingInvoiceAction;
use App\Modules\Billing\Actions\SaveBillingInvoiceDraftAction;
use App\Modules\Billing\Models\BillingInvoice;
use App\Modules\Billing\Models\BillingInvoiceSettings;
use App\Modules\Billing\Models\BillingManualPaymentMethod;
use App\Modules\Billing\Services\BillingInvoicePdfRenderer;
use App\Modules\Core\Access\Services\ContactVisibility;
use App\Modules\Core\Models\Contact;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class BillingInvoiceController extends Controller
{
    public function index(Request $request): View
    {
        $filter = $request->query('status', 'all');
        abort_unless(is_string($filter) && array_key_exists($filter, BillingInvoice::filters()), 422);

        return view('crm.billing.invoices.index', [
            'invoices' => BillingInvoice::query()->with('paymentRequest')->paymentFilter($filter)->latest('id')->paginate(30)->withQueryString(),
            'filter' => $filter,
        ]);
    }

    public function create(Request $request, ContactVisibility $visibility): View
    {
        $input = $request->validate(['q' => ['nullable', 'string', 'max:200'], 'contact_id' => ['nullable', 'integer', 'min:1']]);
        $query = $visibility->apply(Contact::query(), $request->user());
        $contact = isset($input['contact_id']) ? (clone $query)->findOrFail($input['contact_id']) : null;
        $search = trim($input['q'] ?? '');
        $contacts = $contact === null && $search !== ''
            ? $query->where(function ($query) use ($search): void {
                $query->where('name', 'like', '%'.$search.'%')
                    ->orWhere('first_name', 'like', '%'.$search.'%')
                    ->orWhere('last_name', 'like', '%'.$search.'%')
                    ->orWhere('email', 'like', '%'.$search.'%')
                    ->orWhere('phone', 'like', '%'.$search.'%');
            })->orderBy('name')->limit(50)->get()
            : collect();

        return view('crm.billing.invoices.edit', [
            'invoice' => null, 'contact' => $contact, 'contacts' => $contacts, 'search' => $search,
            'settings' => BillingInvoiceSettings::current(),
        ]);
    }

    public function store(Request $request, ContactVisibility $visibility, SaveBillingInvoiceDraftAction $save, CreateBillingInvoiceScheduleAction $createSchedule): RedirectResponse
    {
        $input = $request->validate(['contact_id' => ['required', 'integer', 'min:1'], 'arrangement' => ['nullable', 'in:single,recurring,installments']]);
        $contact = $visibility->apply(Contact::query(), $request->user())->findOrFail($input['contact_id']);
        if (($input['arrangement'] ?? 'single') !== 'single') {
            $schedule = $createSchedule->handle($contact, $request->user(), $request->all());
            return redirect()->route('crm.billing.schedules.show', $schedule);
        }
        $invoice = $save->handle($contact, $request->all());

        return redirect()->route('crm.billing.invoices.show', $invoice);
    }

    public function show(BillingInvoice $invoice): View
    {
        return view('crm.billing.invoices.show', [
            'invoice' => $invoice->load(['paymentRequest.payments' => fn ($query) => $query->latest('id')]),
            'paymentMethods' => BillingManualPaymentMethod::query()->where('active', true)->ordered()->get(),
        ]);
    }

    public function edit(Request $request, BillingInvoice $invoice, ContactVisibility $visibility): View
    {
        abort_unless($invoice->isDraft(), 409);
        $contact = $visibility->apply(Contact::query(), $request->user())->findOrFail($invoice->contact_id);

        return view('crm.billing.invoices.edit', ['invoice' => $invoice, 'contact' => $contact, 'settings' => BillingInvoiceSettings::current()]);
    }

    public function update(Request $request, BillingInvoice $invoice, ContactVisibility $visibility, SaveBillingInvoiceDraftAction $save): RedirectResponse
    {
        abort_unless($invoice->isDraft(), 409);
        $contact = $visibility->apply(Contact::query(), $request->user())->findOrFail($invoice->contact_id);
        $save->handle($contact, $request->all(), $invoice);

        return redirect()->route('crm.billing.invoices.show', $invoice);
    }

    public function issue(Request $request, BillingInvoice $invoice, ContactVisibility $visibility, IssueBillingInvoiceAction $issue): RedirectResponse
    {
        if ($invoice->isDraft()) {
            $visibility->apply(Contact::query(), $request->user())->findOrFail($invoice->contact_id);
        }
        $issue->handle($invoice);

        return redirect()->route('crm.billing.invoices.show', $invoice);
    }

    public function pdf(BillingInvoice $invoice, BillingInvoicePdfRenderer $renderer): Response
    {
        abort_if($invoice->isDraft(), 409);

        return response($renderer->render($invoice), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$invoice->number.'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    public function print(BillingInvoice $invoice): Response
    {
        abort_if($invoice->isDraft(), 409);

        return response()->view('crm.billing.invoices.print', ['invoice' => $invoice])
            ->header('Cache-Control', 'private, no-store')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}