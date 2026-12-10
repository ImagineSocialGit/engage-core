<?php

namespace App\Support\ModuleIntegrations\Billing\Messaging;

use App\Modules\Billing\Models\BillingInvoice;
use App\Modules\Billing\Models\BillingPaymentRequest;
use App\Support\TokenContracts\Contracts\ComputedTokenValueProvider;

/** Resolves a display amount only from the record explicitly supplied by the caller. */
final class BillingMessageAmountTokenValueProvider implements ComputedTokenValueProvider
{
    public function value(string $sourcePath, array $context): mixed
    {
        $record = $context['invoice'] ?? null;
        if (! $record instanceof BillingInvoice || ! filled($record->currency)) {
            return null;
        }

        // The caller must supply the payment relationship; never look up another record.
        $cents = match ($sourcePath) {
            'invoice.total' => $record->total_cents,
            'invoice.outstanding_balance' => ! $record->isDraft()
                && $record->relationLoaded('paymentRequest')
                && $record->paymentRequest instanceof BillingPaymentRequest
                    ? $record->outstandingCents()
                    : null,
            default => null,
        };

        return $cents === null ? null : strtoupper((string) $record->currency).' '.number_format($cents / 100, 2, '.', ',');
    }
}
