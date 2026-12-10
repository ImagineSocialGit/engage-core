<?php

namespace App\Modules\Messaging\Services;

use App\Modules\Messaging\Data\ReusableMessageTemplateAuthoringOption;
use App\Modules\Messaging\Models\MessageComposerDraft;
use App\Support\Modules\ModuleManager;
use LogicException;

/** Reusable authoring only: recipients and delivery timing remain with the consuming surface. */
final class MessageComposerFlow
{
    public const PANELS = ['context', 'setup', 'previous', 'content', 'review'];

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

    /** Contextual uses are not automatically standalone business contexts. */
    public function contexts(?MessageComposerDraft $draft = null): array
    {
        return array_map(static fn (array $item): string => $item['label'], $this->contextDetails($draft));
    }

    public function contextDetails(?MessageComposerDraft $draft = null): array
    {
        $contexts = [];
        foreach ($this->options() as $option) {
            $key = $option->context->moduleKey;
            if (! $option->showInComposer && $draft?->related_to !== $key) {
                continue;
            }
            $contexts[$key] ??= [
                'label' => $option->composerContextLabel ?? $option->context->moduleLabel,
                'help' => $option->composerContextHelp ?? '',
            ];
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

    public function purposeKey(ReusableMessageTemplateAuthoringOption $option): string
    {
        // Old/external contributors without explicit grouping remain individually selectable.
        return $option->composerPurposeKey ?? $option->key;
    }

    public function purposes(?string $context): array
    {
        $purposes = [];
        foreach ($this->optionsFor($context) as $option) {
            $key = $this->purposeKey($option);
            $purposes[$key] ??= [
                'label' => $option->composerPurposeLabel ?? $option->label,
                'help' => $option->composerPurposeHelp ?? $option->description,
                'channels' => [],
            ];
            if (isset($purposes[$key]['channels'][$option->channel])) {
                throw new LogicException('A composer purpose must identify at most one use per channel within a context.');
            }
            $purposes[$key]['channels'][$option->channel] = $option->key;
        }

        return $purposes;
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

    public function panels(MessageComposerDraft $draft): array
    {
        return ['context', $draft->creation_method === 'previous' ? 'previous' : 'setup', 'content', 'review'];
    }

    public function panel(MessageComposerDraft $draft): string
    {
        $panels = $this->panels($draft);
        if ($draft->panel === 'context' || ! array_key_exists((string) $draft->related_to, $this->contexts($draft))) {
            return 'context';
        }
        if (! in_array($draft->panel, $panels, true) || $this->selectedOption($draft) === null
            || ($draft->creation_method === 'previous' && $draft->source_version_id === null)) {
            return $panels[1];
        }
        if ($draft->panel === 'review' && ! $this->contentReady($draft)) {
            return 'content';
        }

        return $draft->panel;
    }

    public function contentReady(MessageComposerDraft $draft): bool
    {
        $option = $this->selectedOption($draft);

        return $option !== null && trim((string) $draft->name) !== '' && trim((string) $draft->body) !== ''
            && ($option->channel === 'email' ? trim((string) $draft->subject) !== '' : mb_strlen($draft->body) <= 1600);
    }

    public function visited(MessageComposerDraft $draft): array
    {
        $panels = $this->panels($draft);
        // Drafts saved before the navigation migration used a linear panel sequence.
        $visited = $draft->visited_panels ?? array_slice($panels, 0, max(0, (int) array_search($draft->panel, $panels, true)) + 1);

        return array_values(array_intersect($panels, [...$visited, $this->panel($draft)]));
    }

    public function adjacent(MessageComposerDraft $draft, string $panel, int $direction): string
    {
        $panels = $this->panels($draft);
        $index = array_search($panel, $panels, true);

        return $panels[max(0, min(count($panels) - 1, $index + $direction))];
    }
}