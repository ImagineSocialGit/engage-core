<?php

namespace App\Modules\Billing\Controllers\CRM;

use App\Http\Controllers\Controller;
use App\Modules\Billing\Models\BillingInvoice;
use App\Modules\Billing\Models\BillingInvoiceSettings;
use App\Modules\Billing\Services\BillingInvoiceDesign;
use App\Modules\Billing\Services\BillingInvoicePdfRenderer;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class BillingInvoiceDesignController extends Controller
{
    public function edit(): View
    {
        $settings = BillingInvoiceSettings::current();

        return view('crm.billing.invoices.design', [
            'settings' => $settings,
            'design' => BillingInvoiceDesign::options($settings->branding),
        ]);
    }

    public function update(Request $request, BillingInvoiceDesign $design): RedirectResponse
    {
        $data = $design->validate($request);
        DB::transaction(function () use ($design, $data): void {
            $settings = BillingInvoiceSettings::lockCurrent();
            $settings->update(['branding' => $design->apply($settings->branding, $data)]);
        });

        return redirect()->route('crm.billing.invoices.design.edit')->with('status', 'Invoice design saved.');
    }

    public function preview(Request $request, BillingInvoiceDesign $design, BillingInvoicePdfRenderer $renderer): Response
    {
        $settings = BillingInvoiceSettings::current();
        try {
            $branding = $request->isMethod('POST')
                ? $design->apply($settings->branding, $design->validate($request))
                : $settings->branding;
        } catch (ValidationException $exception) {
            // This request targets the preview frame, not the editor page.
            return response(implode("\n", array_merge(...array_values($exception->errors()))), 422, [
                'Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }
        $issuer = $settings->issuer ?? [];
        if (trim((string) ($issuer['name'] ?? '')) === '') {
            $issuer = array_replace(['name' => 'Example business', 'email' => 'billing@example.test', 'address' => '100 Example Street'], array_filter($issuer));
        }
        // Never persist a sample or attach it to a real customer or payment obligation.
        $invoice = new BillingInvoice([
            'number' => 'SAMPLE', 'currency' => 'USD', 'issue_date' => BillingInvoice::today(),
            'issuer' => $issuer,
            'recipient' => ['name' => 'Example customer', 'email' => 'customer@example.test', 'address' => "200 Example Avenue\nSample City, ST 00000"],
            'line_items' => [
                ['description' => 'example.com — Website hosting and updates', 'amount_cents' => 1000],
                ['description' => 'example.org — Website hosting and updates', 'amount_cents' => 1000],
                ['description' => 'Website maintenance', 'amount_cents' => 7500],
            ],
            'total_cents' => 9500, 'terms' => $settings->terms, 'branding' => $branding,
        ]);
        $disposition = $request->boolean('download') ? 'attachment' : 'inline';

        return response($renderer->renderSample($invoice), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition.'; filename="invoice-design-sample.pdf"',
            'Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow',
            'X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'SAMEORIGIN',
        ]);
    }
}