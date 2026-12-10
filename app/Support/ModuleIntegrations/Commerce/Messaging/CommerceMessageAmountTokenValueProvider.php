<?php

namespace App\Support\ModuleIntegrations\Commerce\Messaging;

use App\Modules\Commerce\Models\CommerceOrder;
use App\Support\TokenContracts\Contracts\ComputedTokenValueProvider;

/** Resolves a display amount only from the record explicitly supplied by the caller. */
final class CommerceMessageAmountTokenValueProvider implements ComputedTokenValueProvider
{
    public function value(string $sourcePath, array $context): mixed
    {
        $record = $context['order'] ?? null;
        if ($sourcePath !== 'order.total' || ! $record instanceof CommerceOrder
            || $record->total_cents === null || ! filled($record->currency)) {
            return null;
        }

        return strtoupper((string) $record->currency).' '.number_format($record->total_cents / 100, 2, '.', ',');
    }
}
