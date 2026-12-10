<?php

namespace App\Modules\Messaging\Services;

use App\Modules\Messaging\Data\ReusableMessageTemplateAuthoringOption;
use App\Modules\Messaging\Models\MessageComposerDraft;
use App\Support\Modules\ModuleManager;

/** The first composer flow creates reusable copy, not a delivery or enrollment. */
final class MessageComposerFlow
{
    public const PANELS = ['context', 'setup', 'content', 'review'];

    public function __construct(
        private readonly ReusableMessageTemplateAuthoringGuide $guide,
        private readonly MessageChannelAvailability $channels,
        private readonly ModuleManager $modules,
    ) {}

    /** @return array<int, ReusableMessageTemplateAuthoringOption> */
    public function options(): array
    {
        return array_values(array_filter($this->guide->options(), fn (ReusableMessageTemplateAuthoringOption $option): bool =>
            $this->modules->enabled($option->context->moduleKey)
            && $this->channels->isVisibleForSurface(
                channel: $option->channel,
                surface: $option->context->surface,
                purpose: $option->context->purpose,
                scope: $option->context->scope,
            )
        ));
    }

    /** @return array<string, string> */
    public function contexts(): array
    {
        $contexts = [];

        foreach ($this->options() as $option) {
            $contexts[$option->context->moduleKey] = $option->context->moduleKey === 'broadcasts'
                ? 'General'
                : $option->context->moduleLabel;
        }

        return $contexts;
    }

    /** @return array<int, ReusableMessageTemplateAuthoringOption> */
    public function optionsFor(?string $context): array
    {
        return array_values(array_filter($this->options(), fn (ReusableMessageTemplateAuthoringOption $option): bool =>
            $option->context->moduleKey === $context
        ));
    }

    public function find(?string $key): ?ReusableMessageTemplateAuthoringOption
    {
        foreach ($this->options() as $option) {
            if ($option->key === $key) {
                return $option;
            }
        }

        return null;
    }

    public function selectedOption(MessageComposerDraft $draft): ?ReusableMessageTemplateAuthoringOption
    {
        $option = $this->find($draft->authoring_option);

        return $option?->context->moduleKey === $draft->related_to ? $option : null;
    }

    public function panel(MessageComposerDraft $draft): string
    {
        if (! in_array($draft->panel, self::PANELS, true) || $draft->panel === 'context') {
            return 'context';
        }

        if (! array_key_exists((string) $draft->related_to, $this->contexts())) {
            return 'context';
        }

        if ($draft->panel === 'setup' || $this->selectedOption($draft) === null) {
            return 'setup';
        }

        return $draft->panel;
    }

    public function adjacent(string $panel, int $direction): string
    {
        $index = array_search($panel, self::PANELS, true);

        return self::PANELS[max(0, min(count(self::PANELS) - 1, $index + $direction))];
    }
}