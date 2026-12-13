<?php

namespace App\Support\Deployment\Data;

use InvalidArgumentException;

final readonly class EnvironmentRequirement
{
    public const REQUIRED = 'required';
    public const OPTIONAL = 'optional';
    public const DEFAULTED = 'defaulted';

    public const VALUE_RULE_HTTP_ORIGIN = 'http_origin';
    public const VALUE_RULE_EMAIL_DOMAIN = 'email_domain';
    public const VALUE_RULE_POSITIVE_INTEGER = 'positive_integer';
    public const VALUE_RULE_INTERNAL_SIGNING_CREDENTIAL = 'internal_signing_credential';

    /**
     * @param array<int, string> $allowedValues
     * @param array<int, string> $inputChoices Choices for a missing public value, not a restriction on existing configuration.
     */
    public function __construct(
        public string $key,
        public string $requirement,
        public string $reason,
        public ?string $expectedValue = null,
        public array $allowedValues = [],
        public ?string $valueRule = null,
        public bool $provisionedAfterInstallation = false,
        public array $inputChoices = [],
        public ?string $standaloneDefault = null,
        public ?string $preferredEndpointRole = null,
    ) {
        if (! in_array($this->requirement, [self::REQUIRED, self::OPTIONAL, self::DEFAULTED], true)) {
            throw new InvalidArgumentException(
                "Unsupported environment requirement [{$this->requirement}] for [{$this->key}].",
            );
        }

        if ($this->provisionedAfterInstallation
            && ($this->requirement !== self::REQUIRED
                || $this->expectedValue !== null
                || $this->allowedValues !== []
                || $this->valueRule !== self::VALUE_RULE_INTERNAL_SIGNING_CREDENTIAL)) {
            throw new InvalidArgumentException('Invalid post-installation credential requirement.');
        }

        if (trim($this->reason) === '') {
            throw new InvalidArgumentException(
                "Environment requirement [{$this->key}] must include a reason.",
            );
        }

        $normalizedAllowedValues = [];

        foreach ($this->allowedValues as $value) {
            if (! is_string($value) || trim($value) === '') {
                throw new InvalidArgumentException(
                    "Environment requirement [{$this->key}] contains an invalid allowed value.",
                );
            }

            $value = trim($value);

            if (! in_array($value, $normalizedAllowedValues, true)) {
                $normalizedAllowedValues[] = $value;
            }
        }

        if ($normalizedAllowedValues !== $this->allowedValues) {
            throw new InvalidArgumentException(
                "Environment requirement [{$this->key}] allowed values must already be trimmed and unique.",
            );
        }

        if ($this->expectedValue !== null
            && $this->allowedValues !== []
            && ! in_array($this->expectedValue, $this->allowedValues, true)
        ) {
            throw new InvalidArgumentException(
                "Environment requirement [{$this->key}] expected value must be one of its allowed values.",
            );
        }

        if (! array_is_list($this->inputChoices) || count($this->inputChoices) > 64) {
            throw new InvalidArgumentException("Invalid input choices for [{$this->key}].");
        }
        foreach ($this->inputChoices as $choice) {
            if (! is_string($choice) || trim($choice) === '' || trim($choice) !== $choice
                || ($this->allowedValues !== [] && ! in_array($choice, $this->allowedValues, true))) {
                throw new InvalidArgumentException("Invalid input choice for [{$this->key}].");
            }
        }
        if (count(array_unique($this->inputChoices)) !== count($this->inputChoices)) {
            throw new InvalidArgumentException("Duplicate input choice for [{$this->key}].");
        }
        if ($this->expectedValue !== null && $this->inputChoices !== []
            && ! in_array($this->expectedValue, $this->inputChoices, true)) {
            throw new InvalidArgumentException("Expected value is not an input choice for [{$this->key}].");
        }
        if ($this->standaloneDefault !== null
            && (! in_array($this->standaloneDefault, $this->inputChoices, true)
                || ($this->expectedValue !== null && $this->standaloneDefault !== $this->expectedValue))) {
            throw new InvalidArgumentException("Invalid standalone default for [{$this->key}].");
        }
        if ($this->preferredEndpointRole !== null
            && ($this->valueRule !== self::VALUE_RULE_HTTP_ORIGIN
                || preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $this->preferredEndpointRole) !== 1
                || $this->inputChoices !== [] || $this->expectedValue !== null || $this->allowedValues !== [])) {
            throw new InvalidArgumentException("Invalid preferred endpoint role for [{$this->key}].");
        }

        if ($this->valueRule !== null
            && ! in_array($this->valueRule, self::valueRules(), true)
        ) {
            throw new InvalidArgumentException(
                "Unsupported environment value rule [{$this->valueRule}] for [{$this->key}].",
            );
        }
    }

    /**
     * @param array<int, string> $allowedValues
     */
    public static function required(
        string $key,
        string $reason,
        ?string $expectedValue = null,
        array $allowedValues = [],
        ?string $valueRule = null,
        array $inputChoices = [],
        ?string $standaloneDefault = null,
        ?string $preferredEndpointRole = null,
    ): self {
        return new self(
            key: $key,
            requirement: self::REQUIRED,
            reason: $reason,
            expectedValue: $expectedValue,
            allowedValues: $allowedValues,
            valueRule: $valueRule,
            inputChoices: $inputChoices,
            standaloneDefault: $standaloneDefault,
            preferredEndpointRole: $preferredEndpointRole,
        );
    }

    /** Required for operation, but issued by the authenticated credential lifecycle after installation. */
    public static function managedSigningCredential(string $key, string $reason): self
    {
        return new self(
            key: $key,
            requirement: self::REQUIRED,
            reason: $reason,
            valueRule: self::VALUE_RULE_INTERNAL_SIGNING_CREDENTIAL,
            provisionedAfterInstallation: true,
        );
    }

    public static function optional(
        string $key,
        string $reason,
        ?string $valueRule = null,
    ): self {
        return new self(
            key: $key,
            requirement: self::OPTIONAL,
            reason: $reason,
            valueRule: $valueRule,
        );
    }

    /**
     * @param array<int, string> $allowedValues
     */
    public static function defaulted(
        string $key,
        string $reason,
        array $allowedValues = [],
        ?string $valueRule = null,
    ): self {
        return new self(
            key: $key,
            requirement: self::DEFAULTED,
            reason: $reason,
            allowedValues: $allowedValues,
            valueRule: $valueRule,
        );
    }

    public function isRequired(): bool
    {
        return $this->requirement === self::REQUIRED;
    }

    /** @return array<int, string> */
    private static function valueRules(): array
    {
        return [
            self::VALUE_RULE_HTTP_ORIGIN,
            self::VALUE_RULE_EMAIL_DOMAIN,
            self::VALUE_RULE_POSITIVE_INTEGER,
            self::VALUE_RULE_INTERNAL_SIGNING_CREDENTIAL,
        ];
    }
}