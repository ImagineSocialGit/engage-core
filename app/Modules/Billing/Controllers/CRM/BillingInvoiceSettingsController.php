<?php

namespace App\Modules\Billing\Controllers\CRM;

use App\Http\Controllers\Controller;
use App\Modules\Billing\Models\BillingInvoice;
use App\Modules\Billing\Models\BillingInvoiceSettings;
use App\Modules\Billing\Models\BillingManualPaymentMethod;
use App\Modules\Billing\Services\BillingServiceTemplate;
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

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'issuer' => ['required', 'array:name,email,address'],
            'issuer.name' => ['required', 'string', 'max:200'],
            'issuer.email' => ['nullable', 'email', 'max:254'],
            'issuer.address' => ['nullable', 'string', 'max:2000'],
            'terms' => ['nullable', 'string', 'max:4000'],
            'color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/D'],
            'logo' => ['nullable', 'file', 'image', 'mimes:png,jpg,jpeg', 'max:256', 'dimensions:max_width=1200,max_height=600'],
            'remove_logo' => ['nullable', 'boolean'],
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

        // Decode and re-encode only bounded raster images. Never persist or fetch a logo URL.
        $logo = null;
        if ($request->hasFile('logo')) {
            $bytes = file_get_contents($request->file('logo')->getRealPath());
            $image = $bytes === false ? false : @imagecreatefromstring($bytes);
            if ($image === false) {
                throw ValidationException::withMessages(['logo' => 'Unable to decode this image.']);
            }
            imagealphablending($image, false);
            imagesavealpha($image, true);
            ob_start();
            try {
                $ok = imagepng($image);
                $png = ob_get_contents();
            } finally {
                ob_end_clean();
                imagedestroy($image);
            }
            if (! $ok || ! is_string($png) || strlen($png) > 524288) {
                throw ValidationException::withMessages(['logo' => 'The processed logo is too large. Use a smaller image.']);
            }
            $logo = 'data:image/png;base64,'.base64_encode($png);
        }

        DB::transaction(function () use ($data, $services, $logo): void {
            // Atomic first-write initialization; lock the singleton before preserving/replacing its logo.
            $defaults = BillingInvoiceSettings::current();
            DB::table($defaults->getTable())->insertOrIgnore([
                'id' => BillingInvoiceSettings::PROFILE_ID,
                'issuer' => json_encode($defaults->issuer, JSON_THROW_ON_ERROR),
                'terms' => $defaults->terms,
                'due_days' => $defaults->due_days,
                'branding' => json_encode($defaults->branding, JSON_THROW_ON_ERROR),
                'services' => json_encode($defaults->services, JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $settings = BillingInvoiceSettings::query()->lockForUpdate()->findOrFail(BillingInvoiceSettings::PROFILE_ID);
            $previousLogo = $settings->branding['logo'] ?? null;
            $settings->fill([
                'issuer' => $data['issuer'],
                'terms' => $data['terms'] ?? null,
                'branding' => [
                    'color' => strtolower($data['color']),
                    'logo' => $logo ?? (! empty($data['remove_logo']) ? null : $previousLogo),
                ],
                'services' => $services,
            ])->save();
        });

        return redirect()->route('crm.billing.invoices.settings.edit')->with('status', 'Billing settings saved.');
    }
}