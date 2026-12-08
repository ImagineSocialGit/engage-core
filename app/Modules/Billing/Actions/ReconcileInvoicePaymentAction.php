<?php

namespace App\Modules\Billing\Actions;

use App\Models\User;
use App\Modules\Billing\Models\BillingInvoice;
use App\Modules\Billing\Models\BillingManualPaymentMethod;
use App\Modules\Billing\Models\BillingPayment;
use App\Modules\Billing\Models\BillingPaymentRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Record received funds or correct an erroneous manual entry, never move funds. */
final class ReconcileInvoicePaymentAction
{
    public const PROVIDER_KEY = 'manual_invoice';

    public function __construct(private readonly RecordBillingPaymentAction $record) {}

    public function receive(BillingInvoice $invoice, User $actor, array $input): BillingPayment
    {
        $data = Validator::make($input, [
            'payment_token' => ['required', 'string', 'uuid'],
            'amount' => ['required', 'string', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D'],
            'method' => ['required', 'string', 'max:64'],
            'received_date' => ['required', 'date_format:Y-m-d'],
            'reference' => ['nullable', 'string', 'max:200'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ])->validate();

        $amount = BillingInvoice::parseCents($data['amount']);
        if ($amount < 1) {
            throw ValidationException::withMessages(['amount' => 'Enter a positive payment amount.']);
        }
        if ($data['received_date'] > BillingInvoice::today() || $data['received_date'] < '1970-01-02') {
            throw ValidationException::withMessages(['received_date' => 'Enter a valid past or current payment date.']);
        }

        $facts = [
            'method' => $data['method'],
            'received_date' => $data['received_date'],
            'reference' => $this->optionalText($data['reference'] ?? null),
            'notes' => $this->optionalText($data['notes'] ?? null),
            'recorded_by_user_id' => (int) $actor->getKey(),
        ];

        return DB::transaction(function () use ($invoice, $data, $amount, $facts): BillingPayment {
            [$locked, $request] = $this->lockInvoiceAndRequest($invoice);
            $identity = 'invoice:'.$locked->getKey().':'.strtolower($data['payment_token']);
            $existing = $request->payments()->where('provider_key', self::PROVIDER_KEY)
                ->where('external_id', $identity)->lockForUpdate()->first();

            if ($existing !== null) {
                // Replaying a previously reversed entry must never restore its credit.
                foreach ($facts as $key => $value) {
                    if (($existing->meta[$key] ?? null) !== $value) {
                        throw ValidationException::withMessages(['payment_token' => 'This payment request was already used with different details. Reload the invoice to record another payment.']);
                    }
                }
                if ($existing->amount_cents !== $amount || $existing->currency !== $request->currency) {
                    throw ValidationException::withMessages(['payment_token' => 'This payment request was already used with different payment facts.']);
                }

                return $existing;
            }

            // Check current availability only for a new entry. Exact replays must survive settings changes.
            $method = BillingManualPaymentMethod::query()->whereKey($facts['method'])->lockForUpdate()->first();
            if ($method === null || ! $method->active || $method->getKey() !== $facts['method']) {
                throw ValidationException::withMessages(['method' => 'Select an active payment method.']);
            }
            if ($method->reference_required && $facts['reference'] === null) {
                throw ValidationException::withMessages(['reference' => 'This payment method requires a reference.']);
            }

            if ($amount > $request->outstandingCents()) {
                throw ValidationException::withMessages(['amount' => 'Payment cannot exceed the current outstanding balance.']);
            }

            $occurredAt = CarbonImmutable::createFromFormat('!Y-m-d', $facts['received_date'], config('client.timezone', 'UTC'))
                ->setTimezone(config('app.timezone', 'UTC'));

            return $this->record->handle(
                paymentRequest: $request,
                providerKey: self::PROVIDER_KEY,
                externalId: $identity,
                status: BillingPayment::STATUS_SUCCEEDED,
                amountCents: $amount,
                currency: $request->currency,
                occurredAt: $occurredAt,
                meta: $facts + ['method_label' => $method->label, 'recorded_at' => now()->toIso8601String()],
            );
        }, 3);
    }

    public function reverse(BillingInvoice $invoice, BillingPayment $payment, User $actor, array $input): BillingPayment
    {
        $data = Validator::make($input, [
            'reason' => ['required', 'string', 'max:1000'],
        ])->validate();
        $reason = trim($data['reason']);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'A correction reason is required.']);
        }

        return DB::transaction(function () use ($invoice, $payment, $actor, $reason): BillingPayment {
            [, $request] = $this->lockInvoiceAndRequest($invoice);
            $entry = $request->payments()->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();

            if ($entry->provider_key !== self::PROVIDER_KEY) {
                throw ValidationException::withMessages(['payment' => 'Provider-managed payments cannot be reversed manually.']);
            }
            $meta = $entry->meta ?? [];
            if ($entry->status === BillingPayment::STATUS_CANCELED && isset($meta['reversal'])) {
                // Exact retry is safe. A different correction cannot overwrite history.
                if (($meta['reversal']['reason'] ?? null) === $reason
                    && ($meta['reversal']['user_id'] ?? null) === (int) $actor->getKey()) {
                    return $entry;
                }
                throw ValidationException::withMessages(['payment' => 'This payment has already been reversed.']);
            }
            if ($entry->status !== BillingPayment::STATUS_SUCCEEDED) {
                throw ValidationException::withMessages(['payment' => 'Only a successful manual payment can be reversed.']);
            }

            $meta['reversal'] = [
                'reason' => $reason,
                'user_id' => (int) $actor->getKey(),
                'at' => now()->toIso8601String(),
            ];

            return $this->record->handle(
                paymentRequest: $request,
                providerKey: self::PROVIDER_KEY,
                externalId: $entry->external_id,
                status: BillingPayment::STATUS_CANCELED,
                amountCents: $entry->amount_cents,
                currency: $entry->currency,
                occurredAt: $entry->occurred_at,
                meta: $meta,
            );
        }, 3);
    }

    /** Lock the invoice before its obligation; share the payment writer's obligation lock. */
    private function lockInvoiceAndRequest(BillingInvoice $invoice): array
    {
        $locked = BillingInvoice::query()->whereKey($invoice->getKey())->lockForUpdate()->firstOrFail();
        if ($locked->isDraft() || $locked->billing_payment_request_id === null) {
            throw ValidationException::withMessages(['invoice' => 'Issue the invoice before recording payments.']);
        }
        $request = BillingPaymentRequest::query()->whereKey($locked->billing_payment_request_id)->lockForUpdate()->firstOrFail();

        return [$locked, $request];
    }

    private function optionalText(?string $value): ?string
    {
        $value = trim($value ?? '');

        return $value === '' ? null : $value;
    }
}