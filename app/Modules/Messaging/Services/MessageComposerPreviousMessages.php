<?php

namespace App\Modules\Messaging\Services;

use App\Modules\Messaging\Data\ReusableMessageTemplateAuthoringOption;
use App\Modules\Messaging\Models\MessageTemplatePreset;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/** Copies only compatible, unbound, published text messages until full authoring parity exists. */
final class MessageComposerPreviousMessages
{
    public function __construct(
        private readonly MessageComposerFlow $flow,
        private readonly ReusableMessageTemplateCatalog $catalog,
    ) {}

    public function page(?string $context, string $search): LengthAwarePaginator
    {
        $options = $this->flow->optionsFor($context);

        return $this->query($options)
            ->when($search !== '', fn (Builder $query) => $query->where('name', 'like', '%'.$search.'%'))
            ->orderByDesc('updated_at')->orderByDesc('id')
            ->paginate(20)->withQueryString()
            ->through(fn (MessageTemplatePreset $preset): array => $this->candidate($preset, $options));
    }

    public function find(?string $context, int $version): ?array
    {
        $options = $this->flow->optionsFor($context);
        $preset = $this->query($options)
            ->whereHas('canonicalTemplate', fn (Builder $query) => $query->where('current_version_id', $version))
            ->first();

        if ($preset === null) {
            return null;
        }
        $candidate = $this->candidate($preset, $options);

        return $candidate['version'] === $version ? $candidate : null;
    }

    private function query(array $options): Builder
    {
        return $this->catalog->activeQuery()
            ->whereHas('canonicalTemplate', fn (Builder $query) => $query->active()->whereHas('currentVersion'))
            ->with(['canonicalTemplate.currentVersion', 'catalogEntries' => fn ($query) => $query->active()->whereNull('context_type')->whereNull('context_id')])
            ->where(function (Builder $query) use ($options): void {
                $query->whereRaw('1 = 0');
                foreach ($options as $option) {
                    $context = $option->context;
                    $query->orWhere(fn (Builder $match) => $match
                        ->where('channel', $option->channel)
                        ->where('purpose', $context->purpose)
                        ->where('scope', $context->scope)
                        ->whereJsonContains('dispatch_keys', $context->dispatchKey)
                        ->whereHas('catalogEntries', fn (Builder $entry) => $entry->active()
                            ->where('module_key', $context->moduleKey)
                            ->where('group_key', $context->groupKey)
                            ->where('surface', $context->surface)
                            ->where('usage_type', $context->usageType)
                            ->whereNull('context_type')->whereNull('context_id')));
                }
            });
    }

    private function candidate(MessageTemplatePreset $preset, array $options): array
    {
        $version = $preset->canonicalTemplate?->currentVersion;
        $payload = $version?->payload() ?? [];
        $matches = array_values(array_filter($options, function (ReusableMessageTemplateAuthoringOption $option) use ($preset): bool {
            $context = $option->context;

            return $preset->channel === $option->channel
                && $preset->purpose === $context->purpose && $preset->scope === $context->scope
                && in_array($context->dispatchKey, $preset->dispatchKeys(), true)
                && $preset->catalogEntries->contains(fn ($entry): bool => $entry->module_key === $context->moduleKey
                    && $entry->group_key === $context->groupKey && $entry->surface === $context->surface
                    && $entry->usage_type === $context->usageType);
        }));
        $option = count($matches) === 1 ? $matches[0] : null;
        $email = $preset->channel === 'email';
        $subject = $email && is_string($payload['subject'] ?? null) ? $payload['subject'] : null;
        $body = $payload[$email ? 'body' : 'message'] ?? null;
        $plain = array_diff(array_keys($payload), $email ? ['subject', 'body'] : ['message']) === [];

        return [
            'version' => $version?->getKey(),
            'name' => $preset->name,
            'channel' => $preset->channel,
            'purpose' => $option?->composerPurposeLabel ?? $option?->label,
            'subject' => $subject,
            'body' => is_string($body) ? $body : '',
            'option' => $option?->key,
            'available' => $version !== null && $version->renderer_key === $preset->channel
                && $version->renderer_version === '1' && $option !== null && $plain && is_string($body) && trim($body) !== ''
                && mb_strlen($body) <= ($email ? 10000 : 1600)
                && (! $email || ($subject !== null && trim($subject) !== '' && mb_strlen($subject) <= 255)),
            'updated' => $preset->updated_at?->toDateString(),
        ];
    }
}