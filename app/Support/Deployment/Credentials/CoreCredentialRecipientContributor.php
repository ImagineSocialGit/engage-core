<?php

namespace App\Support\Deployment\Credentials;

/** Optional extension of the existing enabled-owner contributor contract. */
interface CoreCredentialRecipientContributor extends CoreCredentialCallerContributor
{
    public function recipientDefinition(string $purpose): CoreCredentialRecipientDefinition;
}
