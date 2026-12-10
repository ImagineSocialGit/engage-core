<?php

namespace App\Support\ModuleIntegrations\Billing\Messaging;

use App\Modules\Messaging\Support\BusinessMessageAuthoringContributor;
use App\Support\TokenContracts\Contracts\TokenContextProvider;
use App\Support\TokenContracts\Contracts\TokenSourceProvider;
use App\Support\TokenContracts\Data\TokenSourceDefinition;
use App\Modules\Billing\Models\BillingInvoice;

final class BillingReusableMessageAuthoringContributor extends BusinessMessageAuthoringContributor implements TokenContextProvider, TokenSourceProvider
{
    protected const MODULE = 'billing';
    protected const LABEL = 'Billing';
    protected const HELP = 'Prepare messages for invoices, payment confirmations and payment reminders.';
    protected const SCOPE = 'billing_invoices';
    protected const SURFACE = 'billing_invoices';
    protected const DISPATCH = 'billing_invoice';
    protected const BUSINESS_FIELDS = ['invoice.number', 'invoice.currency', 'invoice.total', 'invoice.outstanding_balance'];
    protected const USES = [
        'invoice' => ['Send an invoice', 'Let a customer know their invoice is ready.', 'invoice_message', 'confirmation_messages'],
        'payment_confirmation' => ['Confirm a payment', 'Thank a customer and acknowledge a payment already received.', 'invoice_payment_confirmation', 'confirmation_messages'],
        'payment_reminder' => ['Remind someone about a payment', 'Follow up about an invoice with an outstanding balance.', 'invoice_payment_reminder', 'reminders'],
    ];

    public function sources(): iterable
    {
        yield TokenSourceDefinition::modelColumn(
            token: 'invoice.number',
            owner: self::MODULE,
            label: 'Invoice number',
            description: 'The number assigned to the issued invoice.',
            modelClass: BillingInvoice::class,
            column: 'number',
            example: 'INV-0042',
        );
        yield TokenSourceDefinition::modelColumn(
            token: 'invoice.currency',
            owner: self::MODULE,
            label: 'Invoice currency',
            description: 'The currency of the invoice.',
            modelClass: BillingInvoice::class,
            column: 'currency',
            example: 'USD',
        );
        yield TokenSourceDefinition::computed(
            token: 'invoice.total',
            owner: self::MODULE,
            label: 'Invoice total',
            description: 'The total amount on the invoice.',
            sourcePath: 'invoice.total',
            providerClass: BillingMessageAmountTokenValueProvider::class,
            example: 'USD 150.00',
        );
        yield TokenSourceDefinition::computed(
            token: 'invoice.outstanding_balance',
            owner: self::MODULE,
            label: 'Outstanding balance',
            description: 'The amount still owed on the issued invoice.',
            sourcePath: 'invoice.outstanding_balance',
            providerClass: BillingMessageAmountTokenValueProvider::class,
            example: 'USD 75.00',
        );
    }
}
