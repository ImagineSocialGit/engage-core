<?php

namespace App\Modules\Billing\Console\Commands;

use App\Modules\Billing\Models\BillingInvoiceSchedule;
use App\Modules\Billing\Services\BillingInvoiceScheduleService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

final class GenerateScheduledBillingInvoicesCommand extends Command
{
    protected $signature = 'billing:generate-scheduled-invoices';
    protected $description = 'Issue eligible invoices for active Billing schedules without sending or collecting payment.';

    public function handle(BillingInvoiceScheduleService $service): int
    {
        if (! module_enabled('billing')) {
            return self::SUCCESS;
        }
        $generated = 0;
        $failed = 0;
        // UTC+14 is the furthest calendar date ahead of UTC. The locked action checks the exact schedule timezone.
        BillingInvoiceSchedule::query()->where('status', BillingInvoiceSchedule::STATUS_ACTIVE)
            ->where('next_on', '<', now('Pacific/Kiritimati')->addDay()->toDateString())
            ->select('id')->chunkById(100, function ($schedules) use ($service, &$generated, &$failed): void {
                foreach ($schedules as $schedule) {
                    try {
                        // Bound catch-up per schedule per run; remaining dates are eligible on the next run.
                        for ($i = 0; $i < 24; $i++) {
                            if ($service->generateNext((int) $schedule->getKey()) === null) {
                                break;
                            }
                            $generated++;
                        }
                    } catch (Throwable $exception) {
                        $failed++;
                        Log::error('Scheduled Billing invoice generation failed.', [
                            'schedule_id' => $schedule->getKey(), 'exception_type' => $exception::class,
                        ]);
                        $this->error('Schedule '.$schedule->getKey().' failed; its uncommitted occurrence will be retried.');
                    }
                }
            });
        $this->info("Issued {$generated} scheduled invoice(s); {$failed} schedule(s) failed.");
        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}