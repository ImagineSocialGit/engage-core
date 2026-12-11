<?php

namespace Tests\Support;

use App\Modules\Forms\Deployment\FormsCredentialRuntimeContributor;
use App\Support\Deployment\Credentials\CoreCredentialRecipientDefinition;

/** Core contract tests do not install optional packages. Donations has its own owner tests. */
final class CoreCredentialRecipientFixture
{
    public static function definition(string $purpose, mixed $config): ?CoreCredentialRecipientDefinition
    {
        return match ($purpose) {
            'forms.external_intake' => FormsCredentialRuntimeContributor::recipientDefinitionForConfig($config),
            'donations.external_checkout' => new CoreCredentialRecipientDefinition(
                owner: 'donations', configuration: $config,
                environmentKeys: ['DONATIONS_EXTERNAL_CHECKOUT_CLIENT_ID' => false, 'DONATIONS_EXTERNAL_CHECKOUT_SIGNING_SECRET' => true],
                originField: 'site_origin', permitsNullInlineSecret: true,
            ),
            default => null,
        };
    }
}
