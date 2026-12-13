<?php

declare(strict_types=1);

// Built-in module catalog for the source-only client creator. Do not bootstrap
// the active client, contact its database or inspect unrelated package state.
try {
    $root = dirname(__DIR__);
    require $root.'/vendor/autoload.php';
    $config = require $root.'/config/modules.php';
    $definitions = $config['modules'] ?? null;
    if (! is_array($definitions) || $definitions === []) {
        throw new RuntimeException('Module definitions unavailable.');
    }
    $modules = [];
    foreach ($definitions as $key => $definition) {
        if (! is_string($key) || preg_match('/^[a-z][a-z0-9_]*$/D', $key) !== 1
            || ! is_array($definition) || ! is_string($definition['name'] ?? null)
            || trim($definition['name']) === '') {
            throw new RuntimeException('Invalid module definition.');
        }
        $dependencies = $definition['depends_on'] ?? [];
        if (! is_array($dependencies) || ! array_is_list($dependencies)) {
            throw new RuntimeException('Invalid module dependencies.');
        }
        foreach ($dependencies as $dependency) {
            if (! is_string($dependency) || ! array_key_exists($dependency, $definitions)) {
                throw new RuntimeException('Unknown built-in module dependency.');
            }
        }
        $modules[] = [
            'key' => $key,
            'name' => $definition['name'],
            'always_on' => (bool) ($definition['always_on'] ?? false),
            'depends_on' => array_values(array_unique($dependencies)),
        ];
    }
    echo json_encode(['schema' => 1, 'modules' => $modules], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $exception) {
    // No runtime configuration, credentials or exception contents in stdout.
    fwrite(STDERR, "Unable to discover the built-in onboarding module catalog.\n");
    exit(1);
}
