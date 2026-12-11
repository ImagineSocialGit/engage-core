<?php

namespace Tests\Unit\Deployment;

use App\Support\Deployment\Credentials\CoreCredentialCallerContributor;
use App\Support\Deployment\Credentials\CoreCredentialRecipientContributor;
use App\Support\Deployment\Credentials\CoreCredentialRecipientDefinition;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CoreCredentialRecipientDefinitionTest extends TestCase
{
    public function test_selection_does_not_inspect_peer_configuration_or_resolve_secrets(): void
    {
        $forms = $this->owner('forms', 'forms.external_intake');
        $donations = $this->owner('donations', 'donations.external_checkout', true);
        $definition = CoreCredentialRecipientDefinition::select([$donations, $forms], 'forms.external_intake', 'seo');
        self::assertSame('forms', $definition?->owner);
        self::assertSame(1, $forms->reads);
        self::assertSame(0, $donations->reads);
    }

    public function test_duplicate_owner_declaration_fails_before_reading_configuration(): void
    {
        $first = $this->owner('forms', 'forms.external_intake');
        $second = $this->owner('forms', 'forms.external_intake');
        try {
            CoreCredentialRecipientDefinition::select([$first, $second], 'forms.external_intake', 'seo');
            self::fail('Duplicate owner admitted.');
        } catch (RuntimeException) {
            self::assertSame(0, $first->reads);
            self::assertSame(0, $second->reads);
        }
    }

    public function test_old_owner_can_still_declare_callers_without_claiming_recipient_support(): void
    {
        $legacy = new class implements CoreCredentialCallerContributor {
            public function owner(): string { return 'donations'; }
            public function callerCapabilities(): iterable { yield ['purpose' => 'donations.external_checkout', 'source_platform' => 'seo']; }
            public function validateCaller(string $purpose, string $sourcePlatform, string $sourceClient, string $sourceOrigin): void {}
            public function runtimeBindings(): iterable { return []; }
        };
        self::assertSame($legacy, CoreCredentialRecipientDefinition::selectCaller([$legacy], 'donations.external_checkout', 'seo'));
        self::assertNull(CoreCredentialRecipientDefinition::select([$legacy], 'donations.external_checkout', 'seo'));
    }

    private function owner(string $owner, string $purpose, bool $malformed = false): CoreCredentialRecipientContributor
    {
        return new class($owner, $purpose, $malformed) implements CoreCredentialRecipientContributor {
            public int $reads = 0;
            public function __construct(private string $name, private string $purpose, private bool $malformed) {}
            public function owner(): string { return $this->name; }
            public function callerCapabilities(): iterable { yield ['purpose' => $this->purpose, 'source_platform' => 'seo']; }
            public function validateCaller(string $purpose, string $sourcePlatform, string $sourceClient, string $sourceOrigin): void { throw new RuntimeException('Unexpected caller mutation path.'); }
            public function runtimeBindings(): iterable { throw new RuntimeException('Unexpected runtime proof path.'); }
            public function recipientDefinition(string $purpose): CoreCredentialRecipientDefinition
            {
                $this->reads++;
                if ($this->malformed) {
                    throw new RuntimeException('Malformed peer configuration.');
                }
                return new CoreCredentialRecipientDefinition($this->name, ['enabled' => false], [], 'source_origin');
            }
        };
    }
}
