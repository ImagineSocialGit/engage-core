<?php

namespace App\Modules\Billing\Access;

use App\Modules\Core\Access\Contracts\AccessCapabilityContributor;
use App\Modules\Core\Access\Data\AccessCapabilityDefinition;

final class BillingAccessCapabilityContributor implements AccessCapabilityContributor
{
    public const MANAGE_INVOICES = 'billing.invoices.manage';

    public function capabilities(): array
    {
        return [
            new AccessCapabilityDefinition(
                key: self::MANAGE_INVOICES,
                label: 'Manage invoices',
                description: 'Access all invoice records, including historical recipient details, and author and issue invoices.',
                module: 'billing',
            ),
        ];
    }
}