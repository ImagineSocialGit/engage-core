<?php

namespace App\Support\ModuleIntegrations\Commerce\Messaging;

use App\Modules\Messaging\Support\BusinessMessageAuthoringContributor;
use App\Support\TokenContracts\Contracts\TokenContextProvider;
use App\Support\TokenContracts\Contracts\TokenSourceProvider;
use App\Support\TokenContracts\Data\TokenSourceDefinition;
use App\Modules\Commerce\Models\CommerceOrder;

final class CommerceReusableMessageAuthoringContributor extends BusinessMessageAuthoringContributor implements TokenContextProvider, TokenSourceProvider
{
    protected const MODULE = 'commerce';
    protected const LABEL = 'Commerce';
    protected const HELP = 'Prepare order confirmations, shipping updates and refund notices.';
    protected const SCOPE = 'commerce_orders';
    protected const SURFACE = 'commerce_orders';
    protected const DISPATCH = 'commerce_order';
    protected const BUSINESS_FIELDS = ['order.number', 'order.currency', 'order.total'];
    protected const USES = [
        'order_confirmation' => ['Confirm an order', 'Acknowledge an order placed by a customer.', 'order_confirmation', 'confirmation_messages'],
        'shipping_update' => ['Send a shipping update', 'Let a customer know about fulfillment or shipping progress.', 'order_shipping_update', 'confirmation_messages'],
        'refund_confirmation' => ['Confirm a refund', 'Tell a customer about a refund that has been processed.', 'order_refund_confirmation', 'confirmation_messages'],
    ];

    public function sources(): iterable
    {
        yield TokenSourceDefinition::modelColumn(
            token: 'order.number',
            owner: self::MODULE,
            label: 'Order number',
            description: 'The reference number of the customer order.',
            modelClass: CommerceOrder::class,
            column: 'order_number',
            example: '1042',
        );
        yield TokenSourceDefinition::modelColumn(
            token: 'order.currency',
            owner: self::MODULE,
            label: 'Order currency',
            description: 'The currency of the order.',
            modelClass: CommerceOrder::class,
            column: 'currency',
            example: 'USD',
        );
        yield TokenSourceDefinition::computed(
            token: 'order.total',
            owner: self::MODULE,
            label: 'Order total',
            description: 'The total amount of the order.',
            sourcePath: 'order.total',
            providerClass: CommerceMessageAmountTokenValueProvider::class,
            example: 'USD 150.00',
        );
    }
}
