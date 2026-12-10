<?php

namespace App\Modules\Messaging\Controllers\CRM;

use App\Http\Controllers\Controller;
use App\Modules\Messaging\Actions\CreateReusableMessageTemplateAction;
use App\Modules\Messaging\Models\MessageComposerDraft;
use App\Modules\Messaging\Services\MessageComposerFlow;
use App\Modules\Messaging\Services\MessageComposerPreviousMessages;
use App\Modules\Messaging\Services\MessageTemplateAuthoringFieldPresenter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class MessageComposerController extends Controller
{
    public function __construct(private readonly MessageComposerFlow $flow, private readonly MessageComposerPreviousMessages $previous) {}

    public function index(Request $request): Response
    {
        return response()->view('crm.messaging.composer.index', [
            'drafts' => $this->ownedDrafts($request)->latest('updated_at')->orderByDesc('id')->paginate(20),
            'contexts' => $this->flow->contexts(),
            'draftContextLabels' => collect($this->flow->options())->mapWithKeys(fn ($option): array => [
                $option->context->moduleKey => $option->composerContextLabel ?? $option->context->moduleLabel,
            ])->all(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'use' => ['nullable', 'string', 'max:128', 'prohibits:related_to'],
            'related_to' => ['nullable', 'string', Rule::in(array_keys($this->flow->contexts()))],
        ]);
        $key = $data['use'] ?? null;
        $option = $this->flow->find($key);

        if ($key === null && $this->flow->contexts() === []) {
            throw ValidationException::withMessages(['use' => 'No message uses are currently available.']);
        }

        if ($key !== null && $option === null) {
            throw ValidationException::withMessages(['use' => 'This message use is no longer available.']);
        }

        $draft = MessageComposerDraft::query()->create([
            'user_id' => $request->user()->getKey(),
            'panel' => $option === null ? 'context' : 'content',
            'revision' => 1,
            'related_to' => $option?->context->moduleKey ?? ($data['related_to'] ?? null),
            'authoring_option' => $option?->key,
            'creation_method' => 'new',
            'visited_panels' => [$option === null ? 'context' : 'content'],
        ]);

        return $this->redirectToDraft($draft);
    }

    public function show(Request $request, string $draft, MessageTemplateAuthoringFieldPresenter $fields): Response
    {
        $record = $this->ownedDrafts($request)->findOrFail($draft);
        $panel = $this->flow->panel($record);
        $option = $this->flow->selectedOption($record);

        return response()->view('crm.messaging.composer.show', [
            'draft' => $record,
            'panel' => $panel,
            'panels' => $this->flow->panels($record),
            'visitedPanels' => $this->flow->visited($record),
            'contexts' => $this->flow->contexts($record),
            'contextDetails' => $this->flow->contextDetails($record),
            'purposes' => $this->flow->purposes($record->related_to),
            'selectedPurpose' => $option === null ? $record->purpose_choice : $this->flow->purposeKey($option),
            'selectedChannel' => $option?->channel ?? $record->channel_choice,
            'previousMessages' => $panel === 'previous' ? $this->previous->page($record->related_to, mb_substr(is_string($request->query('search')) ? $request->query('search') : '', 0, 100)) : null,
            'options' => $this->flow->optionsFor($record->related_to),
            'option' => $option,
            'availableFields' => $panel === 'content' && $option !== null
                ? $fields->groupsForContext($option->context->dispatchKey)
                : [],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, string $draft, CreateReusableMessageTemplateAction $create): RedirectResponse
    {
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'panel' => ['required', Rule::in(MessageComposerFlow::PANELS)],
            'intent' => ['required', Rule::in(['back', 'next', 'save', 'publish', ...array_map(static fn (string $panel): string => 'jump:'.$panel, MessageComposerFlow::PANELS)])],
        ]);

        return DB::transaction(function () use ($request, $draft, $create, $data): RedirectResponse {
            $record = $this->ownedDrafts($request)->lockForUpdate()->findOrFail($draft);
            $panel = $this->flow->panel($record);
            abort_if($record->revision !== (int) $data['revision'] || $panel !== $data['panel'], 409, 'This draft or its available options changed. Reopen the draft before continuing.');

            $intent = $data['intent'];
            $panels = $this->flow->panels($record);
            $visited = $this->flow->visited($record);
            $jump = str_starts_with($intent, 'jump:') ? substr($intent, 5) : null;
            abort_if($jump !== null && (! in_array($jump, $visited, true) || ! in_array($jump, $panels, true)), 422);
            $position = array_search($panel, $panels, true);
            $advance = $intent === 'next' || ($jump !== null && array_search($jump, $panels, true) > $position);
            $invalidateLater = false;
            abort_if($intent === 'publish' && $panel !== 'review', 422);
            abort_if($intent === 'next' && $panel === 'review', 422);

            if ($panel === 'context') {
                $input = $request->validate([
                    'related_to' => [$advance ? 'required' : 'nullable', 'string', Rule::in(array_keys($this->flow->contexts($record)))],
                    'creation_method' => [$advance ? 'required' : 'nullable', Rule::in(['new', 'previous'])],
                ]);
                $context = $input['related_to'] ?? null;
                $method = $input['creation_method'] ?? $record->creation_method;
                if ($record->related_to !== $context || $record->creation_method !== $method) {
                    $record->related_to = $context;
                    $record->creation_method = $method;
                    $record->authoring_option = null;
                    $record->source_version_id = null;
                    $record->purpose_choice = null;
                    $record->channel_choice = null;
                    $invalidateLater = true;
                }
            } elseif ($panel === 'setup') {
                $purposes = $this->flow->purposes($record->related_to);
                $input = $request->validate([
                    'message_purpose' => [$advance ? 'required' : 'nullable', 'string', Rule::in(array_keys($purposes))],
                    'channel' => [$advance ? 'required' : 'nullable', Rule::in(['email', 'sms'])],
                ]);
                $purpose = $input['message_purpose'] ?? null;
                $channel = $input['channel'] ?? null;
                $key = $purposes[$purpose]['channels'][$channel] ?? null;
                $record->purpose_choice = $purpose;
                $record->channel_choice = $key !== null ? $channel : null;
                if ($advance && $key === null) {
                    throw ValidationException::withMessages(['channel' => 'Choose an available way to send this message.']);
                }
                if ($record->authoring_option !== $key) {
                    $record->authoring_option = $key;
                    $invalidateLater = true;
                }
            } elseif ($panel === 'previous') {
                $input = $request->validate(['previous_version' => ['nullable', 'integer', 'min:1']]);
                $version = isset($input['previous_version']) ? (int) $input['previous_version'] : null;
                if ($version !== null && ($version !== $record->source_version_id || $this->flow->selectedOption($record) === null)) {
                    $candidate = $this->previous->find($record->related_to, $version);
                    if ($candidate === null || ! $candidate['available']) {
                        throw ValidationException::withMessages(['previous_version' => 'This message cannot be copied here. Choose an available message.']);
                    }
                    $record->authoring_option = $candidate['option'];
                    $record->purpose_choice = null;
                    $record->channel_choice = null;
                    $record->source_version_id = $version;
                    $record->name = mb_substr($candidate['name'], 0, 181).' (copy)';
                    $record->subject = $candidate['subject'];
                    $record->body = $candidate['body'];
                    $invalidateLater = true;
                }
                if ($advance && ($record->source_version_id === null || $this->flow->selectedOption($record) === null)) {
                    throw ValidationException::withMessages(['previous_version' => 'Choose a previous message to continue.']);
                }
            } elseif ($panel === 'content') {
                $option = $this->flow->selectedOption($record);
                $email = $option->channel === 'email';
                $input = $request->validate([
                    'name' => [$advance ? 'required' : 'nullable', 'string', 'max:191'],
                    'subject' => [$advance && $email ? 'required' : 'nullable', 'string', 'max:255'],
                    // Retain longer copy when saving or returning from a channel change.
                    'body' => [$advance ? 'required' : 'nullable', 'string', $advance && ! $email ? 'max:1600' : 'max:10000'],
                ]);
                $record->name = $input['name'] ?? null;
                if ($email) {
                    $record->subject = $input['subject'] ?? null;
                }
                $record->body = $input['body'] ?? null;
            }

            if ($intent === 'publish') {
                $option = $this->flow->selectedOption($record);
                try {
                    $preset = $create->handle(
                        name: (string) $record->name,
                        channel: $option->channel,
                        payload: $option->channel === 'email'
                            ? ['subject' => (string) $record->subject, 'body' => (string) $record->body]
                            : ['message' => (string) $record->body],
                        context: $option->context,
                        createdBy: $request->user(),
                    );
                } catch (InvalidArgumentException $exception) {
                    throw ValidationException::withMessages(['message' => $exception->getMessage()]);
                }

                $record->delete();

                return redirect()->route('crm.messaging.message-templates.index', [
                    'group' => $option->context->groupKey,
                    'preset' => $preset->getKey(),
                ])->with('status', 'Message created.');
            }

            $record->panel = match ($intent) {
                'back' => $this->flow->adjacent($record, $panel, -1),
                'next' => $this->flow->adjacent($record, $panel, 1),
                default => $jump === null ? $panel : ($advance && $invalidateLater ? $this->flow->adjacent($record, $panel, 1) : $jump),
            };
            if ($invalidateLater) {
                $visited = array_slice($panels, 0, $position + 1);
            }
            $record->panel = $this->flow->panel($record);
            $record->visited_panels = array_values(array_intersect($this->flow->panels($record), [...$visited, $panel, $record->panel]));
            $record->revision++;
            $record->save();

            $response = $this->redirectToDraft($record);

            return $intent === 'save' ? $response->with('status', 'Current state saved.') : $response;
        });
    }

    public function destroy(Request $request, string $draft): RedirectResponse
    {
        $data = $request->validate(['revision' => ['required', 'integer', 'min:1']]);

        DB::transaction(function () use ($request, $draft, $data): void {
            $record = $this->ownedDrafts($request)->lockForUpdate()->findOrFail($draft);
            abort_if($record->revision !== (int) $data['revision'], 409);
            $record->delete();
        });

        return redirect()->route('crm.messaging.composer.index')->with('status', 'Draft discarded.');
    }

    private function ownedDrafts(Request $request): Builder
    {
        return MessageComposerDraft::query()->where('user_id', $request->user()->getKey());
    }

    private function redirectToDraft(MessageComposerDraft $draft): RedirectResponse
    {
        return redirect()->route('crm.messaging.composer.show', ['draft' => $draft->getKey()]);
    }
}