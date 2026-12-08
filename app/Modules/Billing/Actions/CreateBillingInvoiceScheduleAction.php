<?php

namespace App\Modules\Billing\Actions;

use App\Models\User;
use App\Modules\Billing\Models\BillingInvoiceSchedule;
use App\Modules\Billing\Models\BillingInvoiceSettings;
use App\Modules\Billing\Services\BillingScheduleCalendar;
use App\Modules\Core\Models\Contact;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class CreateBillingInvoiceScheduleAction
{
    public function __construct(private readonly SaveBillingInvoiceDraftAction $drafts, private readonly BillingScheduleCalendar $calendar) {}

    public function handle(Contact $contact, User $actor, array $input): BillingInvoiceSchedule
    {
        $data = Validator::make($input, [
            'arrangement' => ['required', 'in:recurring,installments'],
            'schedule_token' => ['required', 'string', 'uuid'],
            'schedule_label' => ['required', 'string', 'max:150'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'recurrence_mode' => ['required', 'in:interval,annual_dates'],
            'interval' => ['required_if:recurrence_mode,interval', 'nullable', 'integer', 'min:1', 'max:120'],
            'interval_unit' => ['required_if:recurrence_mode,interval', 'nullable', 'in:days,weeks,months'],
            'annual_dates' => ['required_if:recurrence_mode,annual_dates', 'nullable', 'string', 'max:200'],
            'installment_count' => ['required_if:arrangement,installments', 'nullable', 'integer', 'min:2', 'max:120'],
        ])->validate();

        $snapshot = $this->drafts->snapshot($input);
        $label = trim($data['schedule_label']);
        if ($label === '') {
            throw ValidationException::withMessages(['schedule_label' => 'Enter a schedule name.']);
        }
        $installments = $data['arrangement'] === BillingInvoiceSchedule::KIND_INSTALLMENTS;
        $count = $installments ? (int) $data['installment_count'] : null;
        if ($installments && ($snapshot['total_cents'] < $count || $data['recurrence_mode'] !== 'interval' || ! empty($data['ends_on']))) {
            throw ValidationException::withMessages(['installment_count' => 'Installments require a positive amount for every payment, an interval, and no separate end date.']);
        }
        $recurrence = ['mode' => $data['recurrence_mode']];
        if ($recurrence['mode'] === 'annual_dates') {
            $dates = array_map('trim', explode(',', $data['annual_dates']));
            if (count($dates) > 24 || count(array_unique($dates)) !== count($dates)) {
                throw ValidationException::withMessages(['annual_dates' => 'Enter up to 24 distinct annual dates.']);
            }
            foreach ($dates as $date) {
                if (! preg_match('/^(\d{2})-(\d{2})$/D', $date, $parts) || ! checkdate((int) $parts[1], (int) $parts[2], 2000)) {
                    throw ValidationException::withMessages(['annual_dates' => 'Use valid MM-DD dates separated by commas.']);
                }
            }
            sort($dates, SORT_STRING);
            $recurrence['dates'] = $dates;
        } else {
            $recurrence += ['interval' => (int) $data['interval'], 'unit' => $data['interval_unit']];
        }
        $timezone = (string) config('client.timezone', 'UTC');
        $first = $this->calendar->first($data['starts_on'], $recurrence);
        $end = $data['ends_on'] ?? null;
        $facts = [
            'contact_id' => (int) $contact->getKey(), 'created_by_user_id' => (int) $actor->getKey(),
            'label' => $label, 'kind' => $data['arrangement'], 'timezone' => $timezone,
            'starts_on' => $data['starts_on'], 'ends_on' => $end, 'installment_count' => $count,
            'recurrence' => $recurrence,
        ];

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
                if ($data['starts_on'] < now($timezone)->toDateString() || ($end !== null && $first > $end)) {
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