<?php

namespace App\Support\Users;

use Illuminate\Validation\Rules\Password;

/** Enforced for new CRM credentials and password resets, not existing hashes. */
final class CrmPasswordPolicy
{
    public const REQUIREMENTS = 'At least 12 characters, uppercase and lowercase letters, a number and a symbol.';

    public static function rule(): Password
    {
        return Password::min(12)->mixedCase()->numbers()->symbols();
    }
}
