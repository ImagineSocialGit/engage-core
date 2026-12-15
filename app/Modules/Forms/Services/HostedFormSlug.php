<?php

namespace App\Modules\Forms\Services;

final class HostedFormSlug
{
    // Platform-owned single-segment routes also exist on the Forms host.
    // Keep both cached and uncached matchers from treating them as form keys.
    private const RESERVED = [
        'up',
        'login',
        'logout',
        'staging-login',
        'staging-logout',
    ];

    public static function isReserved(string $slug): bool
    {
        return in_array($slug, self::RESERVED, true);
    }

    public static function routePattern(): string
    {
        return '(?!(?:'.implode('|', self::RESERVED).')(?:/|$))[a-z0-9]+(?:-[a-z0-9]+)*';
    }

    public static function accepts(string $slug): bool
    {
        return preg_match('~^'.self::routePattern().'$~D', $slug) === 1;
    }
}
