<?php

use App\Http\Middleware\EnsureModuleEnabled;
use App\Http\Middleware\ForceStagingAccess;
use App\Http\Middleware\RequestCorrelation;
use App\Http\Middleware\RequireCapability;
use App\Http\Middleware\RequirePublicHumanVerification;
use App\Support\Clients\ClientEnvironmentLoader;
use App\Support\Routing\CoreApplicationHost;
use App\Support\Clients\ClientPackageManifestLoader;
use App\Support\Clients\ClientPackageRuntime;
use App\Support\Runtime\ExternalRootEnvironment;
use Dotenv\Dotenv;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Route;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',

        then: function () {
            $domain = config('app.root_domain');

            Route::middleware(['web'])
                ->group(function () {
                    require base_path('routes/staging.php');
                });

            Route::middleware(['web'])
                ->domain('webhooks.'.$domain)
                ->group(function () {
                    require base_path('routes/webhooks.php');
                });

            Route::middleware(['web'])
                ->domain('webinar.'.$domain)
                ->group(function () {
                    require base_path('routes/webinar.php');
                });

            Route::middleware(['web'])
                ->domain('messaging.'.$domain)
                ->group(function () {
                    require base_path('routes/messaging.php');
                });

            $formsHost = config('forms.public.host');

            if (is_string($formsHost) && trim($formsHost) !== '') {
                Route::middleware(['web'])
                    ->domain(trim($formsHost))
                    ->group(function () {
                        require base_path('routes/forms.php');
                    });
            }

            $portalHost = parse_url(
                (string) config('app.portal_url'),
                PHP_URL_HOST,
            );

            $portalHost = is_string($portalHost) && $portalHost !== ''
                ? $portalHost
                : 'portal.'.$domain;

            Route::middleware(['web'])
                ->domain($portalHost)
                ->group(function () {
                    require base_path('routes/portal.php');
                });

            $crmHost = CoreApplicationHost::resolve(
                config('app.crm_url'),
                (string) $domain,
            );

            Route::middleware(['web'])
                ->domain($crmHost)
                ->group(function () {
                    require base_path('routes/crm.php');
                });
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {

        $middleware->alias([
            'staging.access' => ForceStagingAccess::class,
            'module' => EnsureModuleEnabled::class,
            'capability' => RequireCapability::class,
            'public-human' => RequirePublicHumanVerification::class,
        ]);

        $middleware->validateCsrfTokens(except: [
            'webinar/zoom',
            'message-events/email/resend',
            'message-events/sms/telnyx',
            'inbound/email/resend',
            'inbound/sms/telnyx',
            'sms/telnyx',
            'sms/twilio',
            'email/resend',
            'forms/*/submissions',
            'unsubscribe/*',
        ]);

        $middleware->web(
            prepend: [
                RequestCorrelation::class,
            ],
            append: [
                ForceStagingAccess::class,
            ],
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (
            InvalidSignatureException $exception,
            $request
        ) {
            $routeName = $request->route()?->getName();

            $view = match (true) {
                in_array($routeName, [
                    'messaging.email.unsubscribe',
                    'messaging.email.unsubscribe.store',
                ], true) => 'messaging.unsubscribe-invalid',

                in_array($routeName, [
                    'messaging.email.transactional-opt-out',
                    'messaging.email.transactional-opt-out.store',
                ], true) => 'messaging.transactional-opt-out-invalid',

                str_starts_with(
                    (string) $routeName,
                    'webinar.'
                ) => 'webinar.signed-link-invalid',

                default => null,
            };

            if ($view === null) {
                return null;
            }

            return response()->view(
                $view,
                status: 403,
            );
        });
    })
    ->create();

ExternalRootEnvironment::configure($app);

$app->afterLoadingEnvironment(function () use ($app): void {
    if (Env::get('APP_ENV') === 'testing') {
        return;
    }

    // Laravel skips root environment loading when configuration is cached.
    // Selected-client package and dynamic ownership discovery still needs the
    // approved root selection in that runtime, before providers register.
    if ($app->configurationIsCached()) {
        Dotenv::create(Env::getRepository(), $app->environmentPath(), $app->environmentFile())->safeLoad();
        if (Env::get('APP_ENV') === 'testing') {
            return;
        }
    }

    ClientPackageRuntime::replace(
        (new ClientPackageManifestLoader())->load($app->basePath()),
    );

    if ($app->configurationIsCached()) {
        return;
    }

    (new ClientEnvironmentLoader())->load($app->basePath(), deferUnknownKeys: true);
});

// All enabled module/package providers have registered their ownership
// contributors before booting callbacks run. This strict pass is mandatory,
// including cached runtimes, and happens before any provider boot method.
$app->booting(function () use ($app): void {
    if (! $app->environment('testing')) {
        if ($app->configurationIsCached()
            && (Env::get('CLIENT_KEY') ?? 'default') !== config('client.key')
        ) {
            throw new RuntimeException('Cached configuration does not match the selected client.');
        }

        (new ClientEnvironmentLoader())->load($app->basePath());
    }
});

return $app;