<?php

namespace App\Support\SetupValidation\Contracts;

/** Explicit owner participation in validation before managed credential delivery. */
interface InstallationSetupValidationContributor extends SetupValidationContributor
{
    /** @param list<string> $pendingManagedCredentialKeys */
    public function installationFindings(array $pendingManagedCredentialKeys): iterable;
}
