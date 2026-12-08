<?php

namespace App\Modules\Billing\Controllers\CRM;

use App\Http\Controllers\Controller;
use App\Modules\Billing\Models\BillingInvoice;
use App\Modules\Billing\Models\BillingInvoiceSettings;
use App\Modules\Billing\Models\BillingManualPaymentMethod;
use App\Modules\Billing\Services\BillingServiceTemplate;
use App\Modules\Billing\Services\BillingInvoiceDesign;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class BillingInvoiceSettingsController extends Controller
{
    public function edit(): View
    {
        return view('crm.billing.invoices.settings', [
            'settings' => BillingInvoiceSettings::current(),
            'paymentMethods' => BillingManualPaymentMethod::query()->ordered()->get(),
        ]);
    }

    public function update(Request $request, BillingInvoiceDesign $design): RedirectResponse
    {
        $data = $request->validate([
            'issuer' => ['required', 'array:name,email,address'],
            'issuer.name' => ['required', 'string', 'max:200'],
            'issuer.email' => ['nullable', 'email', 'max:254'],
            'issuer.address' => ['nullable', 'string', 'max:2000'],
            'terms' => ['nullable', 'string', 'max:4000'],
            'services' => ['nullable', 'array', 'max:100'],
            'services.*' => ['required', 'array:name,description,amount,parameterized'],
            'services.*.name' => ['nullable', 'string', 'max:120'],
            'services.*.parameterized' => ['sometimes', 'required', 'boolean'],
            'services.*.description' => ['required', 'string', 'max:500'],
            'services.*.amount' => ['required', 'string', 'regex:/^\d{1,7}(?:\.\d{1,2})?$/D'],
        ]);

        $services = [];
        foreach ($data['services'] ?? [] as $index => $service) {
            $amount = BillingInvoice::parseCents($service['amount']);
            if ($amount < 1 || trim($service['description']) === '') {
                throw ValidationException::withMessages(['services' => 'Each saved service needs a description and positive amount.']);
            }
            $description = trim($service['description']);
            $name = trim($service['name'] ?? '');
            $parameterized = (bool) ($service['parameterized'] ?? false);
            if ($parameterized) {
                try {
                    BillingServiceTemplate::variables($description);
                } catch (InvalidArgumentException $exception) {
                    throw ValidationException::withMessages(['services.'.$index.'.description' => $exception->getMessage()]);
                }
            }
            $entry = ['description' => $description, 'amount_cents' => $amount];
            if ($name !== '') {
                $entry['name'] = $name;
            }
            if ($parameterized) {
                $entry['parameterized'] = true;
            }
            $services[] = $entry;
        }

        // Retain compatibility for clients submitting the original branding fields.
        $branding = $design->validate($request, requireDesign: false);
        DB::transaction(function () use ($data, $services, $branding, $design): void {
            $settings = BillingInvoiceSettings::lockCurrent();
            $settings->fill([
                'issuer' => $data['issuer'],
                'terms' => $data['terms'] ?? null,
                'branding' => $design->apply($settings->branding, $branding),
                'services' => $services,
            ])->save();
        });

        return redirect()->route('crm.billing.invoices.settings.edit')->with('status', 'Billing settings saved.');
    }
}