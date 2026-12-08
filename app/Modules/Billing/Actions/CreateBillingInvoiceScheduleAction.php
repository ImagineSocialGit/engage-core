<?php

namespace App\Modules\Billing\Actions;

use App\Models\User;
use App\Modules\Billing\Models\BillingInvoiceSchedule;
use App\Modules\Billing\Models\BillingInvoiceSettings;
use App\Modules\Billing\Services\BillingScheduleCalendar;
use App\Modules\Billing\Services\BillingInvoiceScheduleDefinition;
use App\Modules\Core\Models\Contact;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class CreateBillingInvoiceScheduleAction
{
    public function __construct(private readonly BillingInvoiceScheduleDefinition $definition, private readonly BillingScheduleCalendar $calendar) {}

    public function handle(Contact $contact, User $actor, array $input): BillingInvoiceSchedule
    {
        $data = Validator::make($input, ['schedule_token' => ['required', 'string', 'uuid']])->validate();
        $definition = $this->definition->validate($input);
        $snapshot = $definition['invoice_snapshot'];
        unset($definition['invoice_snapshot']);
        $timezone = (string) config('client.timezone', 'UTC');
        $first = $this->calendar->first($definition['starts_on'], $definition['recurrence']);
        $end = $definition['ends_on'];
        $facts = [
            'contact_id' => (int) $contact->getKey(), 'created_by_user_id' => (int) $actor->getKey(),
            'timezone' => $timezone,
        ] + $definition;

        try {
            return DB::transaction(function () use ($contact, $data, $facts, $snapshot, $first, $end, $timezone): BillingInvoiceSchedule {
                Contact::query()->whereKey($contact->getKey())->lockForUpdate()->firstOrFail();
                $token = strtolower($data['schedule_token']);
                $existing = BillingInvoiceSchedule::query()->where('creation_token', $token)->first();
                if ($existing !== null) {
                    $original = $existing->invoice_snapshot;
                    unset($original['branding']);
                    $existingFacts = $existing->only(array_keys($facts));
                    $existingFacts['starts_on'] = $existing->starts_on->toDateString();
                    $existingFacts['ends_on'] = $existing->ends_on?->toDateString();
                    $existingFacts['contact_id'] = (int) $existing->contact_id;
                    $existingFacts['created_by_user_id'] = (int) $existing->created_by_user_id;
                    // JSON object key order is not a business fact (MySQL normalizes it).
                    if ($this->canonical($existingFacts) !== $this->canonical($facts)
                        || $this->canonical($original) !== $this->canonical($snapshot)) {
                        throw ValidationException::withMessages(['schedule_token' => 'This request already created a different schedule. Open a new invoice form.']);
                    }
                    return $existing;
                }
                if ($facts['starts_on'] < now($timezone)->toDateString() || ($end !== null && $first > $end)) {
                    throw ValidationException::withMessages(['starts_on' => 'Choose a current or future start with at least one scheduled invoice.']);
                }

                return BillingInvoiceSchedule::query()->create($facts + [
                    'creation_token' => $token, 'status' => BillingInvoiceSchedule::STATUS_PAUSED,
                    'next_on' => $first, 'generated_count' => 0,
                    'invoice_snapshot' => $snapshot + ['branding' => BillingInvoiceSettings::current()->branding],
                ]);
            }, 3);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $exception) {
            // Different customer locks may race on the same submitted token.
            throw ValidationException::withMessages(['schedule_token' => 'This request token has already been used. Open a new invoice form.']);
        }
    }

    private function canonical(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->canonical($item);
            }
        }
        return $value;
    }
}