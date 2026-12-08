<?php

namespace App\Modules\Billing\Services;

use App\Modules\Billing\Models\BillingInvoice;
use InvalidArgumentException;

/** Saved services are authoring presets, never live invoice references. */
final class BillingServiceTemplate
{
    private const TOKEN = '/\{\{([a-z][a-z0-9_]{0,31})\}\}/';

    /** @return list<string> Variables in first-occurrence order. */
    public static function variables(string $description): array
    {
        preg_match_all(self::TOKEN, $description, $matches);
        $variables = array_values(array_unique($matches[1]));
        $remainder = preg_replace(self::TOKEN, '', $description);

        if ($variables === [] || count($variables) > 8 || str_contains($remainder, '{') || str_contains($remainder, '}')) {
            throw new InvalidArgumentException('Use one to eight named variables, such as {{domain}}, with lowercase letters, digits and underscores; each name must start with a letter.');
        }

        return $variables;
    }

    /** Existing description/amount records are fixed services unless explicitly opted in. */
    public static function authoringOptions(array $services): array
    {
        return array_map(static function (array $service): array {
            $parameterized = ($service['parameterized'] ?? false) === true;

            return [
                'name' => $service['name'] ?? '',
                'description' => $service['description'],
                'amount' => BillingInvoice::formatCents($service['amount_cents']),
                'parameterized' => $parameterized ? '1' : '0',
                'variables' => $parameterized ? self::variables($service['description']) : [],
            ];
        }, array_values($services));
    }
}