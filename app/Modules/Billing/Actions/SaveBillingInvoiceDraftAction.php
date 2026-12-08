<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Models\BillingInvoice;
use App\Modules\Billing\Models\BillingInvoiceSettings;
use App\Modules\Core\Models\Contact;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class SaveBillingInvoiceDraftAction
{
    /**
     * Accept decimal strings for authoring, then persist only integer minor units.
     * The supplied Contact is selected by the calling, authorized workspace.
     */
    public function handle(Contact $contact, array $input, ?BillingInvoice $invoice = null): BillingInvoice
    {
        if (! $contact->exists || $contact->getKey() === null) {
            throw ValidationException::withMessages(['contact_id' => 'A saved customer is required.']);
        }

        $snapshot = $this->snapshot($input);

        return DB::transaction(function () use ($contact, $snapshot, $invoice): BillingInvoice {
            $customer = Contact::query()->whereKey($contact->getKey())->lockForUpdate()->firstOrFail();
            $draft = $invoice === null
                ? new BillingInvoice
                : BillingInvoice::query()->whereKey($invoice->getKey())->lockForUpdate()->firstOrFail();

            if (! $draft->isDraft()) {
                throw ValidationException::withMessages(['invoice' => 'Issued invoices cannot be edited.']);
            }

            if ($draft->exists && (int) $draft->contact_id !== (int) $customer->getKey()) {
                throw ValidationException::withMessages(['contact_id' => 'The draft customer cannot be changed.']);
            }

            if (! $draft->exists) {
                $draft->branding = BillingInvoiceSettings::current()->branding;
            }

            $draft->fill([
                'contact_id' => $customer->getKey(),
                'due_date' => null,
            ] + $snapshot)->save();

            return $draft->refresh();
        });
    }

    /** Shared authoring validation for standalone invoices and schedule templates. */
    public function snapshot(array $input): array
    {
        $validated = Validator::make($input, [
            'issuer' => ['required', 'array:name,email,address'],
            'issuer.name' => ['required', 'string', 'max:200'],
            'issuer.email' => ['nullable', 'email', 'max:254'],
            'issuer.address' => ['nullable', 'string', 'max:2000'],
            'recipient' => ['required', 'array:name,email,address'],
            'recipient.name' => ['required', 'string', 'max:200'],
            'recipient.email' => ['nullable', 'email', 'max:254'],
            'recipient.address' => ['nullable', 'string', 'max:2000'],
            'line_items' => ['required', 'array', 'min:1', 'max:50'],
            'line_items.*' => ['required', 'array:description,amount'],
            'line_items.*.description' => ['required', 'string', 'max:500'],
            'line_items.*.amount' => ['required', 'string', 'regex:/^\d{1,7}(?:\.\d{1,2})?$/D'],
            'terms' => ['nullable', 'string', 'max:4000'],
        ])->validate();

        foreach (['issuer', 'recipient'] as $party) {
            if (trim($validated[$party]['name']) === '') {
                throw ValidationException::withMessages([$party.'.name' => 'A name is required.']);
            }
            $validated[$party]['name'] = trim($validated[$party]['name']);
        }

        $lines = [];
        $total = 0;
        foreach (array_values($validated['line_items']) as $line) {
            $amount = BillingInvoice::parseCents($line['amount']);
            if ($amount < 1 || trim($line['description']) === '') {
                throw ValidationException::withMessages([
                    'line_items' => 'Each line requires a description and positive amount.',
                ]);
            }
            $lines[] = ['description' => trim($line['description']), 'amount_cents' => $amount];
            $total += $amount;
        }

        return [
            'currency' => 'USD',
            'issuer' => $validated['issuer'],
            'recipient' => $validated['recipient'],
            'line_items' => $lines,
            'total_cents' => $total,
            'terms' => $validated['terms'] ?? null,
        ];
    }
}