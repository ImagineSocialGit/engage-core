<?php

namespace App\Modules\Billing\Services;

use App\Modules\Billing\Actions\IssueBillingInvoiceAction;
use App\Modules\Billing\Models\BillingInvoice;
use App\Modules\Billing\Models\BillingInvoiceSchedule;
use App\Modules\Core\Models\Contact;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class BillingInvoiceScheduleService
{
    public function __construct(private readonly BillingScheduleCalendar $calendar, private readonly IssueBillingInvoiceAction $issue) {}

    public function lines(BillingInvoiceSchedule $schedule, int $sequence): array
    {
        $lines = $schedule->invoice_snapshot['line_items'];
        return $schedule->kind === BillingInvoiceSchedule::KIND_INSTALLMENTS
            ? $this->calendar->installmentLines($lines, $schedule->installment_count, $sequence)
            : $lines;
    }

    private function following(BillingInvoiceSchedule $schedule, string $date, int $sequence): ?string
    {
        if ($schedule->installment_count !== null && $sequence >= $schedule->installment_count) {
            return null;
        }
        $recurrence = $schedule->recurrence;
        $next = $this->calendar->following(
            $recurrence['anchor'] ?? $schedule->starts_on->toDateString(),
            $recurrence,
            $date,
            $sequence - ($recurrence['sequence_offset'] ?? 0),
        );
        return $schedule->ends_on !== null && $next > $schedule->ends_on->toDateString() ? null : $next;
    }

    public function preview(BillingInvoiceSchedule $schedule, int $limit = 12): array
    {
        $date = $schedule->next_on?->toDateString();
        $sequence = $schedule->generated_count + 1;
        $rows = [];
        while ($date !== null && count($rows) < $limit) {
            $rows[] = ['date' => $date, 'sequence' => $sequence, 'total_cents' => array_sum(array_column($this->lines($schedule, $sequence), 'amount_cents'))];
            $date = $this->following($schedule, $date, $sequence++);
        }
        return $rows;
    }

    public function transition(BillingInvoiceSchedule $schedule, string $status): void
    {
        DB::transaction(function () use ($schedule, $status): void {
            $locked = BillingInvoiceSchedule::query()->whereKey($schedule->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->status === $status) {
                return;
            }
            if ($locked->isTerminal() || ! in_array($status, [BillingInvoiceSchedule::STATUS_ACTIVE, BillingInvoiceSchedule::STATUS_PAUSED, BillingInvoiceSchedule::STATUS_CANCELED], true)) {
                throw ValidationException::withMessages(['schedule' => 'This schedule cannot make that transition.']);
            }
            if ($status === BillingInvoiceSchedule::STATUS_ACTIVE && ($locked->contact_id === null || $locked->next_on === null
                || Contact::query()->whereKey($locked->contact_id)->lockForUpdate()->first() === null)) {
                throw ValidationException::withMessages(['schedule' => 'A current customer and a remaining invoice are required.']);
            }
            $locked->status = $status;
            if ($status === BillingInvoiceSchedule::STATUS_CANCELED) {
                $locked->next_on = null;
            }
            $locked->save();
        }, 3);
    }

    /** One occurrence per transaction: invoice, obligation and cursor commit together. */
    public function generateNext(int $scheduleId): ?BillingInvoice
    {
        return DB::transaction(function () use ($scheduleId): ?BillingInvoice {
            $schedule = BillingInvoiceSchedule::query()->whereKey($scheduleId)->lockForUpdate()->firstOrFail();
            if ($schedule->status !== BillingInvoiceSchedule::STATUS_ACTIVE || $schedule->next_on === null
                || $schedule->next_on->toDateString() > $schedule->today()) {
                return null;
            }
            $contact = $schedule->contact_id === null ? null : Contact::query()->whereKey($schedule->contact_id)->lockForUpdate()->first();
            if ($contact === null) {
                $schedule->update(['status' => BillingInvoiceSchedule::STATUS_PAUSED]);
                return null;
            }
            $sequence = $schedule->generated_count + 1;
            $date = $schedule->next_on->toDateString();
            $lines = $this->lines($schedule, $sequence);
            $snapshot = $schedule->invoice_snapshot;
            // The snapshot was validated at authoring. It contains no live pricing or settings references.
            $draft = BillingInvoice::query()->create([
                'contact_id' => $contact->getKey(), 'billing_invoice_schedule_id' => $schedule->getKey(),
                'scheduled_on' => $date, 'schedule_sequence' => $sequence, 'due_date' => null,
                'line_items' => $lines, 'total_cents' => array_sum(array_column($lines, 'amount_cents')),
            ] + $snapshot);
            $invoice = $this->issue->handle($draft);
            $next = $this->following($schedule, $date, $sequence);
            $schedule->update([
                'generated_count' => $sequence, 'next_on' => $next,
                'status' => $next === null ? BillingInvoiceSchedule::STATUS_COMPLETED : BillingInvoiceSchedule::STATUS_ACTIVE,
            ]);
            return $invoice;
        }, 3);
    }
}