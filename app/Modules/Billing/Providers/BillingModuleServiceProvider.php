<?php

namespace App\Modules\Billing\Providers;

use App\Modules\Billing\Access\BillingAccessCapabilityContributor;
use App\Modules\Billing\Console\Commands\GenerateScheduledBillingInvoicesCommand;
use App\Modules\Billing\Services\BillingCollectionAmountResolver;
use App\Modules\Billing\Services\BillingCollectionProviderRegistry;
use App\Modules\Core\Access\Support\AccessCapabilityRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

class BillingModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag(BillingAccessCapabilityContributor::class, AccessCapabilityRegistry::CONTRIBUTOR_TAG);

        $this->app->singleton(BillingCollectionAmountResolver::class);

        $this->app->singleton(
            BillingCollectionProviderRegistry::class,
            fn ($app): BillingCollectionProviderRegistry => new BillingCollectionProviderRegistry(
                providers: $app->tagged(BillingCollectionProviderRegistry::PROVIDER_TAG),
            ),
        );
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([GenerateScheduledBillingInvoicesCommand::class]);
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $schedule->command('billing:generate-scheduled-invoices')
                    ->everyFiveMinutes()
                    ->withoutOverlapping(30);
            });
        }
    }
}