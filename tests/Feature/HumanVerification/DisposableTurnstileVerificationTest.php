<?php

namespace Tests\Feature\HumanVerification;

use App\Integrations\HumanVerification\Turnstile\TurnstileHumanVerificationProvider as Turnstile;
use App\Modules\Core\Validation\PublicHumanVerificationSetupValidationContributor;
use App\Modules\Forms\Data\FormSubmissionVerification;
use App\Modules\Forms\Data\PublishedForm;
use App\Modules\Forms\Exceptions\FormSubmissionValidationException;
use App\Modules\Forms\Services\FormSubmissionVerificationPolicy;
use App\Support\Environment\Data\EnvironmentVariableDefinition;
use App\Support\Environment\EnvironmentVariableCatalog;
use App\Support\HumanVerification\Data\HumanVerificationResult;
use App\Support\HumanVerification\DisposableHumanVerificationScope;
use App\Support\HumanVerification\HumanVerificationManager;
use App\Support\HumanVerification\PublicHumanVerificationGrantStore;
use App\Support\Staging\StagingAccess;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class DisposableTurnstileVerificationTest extends TestCase
{
    private const CLIENT = 'isolated-test-core';
    private const HOST = 'forms.isolated.staging.example.test';
    private const OTHER_HOST = 'app.isolated.staging.example.test';
    private const SCOPE = self::CLIENT.':'.self::HOST;

    protected function setUp(): void
    {
        parent::setUp();

        $this->environment('staging');
        config()->set([
            'client.key' => self::CLIENT,
            'staging.runtime_client_key' => self::CLIENT,
            'staging.disposable_human_verification_scope' => self::SCOPE,
            'staging.user' => 'preview-operator',
            'staging.password_hash' => password_hash('disposable-preview-password', PASSWORD_BCRYPT, ['cost' => 4]),
            'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'session.secure' => true,
            'session.http_only' => true,
            'session.same_site' => 'lax',
            'human_verification.enabled' => true,
            'human_verification.provider' => 'turnstile',
            'human_verification.surfaces.forms' => ['enabled' => true, 'action' => 'forms'],
            'human_verification.grant_ttl_seconds' => 1800,
            'human_verification.providers.turnstile.site_key' => Turnstile::DISPOSABLE_SITE_KEY,
            'human_verification.providers.turnstile.secret_key' => Turnstile::DISPOSABLE_SECRET_KEY,
            'human_verification.providers.turnstile.retry_attempts' => 2,
            'human_verification.providers.turnstile.retry_sleep_milliseconds' => 0,
            'human_verification.providers.turnstile.challenge_max_age_seconds' => 300,
        ]);
    }

    protected function tearDown(): void
    {
        $this->environment('testing');
        parent::tearDown();
    }

    public function test_scope_is_root_owned_runtime_metadata(): void
    {
        $definition = EnvironmentVariableCatalog::definition(DisposableHumanVerificationScope::ENVIRONMENT_KEY);
        $this->assertSame(EnvironmentVariableDefinition::SCOPE_ROOT, $definition->scope);
        $this->assertSame('core', $definition->owner);
        $this->assertFalse($definition->secret);
        $this->assertNotContains($definition->key, EnvironmentVariableCatalog::clientOwnedKeys());
        $this->assertArrayNotHasKey($definition->key, EnvironmentVariableCatalog::templateDefinitions());
    }

    public function test_admitted_https_browser_uses_real_siteverify_and_retains_synthetic_evidence(): void
    {
        $this->browser();
        $manager = app(HumanVerificationManager::class);
        $manager->validateConfiguration();
        $this->assertSame(Turnstile::DISPOSABLE_SITE_KEY, $manager->widgetForSurface('forms')?->siteKey);

        Http::fake([Turnstile::SITEVERIFY_URL => Http::response($this->dummyResponse())]);
        $result = $this->verify();

        $this->assertTrue($result->passes());
        $this->assertTrue($result->required);
        $this->assertSame('example.com', $result->hostname);
        $this->assertNull($result->action);
        $this->assertSame(DisposableHumanVerificationScope::current()->fingerprint(), $result->disposableTestScope);
        $this->assertSame('2022-02-28', $result->challengeAt?->format('Y-m-d'));
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request->url() === Turnstile::SITEVERIFY_URL
            && $request['secret'] === Turnstile::DISPOSABLE_SECRET_KEY
            && $request['response'] === Turnstile::DISPOSABLE_TOKEN);
    }

    public function test_dummy_credentials_are_rejected_without_explicit_scope_in_every_environment(): void
    {
        Http::fake();
        config()->set('staging.disposable_human_verification_scope', null);

        foreach (['local', 'testing', 'staging', 'production'] as $environment) {
            $this->environment($environment);
            $this->assertSame(HumanVerificationResult::REASON_CONFIGURATION, $this->verify()->reason);
            $this->assertNotEmpty(iterator_to_array(app(PublicHumanVerificationSetupValidationContributor::class)->findings()));
        }
        Http::assertNothingSent();
    }

    public function test_scope_is_rejected_in_production_and_on_wrong_client_even_with_test_pair(): void
    {
        Http::fake();
        $this->browser();
        $this->environment('production');
        $this->assertSame(HumanVerificationResult::REASON_CONFIGURATION, $this->verify()->reason);
        $this->environment('staging');
        config()->set('staging.runtime_client_key', 'different-instance');
        $this->assertSame(HumanVerificationResult::REASON_CONFIGURATION, $this->verify()->reason);
        config()->set('staging.runtime_client_key', self::CLIENT);
        config()->set('client.key', 'different-instance');
        $this->assertSame(HumanVerificationResult::REASON_CONFIGURATION, $this->verify()->reason);
        Http::assertNothingSent();
    }

    public function test_wrong_host_unauthenticated_browser_and_insecure_transport_never_call_provider(): void
    {
        Http::fake();
        $manager = app(HumanVerificationManager::class);
        $this->browser(authenticated: false);
        $this->assertSame(HumanVerificationResult::REASON_CONFIGURATION, $this->verify()->reason);
        $this->assertNull($manager->widgetForSurface('forms'));
        $this->browser(host: self::OTHER_HOST);
        $this->assertSame(HumanVerificationResult::REASON_CONFIGURATION, $this->verify(host: self::OTHER_HOST)->reason);
        $this->browser(secure: false);
        $this->assertSame(HumanVerificationResult::REASON_CONFIGURATION, $this->verify()->reason);
        $this->browser();
        $this->assertSame(HumanVerificationResult::REASON_CONFIGURATION, $this->verify(host: self::OTHER_HOST)->reason);
        Http::assertNothingSent();
    }

    public function test_scope_rejects_invalid_host_lists_mixed_keys_and_custom_validation_endpoint(): void
    {
        Http::fake();
        $this->browser();
        foreach ([self::CLIENT.':*.example.test', self::CLIENT.':', self::SCOPE.','.self::HOST] as $invalid) {
            config()->set('staging.disposable_human_verification_scope', $invalid);
            $this->assertSame(HumanVerificationResult::REASON_CONFIGURATION, $this->verify()->reason);
        }
        config()->set('staging.disposable_human_verification_scope', self::SCOPE);
        config()->set('human_verification.providers.turnstile.secret_key', 'real-secret-fixture');
        $this->assertSame(HumanVerificationResult::REASON_CONFIGURATION, $this->verify()->reason);
        config()->set('human_verification.providers.turnstile.secret_key', Turnstile::DISPOSABLE_SECRET_KEY);
        config()->set('human_verification.providers.turnstile.siteverify_url', 'https://other.example.test/verify');
        $this->assertSame(HumanVerificationResult::REASON_CONFIGURATION, $this->verify()->reason);
        Http::assertNothingSent();
    }

    public function test_dummy_mode_never_converts_provider_failures_or_unexpected_payloads_into_success(): void
    {
        $this->browser();
        Http::fake([Turnstile::SITEVERIFY_URL => Http::sequence()
            ->push(['success' => false, 'error-codes' => ['invalid-input-response']])
            ->push(['success' => false, 'error-codes' => ['timeout-or-duplicate']])
            ->push([...$this->dummyResponse(), 'hostname' => self::HOST])
            ->push([...$this->dummyResponse(), 'action' => 'forms'])
            ->push([...$this->dummyResponse(), 'challenge_ts' => 'invalid-timestamp'])
            ->push([...$this->dummyResponse(), 'cdata' => 'unexpected'])
            ->push([...$this->dummyResponse(), 'error-codes' => ['unexpected']])
            ->push(['success' => true], 503)
            ->push(['success' => true], 503)]);

        $this->assertSame(HumanVerificationResult::REASON_INVALID_TOKEN, $this->verify(token: 'real-token-fixture')->reason);
        Http::assertNothingSent();
        foreach ([
            HumanVerificationResult::REASON_INVALID_TOKEN,
            HumanVerificationResult::REASON_EXPIRED_OR_DUPLICATE,
            HumanVerificationResult::REASON_INVALID_RESPONSE,
            HumanVerificationResult::REASON_INVALID_RESPONSE,
            HumanVerificationResult::REASON_INVALID_RESPONSE,
            HumanVerificationResult::REASON_INVALID_RESPONSE,
            HumanVerificationResult::REASON_INVALID_RESPONSE,
            HumanVerificationResult::REASON_UNAVAILABLE,
        ] as $expected) {
            $result = $this->verify();
            $this->assertFalse($result->passes());
            $this->assertSame($expected, $result->reason);
            $this->assertNull($result->disposableTestScope);
        }
    }

    public function test_live_verifier_keeps_hostname_action_and_age_checks(): void
    {
        config()->set('staging.disposable_human_verification_scope', null);
        config()->set('human_verification.providers.turnstile.site_key', 'live-site-fixture');
        config()->set('human_verification.providers.turnstile.secret_key', 'live-secret-fixture');
        $live = ['success' => true, 'hostname' => self::HOST, 'action' => 'forms', 'challenge_ts' => now('UTC')->toIso8601String()];
        $sequence = Http::sequence();
        foreach (['staging', 'production'] as $environment) {
            $sequence->push($this->dummyResponse())
                ->push([...$live, 'action' => 'wrong-action'])
                ->push([...$live, 'challenge_ts' => now('UTC')->subHour()->toIso8601String()])
                ->push($live);
        }
        Http::fake([Turnstile::SITEVERIFY_URL => $sequence]);
        foreach (['staging', 'production'] as $environment) {
            $this->environment($environment);
            foreach ([HumanVerificationResult::REASON_HOSTNAME_MISMATCH, HumanVerificationResult::REASON_ACTION_MISMATCH,
                HumanVerificationResult::REASON_STALE_CHALLENGE, null] as $expected) {
                $result = $this->verify(token: 'live-token-fixture');
                $this->assertSame($expected, $result->reason);
                $this->assertSame($expected === null, $result->passes());
                $this->assertNull($result->disposableTestScope);
            }
        }
    }

    public function test_test_grant_is_bound_to_scope_provider_and_staging_authentication(): void
    {
        $browser = $this->browser();
        Http::fake([Turnstile::SITEVERIFY_URL => Http::response($this->dummyResponse())]);
        $grant = app(PublicHumanVerificationGrantStore::class);
        $result = $this->verify();
        $grant->grant($browser->session(), 'forms', self::HOST, $result, 1800);
        $valid = fn (): bool => $grant->hasValidGrant($browser->session(), 'forms', self::HOST);
        $this->assertTrue($valid());
        $this->assertSame($result->disposableTestScope, $grant->grantDetails($browser->session(), 'forms')['disposable_test_scope']);
        config()->set('staging.disposable_human_verification_scope', self::SCOPE.','.self::OTHER_HOST);
        $this->assertFalse($valid());
        config()->set('staging.disposable_human_verification_scope', self::SCOPE);
        config()->set('human_verification.providers.turnstile.secret_key', 'different-secret');
        $this->assertFalse($valid());
        config()->set('human_verification.providers.turnstile.secret_key', Turnstile::DISPOSABLE_SECRET_KEY);
        config()->set('staging.disposable_human_verification_scope', null);
        $this->assertFalse($valid());
        config()->set('staging.disposable_human_verification_scope', self::SCOPE);
        $this->environment('production');
        $this->assertFalse($valid());
        $this->environment('staging');
        config()->set('staging.password_hash', password_hash('rotated-preview-password', PASSWORD_BCRYPT, ['cost' => 4]));
        $this->assertFalse($valid());
    }

    public function test_protected_browser_route_reuses_only_an_authenticated_disposable_grant(): void
    {
        Route::middleware(['web', 'public-human:forms'])->post('/_test/disposable-turnstile',
            fn (Request $request) => response()->json($request->attributes->get('public_human_verification')));
        $origin = 'https://'.self::HOST;
        $url = $origin.'/_test/disposable-turnstile';
        $csrf = 'disposable-browser-test-csrf-token';
        Http::fake([Turnstile::SITEVERIFY_URL => Http::response($this->dummyResponse())]);

        $this->withSession(['_token' => $csrf]);
        $this->post($url, ['cf-turnstile-response' => Turnstile::DISPOSABLE_TOKEN])->assertStatus(419);
        $this->post($url, ['_token' => $csrf, 'cf-turnstile-response' => Turnstile::DISPOSABLE_TOKEN])
            ->assertForbidden();
        Http::assertNothingSent();

        // Authenticate through the actual staging login route, which regenerates
        // the session and CSRF token. All protected posts retain CSRF enforcement.
        $this->post($origin.'/staging-login', [
            '_token' => $csrf,
            'user' => 'preview-operator',
            'password' => 'disposable-preview-password',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $csrf = session()->token();
        $fingerprint = DisposableHumanVerificationScope::current()->fingerprint();
        $this->post($url, ['_token' => $csrf, 'cf-turnstile-response' => Turnstile::DISPOSABLE_TOKEN])
            ->assertOk()->assertJsonPath('disposable_test_scope', $fingerprint);
        $this->post($url, ['_token' => $csrf])->assertOk()->assertJsonPath('disposable_test_scope', $fingerprint);
        Http::assertSentCount(1);

        config()->set('staging.disposable_human_verification_scope', null);
        config()->set('human_verification.providers.turnstile.site_key', 'live-site-fixture');
        config()->set('human_verification.providers.turnstile.secret_key', 'live-secret-fixture');
        $this->post($url, ['_token' => $csrf])->assertRedirect()->assertSessionHasErrors('human_verification');
        Http::assertSentCount(1);
    }

    public function test_forms_evidence_remains_marked_and_is_not_admitted_in_production(): void
    {
        $this->browser();
        $form = new PublishedForm(1, 1, 1, 'example', 'Example', null, 'example', true, [], [], [], [
            'submission' => ['verification' => ['required' => true, 'providers' => ['turnstile'],
                'action' => 'forms', 'require_hostname' => true]],
        ], []);
        $proof = new FormSubmissionVerification('turnstile', 'passed', now('UTC')->toIso8601String(),
            self::HOST, 'forms', 'core_hosted_forms', DisposableHumanVerificationScope::current()->fingerprint());
        $policy = app(FormSubmissionVerificationPolicy::class);
        $policy->validate($form, $proof);
        $this->assertSame($proof->disposableTestScope, $proof->evidence()['disposable_test_scope']);
        $this->environment('production');
        config()->set('staging.disposable_human_verification_scope', null);
        $this->expectException(FormSubmissionValidationException::class);
        $policy->validate($form, $proof);
    }

    private function environment(string $environment): void
    {
        $this->app->detectEnvironment(fn (): string => $environment);
        config()->set('app.env', $environment);
    }

    private function browser(string $host = self::HOST, bool $authenticated = true, bool $secure = true): Request
    {
        $request = Request::create(($secure ? 'https://' : 'http://').$host.'/test', 'POST');
        $session = new Store('test', new ArraySessionHandler(120));
        $session->start();
        $request->setLaravelSession($session);
        $this->app->instance('request', $request);
        if ($authenticated) {
            $access = app(StagingAccess::class);
            $this->assertTrue($access->credentialsMatch('preview-operator', 'disposable-preview-password'));
            $access->logIn($request);
        }

        return $request;
    }

    private function verify(string $host = self::HOST, string $token = Turnstile::DISPOSABLE_TOKEN): HumanVerificationResult
    {
        return app(HumanVerificationManager::class)->verify('forms', $token, [$host]);
    }

    private function dummyResponse(): array
    {
        return ['success' => true, 'hostname' => 'example.com', 'challenge_ts' => '2022-02-28T15:14:30.096Z', 'error-codes' => []];
    }
}
