<?php

namespace App\Integrations\HumanVerification\Turnstile;

use App\Support\HumanVerification\Contracts\HumanVerificationProvider;
use App\Support\HumanVerification\Data\HumanVerificationRequest;
use App\Support\HumanVerification\Data\HumanVerificationResult;
use App\Support\HumanVerification\Data\HumanVerificationWidget;
use App\Support\HumanVerification\DisposableHumanVerificationScope;
use App\Support\HumanVerification\Exceptions\HumanVerificationConfigurationException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

final class TurnstileHumanVerificationProvider implements HumanVerificationProvider
{
    public const KEY = 'turnstile';
    public const SITEVERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
    public const WIDGET_SCRIPT_URL = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';

    public const DISPOSABLE_SITE_KEY = '1x00000000000000000000AA';
    public const DISPOSABLE_SECRET_KEY = '1x0000000000000000000000000000000AA';
    public const DISPOSABLE_TOKEN = 'XXXX.DUMMY.TOKEN.XXXX';

    // Recognize every documented test key so no other test combination can
    // accidentally enter the normal verifier, even on ordinary staging.
    private const TEST_SITE_KEYS = [
        self::DISPOSABLE_SITE_KEY,
        '2x00000000000000000000AB',
        '1x00000000000000000000BB',
        '2x00000000000000000000BB',
        '3x00000000000000000000FF',
    ];
    private const TEST_SECRET_KEYS = [
        self::DISPOSABLE_SECRET_KEY,
        '2x0000000000000000000000000000000AA',
        '3x0000000000000000000000000000000AA',
    ];

    public function key(): string
    {
        return self::KEY;
    }

    public function validateConfiguration(array $configuration): void
    {
        foreach (['site_key', 'secret_key'] as $key) {
            if (! is_string($configuration[$key] ?? null)
                || trim((string) $configuration[$key]) === ''
            ) {
                throw new HumanVerificationConfigurationException(
                    "Turnstile [{$key}] is required when public human verification is enabled.",
                );
            }
        }

        $url = trim((string) ($configuration['siteverify_url'] ?? self::SITEVERIFY_URL));

        if (! filter_var($url, FILTER_VALIDATE_URL)) {
            throw new HumanVerificationConfigurationException(
                'Turnstile siteverify URL is invalid.',
            );
        }

        $scope = DisposableHumanVerificationScope::current();
        $site = trim($configuration['site_key']);
        $secret = trim($configuration['secret_key']);
        $testKeys = in_array($site, self::TEST_SITE_KEYS, true)
            || in_array($secret, self::TEST_SECRET_KEYS, true);

        if (($scope === null && $testKeys)
            || ($scope !== null && ($site !== self::DISPOSABLE_SITE_KEY
                || $secret !== self::DISPOSABLE_SECRET_KEY
                || $url !== self::SITEVERIFY_URL))
        ) {
            throw new HumanVerificationConfigurationException(
                'Turnstile test credentials require the exact reviewed disposable staging scope and test-key pair.',
            );
        }

        foreach ([
            'timeout_seconds' => [1, 30],
            'connect_timeout_seconds' => [1, 30],
            'retry_attempts' => [1, 5],
            'retry_sleep_milliseconds' => [0, 5000],
            'challenge_max_age_seconds' => [30, 600],
        ] as $key => [$minimum, $maximum]) {
            $value = $configuration[$key] ?? null;

            if (! is_int($value) || $value < $minimum || $value > $maximum) {
                throw new HumanVerificationConfigurationException(
                    "Turnstile [{$key}] must be an integer between {$minimum} and {$maximum}.",
                );
            }
        }
    }

    public function widget(
        string $action,
        array $configuration,
    ): HumanVerificationWidget {
        $this->validateConfiguration($configuration);

        $scope = DisposableHumanVerificationScope::current();
        if ($scope !== null && ! $scope->admitsBrowser()) {
            throw new HumanVerificationConfigurationException('Disposable Turnstile browser scope is not admitted.');
        }

        return new HumanVerificationWidget(
            provider: self::KEY,
            scriptUrl: self::WIDGET_SCRIPT_URL,
            siteKey: trim((string) $configuration['site_key']),
            action: $action,
        );
    }

