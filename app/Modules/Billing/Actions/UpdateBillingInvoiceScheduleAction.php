<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Models\BillingInvoiceSchedule;
use App\Modules\Billing\Services\BillingInvoiceScheduleDefinition;
use App\Modules\Billing\Services\BillingScheduleCalendar;
use App\Modules\Core\Models\Contact;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Revise only unissued occurrences under the same lock as the generator. */
final class UpdateBillingInvoiceScheduleAction
{
    public function __construct(
        private readonly BillingInvoiceScheduleDefinition $definition,
        private readonly BillingScheduleCalendar $calendar,
    ) {}

    public function handle(BillingInvoiceSchedule $schedule, Contact $contact, array $input): BillingInvoiceSchedule
    {
        $revision = Validator::make($input, [
            'schedule_revision' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        ])->validate()['schedule_revision'];
        $data = $this->definition->validate($input);

        return DB::transaction(function () use ($schedule, $contact, $revision, $data): BillingInvoiceSchedule {
            $locked = BillingInvoiceSchedule::query()->whereKey($schedule->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->isTerminal() || $locked->next_on === null) {
                throw ValidationException::withMessages(['schedule' => 'Completed or canceled arrangements cannot be edited.']);
            }
            if (! hash_equals($locked->editRevision(), $revision)) {
                throw ValidationException::withMessages(['schedule_revision' => 'The arrangement changed while you were editing it. Reload the edit page and try again.']);
            }
            if ((int) $locked->contact_id !== (int) $contact->getKey()
                || Contact::query()->whereKey($contact->getKey())->lockForUpdate()->first() === null) {
                throw ValidationException::withMessages(['schedule' => 'The original customer must still be available.']);
            }
            if ($locked->generated_count > 0 && $data['kind'] !== $locked->kind) {
                throw ValidationException::withMessages(['arrangement' => 'The arrangement type cannot change after issuance.']);
            }
            $snapshot = $data['invoice_snapshot'];
            if ($locked->financialTermsLocked() && ($data['installment_count'] !== $locked->installment_count
                || $snapshot['line_items'] != $locked->invoice_snapshot['line_items'])) {
                throw ValidationException::withMessages(['line_items' => 'Issued installment arrangements retain their original services, total and installment count.']);
            }
            // Keep the original branding; settings updates never rewrite an established arrangement.
            $snapshot['branding'] = $locked->invoice_snapshot['branding'] ?? null;
            $oldRecurrence = $locked->recurrence;
            $oldDefinition = $oldRecurrence;
            unset($oldDefinition['anchor'], $oldDefinition['sequence_offset']);
            $anchor = $data['starts_on'];
            $timingChanged = $anchor !== $locked->editStartDate() || $data['recurrence'] != $oldDefinition;
            $next = $locked->next_on->toDateString();
            $recurrence = $oldRecurrence;
            if ($timingChanged) {
                $recurrence = $data['recurrence'];
                $next = $this->calendar->first($anchor, $recurrence);
                $last = $locked->invoices()->max('scheduled_on');
                if ($anchor < $locked->today() || ($last !== null && $next <= (string) $last)) {
                    throw ValidationException::withMessages(['starts_on' => 'Choose a current or future schedule date after the last issued occurrence.']);
                }
                if ($locked->generated_count > 0) {
                    // Start a new cadence segment without resetting the lifetime invoice sequence.
                    $recurrence['anchor'] = $anchor;
                    $recurrence['sequence_offset'] = $locked->generated_count;
                }
            }
            if ($data['ends_on'] !== null && $next > $data['ends_on']) {
                throw ValidationException::withMessages(['ends_on' => 'The arrangement must have at least one remaining occurrence. Cancel it instead to stop all future billing.']);
            }
            $locked->fill([
                'label' => $data['label'], 'kind' => $data['kind'],
                'starts_on' => $locked->generated_count > 0 ? $locked->starts_on->toDateString() : $anchor,
                'ends_on' => $data['ends_on'], 'installment_count' => $data['installment_count'],
                'recurrence' => $recurrence, 'next_on' => $next,
                'invoice_snapshot' => $snapshot,
            ])->save();

            return $locked->refresh();
        }, 3);
    }
}