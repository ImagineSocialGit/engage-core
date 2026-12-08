<?php

namespace App\Modules\Billing\Services;

use App\Modules\Billing\Actions\SaveBillingInvoiceDraftAction;
use App\Modules\Billing\Models\BillingInvoiceSchedule;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Shared validation for new arrangements and revisions of future billing. */
final class BillingInvoiceScheduleDefinition
{
    public function __construct(private readonly SaveBillingInvoiceDraftAction $drafts) {}

    public function validate(array $input): array
    {
        $data = Validator::make($input, [
            'arrangement' => ['required', 'in:recurring,installments'],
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
        return [
            'label' => $label, 'kind' => $data['arrangement'],
            'starts_on' => $data['starts_on'], 'ends_on' => $data['ends_on'] ?? null,
            'installment_count' => $count, 'recurrence' => $recurrence,
            'invoice_snapshot' => $snapshot,
        ];
    }
}