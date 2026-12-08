<?php

namespace App\Modules\Billing\Services;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Calendar dates, not elapsed durations. All arithmetic is on UTC date-only values. */
final class BillingScheduleCalendar
{
    public function first(string $anchor, array $recurrence): string
    {
        return $recurrence['mode'] === 'annual_dates'
            ? $this->annualOnOrAfter($anchor, $recurrence['dates'])
            : $anchor;
    }

    /** $generatedCount is the number already issued, including $previous. */
    public function following(string $anchor, array $recurrence, string $previous, int $generatedCount): string
    {
        if ($recurrence['mode'] === 'annual_dates') {
            return $this->annualOnOrAfter($this->date($previous)->modify('+1 day')->format('Y-m-d'), $recurrence['dates']);
        }

        $offset = $recurrence['interval'] * $generatedCount;
        $start = $this->date($anchor);
        if ($recurrence['unit'] === 'days' || $recurrence['unit'] === 'weeks') {
            $days = $offset * ($recurrence['unit'] === 'weeks' ? 7 : 1);
            return $start->modify('+'.$days.' days')->format('Y-m-d');
        }

        if ($recurrence['unit'] !== 'months') {
            throw new InvalidArgumentException('Unsupported calendar interval.');
        }

        // Always use the original anchor day, not the previous shortened month.
        $month = $start->modify('first day of this month')->modify('+'.$offset.' months');
        $day = min((int) $start->format('j'), (int) $month->format('t'));

        return $month->setDate((int) $month->format('Y'), (int) $month->format('n'), $day)->format('Y-m-d');
    }

    private function annualOnOrAfter(string $start, array $dates): string
    {
        sort($dates, SORT_STRING);
        $year = (int) substr($start, 0, 4);
        // February 29 as an explicit calendar date is skipped in non-leap years.
        for ($candidateYear = $year; $candidateYear <= $year + 8; $candidateYear++) {
            foreach ($dates as $monthDay) {
                [$month, $day] = array_map('intval', explode('-', $monthDay));
                $candidate = sprintf('%04d-%02d-%02d', $candidateYear, $month, $day);
                if (checkdate($month, $day, $candidateYear) && $candidate >= $start) {
                    return $candidate;
                }
            }
        }

        throw new InvalidArgumentException('No valid annual calendar date.');
    }

    private function date(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    /** Distribute each service across installments, preserving both line and invoice totals. */
    public function installmentLines(array $lines, int $count, int $sequence): array
    {
        if ($count < 1 || $sequence < 1 || $sequence > $count) {
            throw new InvalidArgumentException('Invalid installment sequence.');
        }
        $result = [];
        $offset = 0;
        foreach ($lines as $line) {
            $amount = $line['amount_cents'];
            $remainder = $amount % $count;
            $position = ($sequence - 1 - $offset + $count) % $count;
            $share = intdiv($amount, $count) + ($position < $remainder ? 1 : 0);
            $offset = ($offset + $remainder) % $count;
            if ($share > 0) {
                $result[] = ['description' => $line['description'], 'amount_cents' => $share];
            }
        }

        return $result;
    }
}