<?php

namespace Tests\Support;

use RuntimeException;

final class SelectedClientContractRoot
{
    public static function path(): string
    {
        $selected = getenv('ENGAGE_CLIENT_CONTRACT_ROOT');
        $root = is_string($selected) && $selected !== '' ? realpath($selected) : false;

        if ($root === false || ! is_dir($root.'/config') || $root === realpath(base_path())) {
            throw new RuntimeException('Select one client checkout with ENGAGE_CLIENT_CONTRACT_ROOT.');
        }

        return $root;
    }
}
