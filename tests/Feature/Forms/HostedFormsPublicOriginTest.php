<?php

namespace Tests\Feature\Forms;

use App\Modules\Forms\Data\HostedFormContextReference;
use App\Modules\Forms\Data\PublishedForm;
use App\Modules\Forms\Services\HostedFormContextService;
use App\Modules\Forms\Services\HostedFormLayoutResolver;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class HostedFormsPublicOriginTest extends TestCase
{
    private string|false $previousFormsAppUrl;

    protected function setUp(): void
    {
        $this->previousFormsAppUrl = getenv('FORMS_APP_URL');
        $this->setFormsAppUrl('https://signup.example.test');

        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        if ($this->previousFormsAppUrl === false) {
            putenv('FORMS_APP_URL');
            unset($_ENV['FORMS_APP_URL'], $_SERVER['FORMS_APP_URL']);

            return;
        }

        $this->setFormsAppUrl($this->previousFormsAppUrl);
    }

    public function test_hosted_form_routes_and_signed_context_urls_use_configured_origin_host(): void
    {
        $route = Route::getRoutes()->getByName('forms.public.show');

        $this->assertNotNull($route);
        $this->assertSame('signup.example.test', config('forms.public.host'));
        $this->assertSame('signup.example.test', $route->getDomain());

        $signedUrl = app(HostedFormContextService::class)->signedUrl(
            'event_signup',
            new HostedFormContextReference(
                key: 'event',
                reference: 42,
            ),
        );

        $this->assertSame(
            'signup.example.test',
            parse_url($signedUrl, PHP_URL_HOST),
        );
        $this->assertSame('/event-signup', parse_url($signedUrl, PHP_URL_PATH));

        parse_str((string) parse_url($signedUrl, PHP_URL_QUERY), $query);

        $this->assertSame('event', $query['context'] ?? null);
        $this->assertSame('42', $query['context_ref'] ?? null);
        $this->assertArrayHasKey('signature', $query);
    }

    public function test_forms_host_preserves_platform_routes_in_uncached_runtime(): void
    {
        $this->assertPlatformRoutesAndStagingBoundary();
    }

    public function test_forms_host_preserves_platform_routes_in_compiled_runtime(): void
    {
        // Exercise Laravel's actual compiled route matcher, without writing a
        // route cache into the shared test checkout.
        Route::setCompiledRoutes(Route::getRoutes()->compile());

        $this->assertPlatformRoutesAndStagingBoundary();
    }

    public function test_reserved_platform_slugs_cannot_be_enabled_as_hosted_forms(): void
    {
        $resolver = app(HostedFormLayoutResolver::class);

        foreach (['up', 'login', 'logout', 'staging_login', 'staging_logout'] as $key) {
            try {
                $resolver->validate($this->publishedForm($key, true));
                $this->fail("Reserved hosted form key [{$key}] was accepted.");
            } catch (DomainException $exception) {
                $slug = str_replace('_', '-', $key);
                $this->assertStringContainsString("Hosted form slug [{$slug}] is reserved for a platform route.", $exception->getMessage());
                // The same key remains available to non-hosted Forms consumers.
                $resolver->validate($this->publishedForm($key, false));
            }
        }

        foreach (['up_next', 'login_help', 'staging_login_help', 'lifecycle_intake'] as $key) {
            $resolver->validate($this->publishedForm($key, true));
        }
    }

    private function assertPlatformRoutesAndStagingBoundary(): void
    {
        $this->withoutVite();
        $this->app->detectEnvironment(static fn (): string => 'staging');
        config()->set([
            'app.env' => 'staging',
            'app.url' => 'https://signup.example.test',
            'modules.enabled' => ['forms'],
            'session.secure' => true,
            'session.http_only' => true,
            'session.same_site' => 'lax',
            'staging.user' => 'preview-operator',
            'staging.password_hash' => password_hash('test-preview-password', PASSWORD_BCRYPT, ['cost' => 4]),
        ]);

        $origin = 'https://signup.example.test';
        $routes = Route::getRoutes();

        foreach ([
            ['GET', '/login', 'login'],
            ['POST', '/login', 'login.store'],
            ['POST', '/logout', 'logout'],
            ['GET', '/staging-login', 'staging.login'],
            ['POST', '/staging-login', 'staging.login.submit'],
            ['POST', '/staging-logout', 'staging.logout'],
        ] as [$method, $path, $name]) {
            $this->assertSame($name, $routes->match(Request::create($origin.$path, $method))->getName());
        }

        foreach (['lifecycle-intake', 'up-next', 'login-help', 'staging-login-help'] as $slug) {
            $this->assertSame('forms.public.show', $routes->match(Request::create($origin.'/'.$slug, 'GET'))->getName());
            $this->assertSame('forms.public.store', $routes->match(Request::create($origin.'/'.$slug, 'POST'))->getName());
        }

        // Native deployment health is unauthenticated, but Forms is not.
        $this->get($origin.'/up')->assertOk();
        $this->call('HEAD', $origin.'/up')->assertOk();
        $this->get($origin.'/lifecycle-intake')->assertRedirect($origin.'/staging-login');
        $this->get($origin.'/staging-login')->assertOk();
    }

    private function publishedForm(string $key, bool $hosted): PublishedForm
    {
        return new PublishedForm(
            definitionId: 1,
            versionId: 2,
            versionNumber: 1,
            key: $key,
            name: 'Route boundary fixture',
            description: null,
            category: 'intake',
            isPublic: true,
            schema: ['sections' => []],
            rules: [],
            layout: [],
            settings: ['public' => ['hosted' => [
                'enabled' => $hosted,
                'branding' => ['primary_color' => '#0f1630', 'accent_color' => '#6da0d3'],
            ]]],
            fields: [],
        );
    }

    private function setFormsAppUrl(string $value): void
    {
        putenv('FORMS_APP_URL='.$value);
        $_ENV['FORMS_APP_URL'] = $value;
        $_SERVER['FORMS_APP_URL'] = $value;
    }
}