    public function verify(
        HumanVerificationRequest $request,
        array $configuration,
    ): HumanVerificationResult {
        $this->validateConfiguration($configuration);

        if ($request->token === '' || mb_strlen($request->token) > 2048) {
            return HumanVerificationResult::failed(
                provider: self::KEY,
                reason: HumanVerificationResult::REASON_INVALID_TOKEN,
            );
        }

        $scope = DisposableHumanVerificationScope::current();
        if ($scope !== null) {
            if (! array_is_list($request->expectedHostnames)
                || count($request->expectedHostnames) !== 1
                || ! is_string($request->expectedHostnames[0])
                || ! $scope->admitsBrowser($request->expectedHostnames[0])
            ) {
                return HumanVerificationResult::failed(self::KEY, HumanVerificationResult::REASON_CONFIGURATION);
            }
            if ($request->token !== self::DISPOSABLE_TOKEN) {
                return HumanVerificationResult::failed(self::KEY, HumanVerificationResult::REASON_INVALID_TOKEN);
            }
        }

        $response = $this->siteverify($request, $configuration);

        if (! $response instanceof Response || ! $response->successful()) {
            return HumanVerificationResult::failed(
                provider: self::KEY,
                reason: HumanVerificationResult::REASON_UNAVAILABLE,
            );
        }

        $payload = $response->json();

        if (! is_array($payload)) {
            return HumanVerificationResult::failed(
                provider: self::KEY,
                reason: HumanVerificationResult::REASON_INVALID_RESPONSE,
            );
        }

        if (($payload['success'] ?? false) !== true) {
            $errorCodes = is_array($payload['error-codes'] ?? null)
                ? $payload['error-codes']
                : [];

            return HumanVerificationResult::failed(
                provider: self::KEY,
                reason: in_array('timeout-or-duplicate', $errorCodes, true)
                    ? HumanVerificationResult::REASON_EXPIRED_OR_DUPLICATE
                    : HumanVerificationResult::REASON_INVALID_TOKEN,
            );
        }

        if ($scope !== null) {
            return $this->verifyDisposableResponse($payload, $scope);
        }

        $hostname = strtolower(trim((string) ($payload['hostname'] ?? '')));
        $action = trim((string) ($payload['action'] ?? ''));
        $challengeAt = $this->challengeAt($payload['challenge_ts'] ?? null);

        if ($hostname === ''
            || ! in_array($hostname, $request->expectedHostnames, true)
        ) {
            return HumanVerificationResult::failed(
                provider: self::KEY,
                reason: HumanVerificationResult::REASON_HOSTNAME_MISMATCH,
                challengeAt: $challengeAt,
                hostname: $hostname !== '' ? $hostname : null,
                action: $action !== '' ? $action : null,
            );
        }

        if ($action !== $request->expectedAction) {
            return HumanVerificationResult::failed(
                provider: self::KEY,
                reason: HumanVerificationResult::REASON_ACTION_MISMATCH,
                challengeAt: $challengeAt,
                hostname: $hostname,
                action: $action !== '' ? $action : null,
            );
        }

        if (! $challengeAt instanceof CarbonImmutable) {
            return HumanVerificationResult::failed(
                provider: self::KEY,
                reason: HumanVerificationResult::REASON_INVALID_RESPONSE,
                hostname: $hostname,
                action: $action,
            );
        }

        if ($challengeAt->lt(
            CarbonImmutable::now('UTC')->subSeconds(
                (int) $configuration['challenge_max_age_seconds'],
            ),
        )) {
            return HumanVerificationResult::failed(
                provider: self::KEY,
                reason: HumanVerificationResult::REASON_STALE_CHALLENGE,
                challengeAt: $challengeAt,
                hostname: $hostname,
                action: $action,
            );
        }

        return HumanVerificationResult::verified(
            provider: self::KEY,
            verifiedAt: CarbonImmutable::now('UTC'),
            challengeAt: $challengeAt,
            hostname: $hostname,
            action: $action,
        );
    }

    /** @param array<string, mixed> $payload */
    private function verifyDisposableResponse(array $payload, DisposableHumanVerificationScope $scope): HumanVerificationResult
    {
        $challengeAt = $this->challengeAt($payload['challenge_ts'] ?? null);
        if (($payload['hostname'] ?? null) !== 'example.com'
            || array_key_exists('action', $payload)
            || array_key_exists('cdata', $payload)
            || ($payload['error-codes'] ?? []) !== []
            || ! $challengeAt instanceof CarbonImmutable
        ) {
            return HumanVerificationResult::failed(self::KEY, HumanVerificationResult::REASON_INVALID_RESPONSE);
        }

        // Cloudflare's dummy response is intentionally not real host/action or
        // challenge-age evidence. The separately admitted browser is the scope.
        return HumanVerificationResult::disposableTestVerified(
            provider: self::KEY,
            verifiedAt: CarbonImmutable::now('UTC'),
            challengeAt: $challengeAt,
            hostname: 'example.com',
            scope: $scope->fingerprint(),
        );
    }

    /** @param array<string, mixed> $configuration */
    private function siteverify(
        HumanVerificationRequest $request,
        array $configuration,
    ): ?Response {
        $attempts = (int) $configuration['retry_attempts'];
        $sleepMilliseconds = (int) $configuration['retry_sleep_milliseconds'];
        $idempotencyKey = (string) Str::uuid();
        $url = trim((string) ($configuration['siteverify_url'] ?? self::SITEVERIFY_URL));

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $response = Http::asForm()
                    ->connectTimeout((int) $configuration['connect_timeout_seconds'])
                    ->timeout((int) $configuration['timeout_seconds'])
                    ->post($url, array_filter([
                        'secret' => trim((string) $configuration['secret_key']),
                        'response' => $request->token,
                        'remoteip' => $request->remoteIp,
                        'idempotency_key' => $idempotencyKey,
                    ], static fn (mixed $value): bool => $value !== null && $value !== ''));
            } catch (ConnectionException) {
                $response = null;
            } catch (Throwable) {
                return null;
            }

            if ($response instanceof Response && ! $response->serverError()) {
                return $response;
            }

            if ($attempt < $attempts && $sleepMilliseconds > 0) {
                usleep($sleepMilliseconds * 1000);
            }
        }

        return $response ?? null;
    }

    private function challengeAt(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }
    }
}