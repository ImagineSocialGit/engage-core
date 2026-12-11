<?php

namespace App\Support\Deployment\Credentials;

use Closure;
use RuntimeException;

/** Capability-owned, in-process configuration; never serialize or expose this object. */
final readonly class CoreCredentialRecipientDefinition
{
    /** @param array<string, bool> $environmentKeys Key => secret */
    public function __construct(
        public string $owner,
        public mixed $configuration,
        public array $environmentKeys,
        public string $originField,
        public bool $permitsNullInlineSecret = false,
        private ?Closure $metadataValidator = null,
    ) {}

    /** Resolve the existing caller capability without reading any owner configuration. */
    public static function selectCaller(iterable $contributors, string $purpose, string $sourcePlatform): ?CoreCredentialCallerContributor
    {
        $matches = [];
        foreach ($contributors as $contributor) {
            if (! $contributor instanceof CoreCredentialCallerContributor) {
                continue;
            }
            foreach ($contributor->callerCapabilities() as $capability) {
                if (! is_array($capability) || count($capability) !== 2
                    || ! is_string($capability['purpose'] ?? null)
                    || ! is_string($capability['source_platform'] ?? null)
                ) {
                    throw new RuntimeException('recipient_owner_capability_invalid');
                }
                if ($capability['purpose'] === $purpose && $capability['source_platform'] === $sourcePlatform) {
                    $matches[] = $contributor;
                }
            }
        }
        if (count($matches) > 1) {
            throw new RuntimeException('recipient_owner_capability_ambiguous');
        }
        return $matches[0] ?? null;
    }

    /** Select only the requested capability using the existing runtime contributor tag. */
    public static function select(iterable $contributors, string $purpose, string $sourcePlatform): ?self
    {
        $owner = self::selectCaller($contributors, $purpose, $sourcePlatform);
        if (! $owner instanceof CoreCredentialRecipientContributor) {
            return null;
        }
        $definition = $owner->recipientDefinition($purpose);
        if ($definition->owner !== $owner->owner()) {
            throw new RuntimeException('recipient_owner_definition_mismatch');
        }

        return $definition;
    }

    /** @param array<string, mixed> $slot */
    public function validMetadata(array $slot, string $sourcePlatform, string $callerId, string $sourceOrigin): bool
    {
        return $this->metadataValidator === null
            || ($this->metadataValidator)($slot, $sourcePlatform, $callerId, $sourceOrigin) === true;
    }
}
