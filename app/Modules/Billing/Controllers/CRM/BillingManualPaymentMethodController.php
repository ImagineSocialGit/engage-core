<?php

namespace App\Modules\Billing\Controllers\CRM;

use App\Http\Controllers\Controller;
use App\Modules\Billing\Models\BillingManualPaymentMethod;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class BillingManualPaymentMethodController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        BillingManualPaymentMethod::query()->create(['key' => (string) Str::uuid()] + $this->attributes($request));

        return $this->saved();
    }

    public function update(Request $request, string $method): RedirectResponse
    {
        $attributes = $this->attributes($request);
        DB::transaction(function () use ($method, $attributes): void {
            BillingManualPaymentMethod::query()->whereKey($method)->lockForUpdate()->firstOrFail()->update($attributes);
        });

        return $this->saved();
    }

    private function attributes(Request $request): array
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:65535'],
            'active' => ['required', 'boolean'],
            'reference_required' => ['required', 'boolean'],
        ]);
        $data['label'] = trim($data['label']);
        if ($data['label'] === '') {
            throw ValidationException::withMessages(['label' => 'Enter a method name.']);
        }

        return $data;
    }

    private function saved(): RedirectResponse
    {
        return redirect()->route('crm.billing.invoices.settings.edit')->with('status', 'Payment method saved.');
    }
}