<?php

namespace App\Support\Deployment\Data;

use App\Support\Environment\Data\EnvironmentVariableDefinition;

final readonly class ResolvedEnvironmentRequirement
{
    public const STATUS_READY = 'ready';
    public const STATUS_MISSING = 'missing';
    public const STATUS_UNRESOLVED = 'unresolved';
    public const STATUS_MISMATCH = 'mismatch';
    public const STATUS_INVALID = 'invalid';
    public const STATUS_DEFAULT = 'default';
    public const STATUS_OPTIONAL = 'optional';

    public function __construct(
        public EnvironmentVariableDefinition $definition,
        public EnvironmentRequirement $requirement,
        public string $owner,
        public string $status,
        public string $targetPath,
        public bool $persisted,
    ) {}

    public function blocksDeployment(): bool
    {
        if (in_array($this->status, [
            self::STATUS_MISMATCH,
            self::STATUS_INVALID,
        ], true)) {
            return true;
        }

        return $this->requirement->isRequired()
            && in_array($this->status, [
                self::STATUS_MISSING,
                self::STATUS_UNRESOLVED,
            ], true);
    }

    public function pendingManagedCredential(): bool
    {
        return $this->requirement->provisionedAfterInstallation
            && $this->status === self::STATUS_MISSING
            && ! $this->persisted;
    }

    public function blocksInstallation(): bool
    {
        return $this->blocksDeployment() && ! $this->pendingManagedCredential();
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->definition->key,
            'scope' => $this->definition->scope,
            'owner' => $this->owner,
            'secret' => $this->definition->secret,
            'requirement' => $this->requirement->requirement,
            'reason' => $this->requirement->reason,
            'provisioned_after_installation' => $this->requirement->provisionedAfterInstallation,
            'status' => $this->status,
            'allowed_values' => $this->requirement->allowedValues,
            'expected_value' => $this->definition->secret
                ? null
                : $this->requirement->expectedValue,
            'value_rule' => $this->requirement->valueRule,
            ...(! $this->definition->secret && $this->requirement->inputChoices !== []
                ? ['input_choices' => $this->requirement->inputChoices] : []),
            ...(! $this->definition->secret && $this->requirement->standaloneDefault !== null
                ? ['standalone_default' => $this->requirement->standaloneDefault] : []),
            ...(! $this->definition->secret && $this->requirement->preferredEndpointRole !== null
                ? ['preferred_endpoint_role' => $this->requirement->preferredEndpointRole] : []),
            'target_path' => $this->targetPath,
            'persisted' => $this->persisted,
        ];
    }
}