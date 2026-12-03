<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Models\BillingCollectionRequirement;
use App\Modules\Billing\Models\BillingInvoice;
use App\Modules\Billing\Models\BillingPrice;
use App\Modules\Core\Models\Contact;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class IssueBillingInvoiceAction
{
    public function __construct(private readonly CreateBillingPaymentRequestAction $createRequest) {}

    public function handle(BillingInvoice $invoice): BillingInvoice
    {
        return DB::transaction(function () use ($invoice): BillingInvoice {
            // Match the draft writer's lock order (Contact, then invoice).
            $contact = Contact::query()->whereKey($invoice->contact_id)->lockForUpdate()->first();
            $locked = BillingInvoice::query()->whereKey($invoice->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->isDraft()) {
                return $locked;
            }

            if ($contact === null || (int) $locked->contact_id !== (int) $contact->getKey()) {
                throw ValidationException::withMessages(['invoice' => 'A current customer is required to issue this invoice.']);
            }

            $today = BillingInvoice::today();
            if ($locked->due_date->toDateString() < $today) {
                throw ValidationException::withMessages(['due_date' => 'The due date cannot precede the issue date.']);
            }

            $price = BillingPrice::query()->create([
                'billable_type' => $locked->getMorphClass(),
                'billable_id' => $locked->getKey(),
                'key' => 'invoice',
                'status' => BillingPrice::STATUS_ACTIVE,
                'currency' => $locked->currency,
                'amount_cents' => $locked->total_cents,
            ]);

            BillingCollectionRequirement::query()->create([
                'billing_price_id' => $price->getKey(),
                'mode' => BillingCollectionRequirement::MODE_PAY_LATER,
            ]);

            $request = $this->createRequest->handle(price: $price, context: $locked, contact: $contact);

            $locked->forceFill([
                'number' => sprintf('INV-%08d', $locked->getKey()),
                'issue_date' => $today,
                'issued_at' => now(),
                'billing_payment_request_id' => $request->getKey(),
            ])->save();

            return $locked->refresh();
        });
    }
}