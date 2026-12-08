<?php

namespace Tests\Unit\Billing;

use App\Modules\Billing\Services\BillingScheduleCalendar;
use PHPUnit\Framework\TestCase;

final class BillingScheduleCalendarTest extends TestCase
{
    public function test_month_intervals_restore_anchor_after_short_months(): void
    {
        $calendar = new BillingScheduleCalendar;
        $monthly = ['mode' => 'interval', 'interval' => 1, 'unit' => 'months'];
        $this->assertSame('2027-02-28', $calendar->following('2027-01-31', $monthly, '2027-01-31', 1));
        $this->assertSame('2027-03-31', $calendar->following('2027-01-31', $monthly, '2027-02-28', 2));
        $this->assertSame('2028-02-29', $calendar->following('2027-01-31', $monthly, '2028-01-31', 13));
        $annual = ['mode' => 'interval', 'interval' => 12, 'unit' => 'months'];
        $this->assertSame('2029-02-28', $calendar->following('2028-02-29', $annual, '2028-02-29', 1));
        $this->assertSame('2032-02-29', $calendar->following('2028-02-29', $annual, '2031-02-28', 4));
    }

    public function test_quarterly_intervals_and_exact_annual_dates_do_not_drift(): void
    {
        $calendar = new BillingScheduleCalendar;
        $quarterly = ['mode' => 'interval', 'interval' => 3, 'unit' => 'months'];
        $anchor = '2027-03-15';
        $expected = ['2027-06-15', '2027-09-15', '2027-12-15', '2028-03-15'];
        $previous = $anchor;
        foreach ($expected as $index => $date) {
            $this->assertSame($date, $calendar->following($anchor, $quarterly, $previous, $index + 1));
            $previous = $date;
        }
        $annual = ['mode' => 'annual_dates', 'dates' => ['12-15', '03-15', '06-15', '09-15']];
        $this->assertSame('2027-06-15', $calendar->first('2027-03-16', $annual));
        $this->assertSame('2028-03-15', $calendar->following('2027-03-16', $annual, '2027-12-15', 3));
        $this->assertSame('2104-02-29', $calendar->following('2096-02-29', ['mode' => 'annual_dates', 'dates' => ['02-29']], '2096-02-29', 1));
        $weekly = ['mode' => 'interval', 'interval' => 2, 'unit' => 'weeks'];
        $this->assertSame('2027-03-21', $calendar->following('2027-03-07', $weekly, '2027-03-07', 1));
    }

    public function test_installments_preserve_total_and_every_service_to_the_cent(): void
    {
        $calendar = new BillingScheduleCalendar;
        $lines = [
            ['description' => 'Design', 'amount_cents' => 10001],
            ['description' => 'Development', 'amount_cents' => 10002],
            ['description' => 'Adjustment', 'amount_cents' => 1],
        ];
        $byService = [];
        $totals = [];
        for ($sequence = 1; $sequence <= 5; $sequence++) {
            $allocated = $calendar->installmentLines($lines, 5, $sequence);
            $totals[] = array_sum(array_column($allocated, 'amount_cents'));
            foreach ($allocated as $line) {
                $this->assertGreaterThan(0, $line['amount_cents']);
                $byService[$line['description']] = ($byService[$line['description']] ?? 0) + $line['amount_cents'];
            }
        }
        $this->assertSame([4001, 4001, 4001, 4001, 4000], $totals);
        $this->assertSame(array_column($lines, 'amount_cents', 'description'), $byService);
    }
}