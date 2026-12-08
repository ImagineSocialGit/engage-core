@php
    $manual = \App\Modules\Billing\Actions\ReconcileInvoicePaymentAction::class;
    $paymentModel = \App\Modules\Billing\Models\BillingPayment::class;
    $fieldClass = 'block w-full rounded-lg border border-slate-300 bg-white px-3 py-2';
@endphp
<x-ui.card>
    <h2 class="mb-4 text-lg font-semibold">Payment reconciliation</h2>
    <dl class="grid gap-4 sm:grid-cols-3">
        <div><dt class="text-sm text-slate-600">Invoice total (USD)</dt><dd class="text-xl font-semibold">{{ $invoice::formatCents($invoice->total_cents) }}</dd></div>
        <div><dt class="text-sm text-slate-600">Paid (USD)</dt><dd class="text-xl font-semibold">{{ $invoice::formatCents($invoice->paymentRequest->paid_cents) }}</dd></div>
        <div><dt class="text-sm text-slate-600">Outstanding (USD)</dt><dd class="text-xl font-semibold">{{ $invoice::formatCents($invoice->outstandingCents()) }}</dd></div>
    </dl>
</x-ui.card>
@if($invoice->outstandingCents() > 0 && $paymentMethods->isEmpty())
    <x-ui.card><p>No active manual payment methods. <a class="underline" href="{{ route('crm.billing.invoices.settings.edit') }}">Configure payment methods</a> before recording a receipt.</p></x-ui.card>
@elseif($invoice->outstandingCents() > 0)
    <x-ui.card>
        <h2 class="text-lg font-semibold">Record payment</h2>
        <p class="mt-1 text-sm text-slate-600">Record funds already received. This does not charge the customer.</p>
        <form class="mt-4 space-y-4" method="POST" action="{{ route('crm.billing.invoices.payments.store', $invoice) }}">
            @csrf
            <input type="hidden" name="payment_token" value="{{ old('payment_token', (string) \Illuminate\Support\Str::uuid()) }}">
            <div class="grid gap-4 md:grid-cols-3">
                <label class="space-y-1 text-sm font-medium">Amount (USD)
                    <input class="{{ $fieldClass }}" name="amount" type="text" inputmode="decimal" required maxlength="12" value="{{ old('amount', $invoice::formatCents($invoice->outstandingCents())) }}">
                </label>
                <label class="space-y-1 text-sm font-medium">Method
                    <select name="method" class="{{ $fieldClass }}" required>
                        <option value="">Select method</option>
                        @foreach($paymentMethods as $method)
                            <option value="{{ $method->getKey() }}" @selected(old('method') === $method->getKey())>{{ $method->label }}{{ $method->reference_required ? ' (reference required)' : '' }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="space-y-1 text-sm font-medium">Date received
                    <input type="date" name="received_date" class="{{ $fieldClass }}" required max="{{ $invoice::today() }}" value="{{ old('received_date', $invoice::today()) }}">
                </label>
            </div>
            <label class="block space-y-1 text-sm font-medium">Reference (required for some methods)
                <input name="reference" class="{{ $fieldClass }}" maxlength="200" value="{{ old('reference') }}">
            </label>
            <label class="block space-y-1 text-sm font-medium">Notes (optional)
                <textarea name="notes" class="{{ $fieldClass }}" rows="2" maxlength="2000">{{ old('notes') }}</textarea>
            </label>
            <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 font-semibold text-white">Record received payment</button>
        </form>
    </x-ui.card>
@endif
<x-ui.card>
    <h2 class="mb-4 text-lg font-semibold">Payment history</h2>
    @forelse($invoice->paymentRequest->payments as $payment)
        @php
            $isManual = $payment->provider_key === $manual::PROVIDER_KEY;
            $meta = $payment->meta ?? [];
            $reversal = $isManual ? ($meta['reversal'] ?? null) : null;
        @endphp
        <div class="border-t border-slate-200 py-4">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p class="font-semibold">{{ $isManual ? \App\Modules\Billing\Models\BillingManualPaymentMethod::recordedLabel($meta) : $payment->provider_key }}</p>
                    <p class="text-sm text-slate-600">{{ $isManual ? ($meta['received_date'] ?? '—') : ($payment->occurred_at?->copy()->setTimezone(config('client.timezone', 'UTC'))->toDateString() ?? '—') }}</p>
                </div>
                <div class="text-right">
                    <p class="font-semibold">{{ $payment->currency }} {{ $invoice::formatCents($payment->amount_cents) }}</p>
                    <p class="text-sm text-slate-600">{{ $reversal ? 'Reversed' : ucfirst($payment->status) }}</p>
                </div>
            </div>
            @if($isManual)
                @if(!empty($meta['reference']))<p class="mt-2 break-words text-sm">Reference: {{ $meta['reference'] }}</p>@endif
                @if(!empty($meta['notes']))<p class="mt-1 whitespace-pre-wrap break-words text-sm">{{ $meta['notes'] }}</p>@endif
                <p class="mt-1 text-xs text-slate-600">Recorded by user #{{ $meta['recorded_by_user_id'] ?? '—' }} at {{ $meta['recorded_at'] ?? '—' }}</p>
                @if($reversal)
                    <p class="mt-2 whitespace-pre-wrap break-words text-sm">Correction: {{ $reversal['reason'] }}</p>
                    <p class="text-xs text-slate-600">Reversed by user #{{ $reversal['user_id'] }} at {{ $reversal['at'] }}</p>
                @elseif($payment->status === $paymentModel::STATUS_SUCCEEDED)
                    <details class="mt-3">
                        <summary class="cursor-pointer text-sm font-semibold text-red-700">Reverse incorrect entry</summary>
                        <form method="POST" action="{{ route('crm.billing.invoices.payments.reverse', [$invoice, $payment]) }}" class="mt-3 space-y-2" onsubmit="return confirm('Reverse this recorded payment? The balance will increase. This does not refund or transfer money.')">
                            @csrf
                            <label class="block text-sm font-medium">Correction reason
                                <textarea name="reason" class="{{ $fieldClass }} mt-1" required maxlength="1000" rows="2"></textarea>
                            </label>
                            <button class="rounded-lg border border-red-600 px-3 py-2 text-sm font-semibold text-red-700">Reverse entry</button>
                        </form>
                    </details>
                @endif
            @endif
        </div>
    @empty
        <p class="text-sm text-slate-600">No payments recorded.</p>
    @endforelse
</x-ui.card>