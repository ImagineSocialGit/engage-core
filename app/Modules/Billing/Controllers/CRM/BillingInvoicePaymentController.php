<?php

namespace App\Modules\Billing\Controllers\CRM;

use App\Http\Controllers\Controller;
use App\Modules\Billing\Actions\ReconcileInvoicePaymentAction;
use App\Modules\Billing\Models\BillingInvoice;
use App\Modules\Billing\Models\BillingPayment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class BillingInvoicePaymentController extends Controller
{
    public function store(Request $request, BillingInvoice $invoice, ReconcileInvoicePaymentAction $reconcile): RedirectResponse
    {
        $reconcile->receive($invoice, $request->user(), $request->all());

        return redirect()->route('crm.billing.invoices.show', $invoice)->with('payment_notice', 'Payment record saved.');
    }

    public function reverse(Request $request, BillingInvoice $invoice, BillingPayment $payment, ReconcileInvoicePaymentAction $reconcile): RedirectResponse
    {
        $reconcile->reverse($invoice, $payment, $request->user(), $request->all());

        return redirect()->route('crm.billing.invoices.show', $invoice)->with('payment_notice', 'Payment entry reversed. No funds were transferred.');
    }
}