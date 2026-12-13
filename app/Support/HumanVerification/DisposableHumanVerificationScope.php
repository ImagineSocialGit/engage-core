<?php

namespace App\Support\HumanVerification;

use App\Support\HumanVerification\Exceptions\HumanVerificationConfigurationException;
use App\Support\Staging\StagingAccess;
use Illuminate\Http\Request;

/** Root-owned, explicitly reviewed staging-only browser test scope. */
final readonly class DisposableHumanVerificationScope
{
    public const ENVIRONMENT_KEY = 'STAGING_DISPOSABLE_HUMAN_VERIFICATION_SCOPE';

    /** @param list<string> $hostnames */
    private function __construct(
        public string $clientKey,
        public array $hostnames,
    ) {}

    public static function current(): ?self
    {
        $value = config('staging.disposable_human_verification_scope');

        if ($value === null) {
            return null;
        }

        if (! app()->environment('staging')
            || config('app.env') !== 'staging'
            || ! is_string($value)
            || strlen($value) > 4096
            || substr_count($value, ':') !== 1
        ) {
            throw self::invalid();
        }

        [$client, $hosts] = explode(':', $value, 2);
        $hostnames = explode(',', $hosts);

        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,127}$/D', $client) !== 1
            || $client === 'default'
            || $client !== config('client.key')
            || $client !== config('staging.runtime_client_key')
            || count($hostnames) > 16
            || count(array_unique($hostnames)) !== count($hostnames)
        ) {
            throw self::invalid();
        }

        foreach ($hostnames as $hostname) {
            if (preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $hostname) !== 1
                || filter_var($hostname, FILTER_VALIDATE_IP) !== false
            ) {
                throw self::invalid();
            }
        }

        sort($hostnames, SORT_STRING);

        return new self($client, $hostnames);
    }

    public function fingerprint(): string
    {
        return hash('sha256', 'staging:'.$this->clientKey.':'.implode(',', $this->hostnames));
    }

    /**
     * A CLI configuration check is not a browser admission. Require the real
     * HTTPS request and existing staging authentication for every test use.
     */
    public function admitsBrowser(?string $hostname = null): bool
    {
        $request = app()->bound('request') ? app('request') : null;

        return $request instanceof Request
            && $request->isSecure()
            && $request->hasSession()
            && ($hostname === null || $request->getHost() === $hostname)
            && in_array($request->getHost(), $this->hostnames, true)
            && app(StagingAccess::class)->authenticated($request);
    }

    private static function invalid(): HumanVerificationConfigurationException
    {
        return new HumanVerificationConfigurationException(
            'Disposable human-verification scope must bind the selected staging client and exact browser hostnames.',
        );
    }
}
