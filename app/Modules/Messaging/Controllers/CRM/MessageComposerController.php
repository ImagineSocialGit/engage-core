<?php

namespace App\Modules\Messaging\Controllers\CRM;

use App\Http\Controllers\Controller;
use App\Modules\Messaging\Actions\CreateReusableMessageTemplateAction;
use App\Modules\Messaging\Models\MessageComposerDraft;
use App\Modules\Messaging\Services\MessageComposerFlow;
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
    public function __construct(private readonly MessageComposerFlow $flow) {}

    public function index(Request $request): Response
    {
        return response()->view('crm.messaging.composer.index', [
            'drafts' => $this->ownedDrafts($request)->latest('updated_at')->orderByDesc('id')->paginate(20),
            'contexts' => $this->flow->contexts(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['use' => ['nullable', 'string', 'max:128']]);
        $key = $data['use'] ?? null;
        $option = $this->flow->find($key);

        if ($this->flow->options() === []) {
            throw ValidationException::withMessages(['use' => 'No message uses are currently available.']);
        }

        if ($key !== null && $option === null) {
            throw ValidationException::withMessages(['use' => 'This message use is no longer available.']);
        }

        $draft = MessageComposerDraft::query()->create([
            'user_id' => $request->user()->getKey(),
            'panel' => $option === null ? 'context' : 'content',
            'revision' => 1,
            'related_to' => $option?->context->moduleKey,
            'authoring_option' => $option?->key,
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
            'panels' => MessageComposerFlow::PANELS,
            'contexts' => $this->flow->contexts(),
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
            'intent' => ['required', Rule::in(['back', 'next', 'save', 'publish'])],
        ]);

        return DB::transaction(function () use ($request, $draft, $create, $data): RedirectResponse {
            $record = $this->ownedDrafts($request)->lockForUpdate()->findOrFail($draft);
            $panel = $this->flow->panel($record);
            abort_if($record->revision !== (int) $data['revision'] || $panel !== $data['panel'], 409, 'This draft or its available options changed. Reopen the draft before continuing.');

            $intent = $data['intent'];
            $advance = $intent === 'next';
            abort_if($intent === 'publish' && $panel !== 'review', 422);
            abort_if($intent === 'next' && $panel === 'review', 422);

            if ($panel === 'context') {
                $input = $request->validate([
                    'related_to' => [$advance ? 'required' : 'nullable', 'string', Rule::in(array_keys($this->flow->contexts()))],
                ]);
                $context = $input['related_to'] ?? null;
                if ($record->related_to !== $context) {
                    $record->related_to = $context;
                    $record->authoring_option = null;
                }
            } elseif ($panel === 'setup') {
                $input = $request->validate([
                    'authoring_option' => [$advance ? 'required' : 'nullable', 'string', Rule::in(array_map(
                        static fn ($option): string => $option->key,
                        $this->flow->optionsFor($record->related_to),
                    ))],
                ]);
                $record->authoring_option = $input['authoring_option'] ?? null;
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
                'back' => $this->flow->adjacent($panel, -1),
                'next' => $this->flow->adjacent($panel, 1),
                default => $panel,
            };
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