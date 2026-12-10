<x-messaging.composer.frame>
    @php
        $labels = ['context' => 'Related to', 'setup' => 'Message setup', 'content' => 'Content', 'review' => 'Review'];
        $step = array_search($panel, $panels, true) + 1;
        $inputClass = 'block w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 text-slate-900';
    @endphp
    <div class="shrink-0 border-b border-slate-200 px-4 py-4 sm:px-8">
        <ol aria-label="Message creation progress" class="grid grid-cols-4 gap-2 text-xs sm:text-sm">
            @foreach($panels as $index => $item)
                <li @if($item === $panel) aria-current="step" @endif class="border-t-4 pt-2 {{ $item === $panel ? 'border-slate-950 font-bold text-slate-950' : ($index < $step - 1 ? 'border-slate-400 text-slate-700' : 'border-slate-200 text-slate-500') }}">
                    {{ $index + 1 }}. {{ $labels[$item] }}
                </li>
            @endforeach
        </ol>
    </div>
    <form method="POST" action="{{ route('crm.messaging.composer.update', ['draft' => $draft->getKey()]) }}" class="flex min-h-0 flex-1 flex-col" data-message-composer-panel="{{ $panel }}"
        x-data="{ dirty: {{ $errors->any() && $panel !== 'review' ? 'true' : 'false' }} }"
        x-on:input="dirty = true"
        x-on:change="dirty = true"
        x-on:submit="dirty = false"
        x-on:beforeunload.window="if (dirty) { $event.preventDefault(); $event.returnValue = '' }"
    >
        @csrf
        @method('PATCH')
        <input type="hidden" name="revision" value="{{ $draft->revision }}">
        <input type="hidden" name="panel" value="{{ $panel }}">
        {{-- Implicit submission (Enter in a text field) saves, never publishes. --}}
        <button type="submit" name="intent" value="save" hidden></button>
        <section class="mx-auto min-h-0 w-full max-w-3xl flex-1 space-y-5 overflow-y-auto p-4 sm:p-8">
            @if(session('status'))
                <p role="status" class="rounded-lg bg-emerald-50 p-3 text-emerald-900">{{ session('status') }}</p>
            @endif
            @if($errors->any())
                <ul role="alert" class="list-disc rounded-lg bg-red-50 p-4 pl-8 text-red-900">
                    @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
                </ul>
            @endif
            @if($draft->panel !== $panel)
                <p role="status" class="rounded-lg bg-amber-50 p-3 text-amber-900">Some options have changed. Choose an available message use to continue. Your saved copy is retained.</p>
            @endif
            @if($panel === 'context')
                <fieldset class="space-y-3">
                    <legend class="mb-3 text-xl font-bold">What is this message related to?</legend>
                    @forelse($contexts as $key => $label)
                        <label class="flex cursor-pointer items-center gap-3 rounded-xl border border-slate-200 p-4">
                            <input type="radio" name="related_to" value="{{ $key }}" @checked(old('related_to', $draft->related_to) === $key)>
                            <span class="font-semibold">{{ $label }}</span>
                        </label>
                    @empty
                        <p class="text-slate-600">No message uses are currently available.</p>
                    @endforelse
                </fieldset>
            @elseif($panel === 'setup')
                <fieldset class="space-y-3">
                    <legend class="mb-3 text-xl font-bold">What will this message be used for?</legend>
                    <p class="text-sm text-slate-600">Choose the type of message and how it will be delivered. Recipients will be selected when the message is used.</p>
                    @foreach($options as $item)
                        <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-4">
                            <input type="radio" class="mt-1" name="authoring_option" value="{{ $item->key }}" @checked(old('authoring_option', $draft->authoring_option) === $item->key)>
                            <span class="min-w-0">
                                <span class="block font-semibold">{{ $item->label }}</span>
                                <span class="block text-sm text-slate-600">{{ $item->description }}</span>
                            </span>
                        </label>
                    @endforeach
                </fieldset>
            @elseif($panel === 'content')
                <h2 class="text-xl font-bold">Write your message</h2>
                <div>
                    <label for="composer-name" class="mb-1 block font-semibold">Message name</label>
                    <input id="composer-name" name="name" maxlength="191" value="{{ old('name', $draft->name) }}" placeholder="{{ $option->namePlaceholder }}" class="{{ $inputClass }}">
                    <p class="mt-1 text-sm text-slate-600">Use a name that will help you find this message later.</p>
                </div>
                @if($option->channel === 'email')
                    <div>
                        <label for="composer-subject" class="mb-1 block font-semibold">Subject</label>
                        <input id="composer-subject" name="subject" maxlength="255" value="{{ old('subject', $draft->subject) }}" class="{{ $inputClass }}">
                    </div>
                @endif
                <div>
                    <label for="composer-body" class="mb-1 block font-semibold">Message</label>
                    <textarea id="composer-body" name="body" rows="10" maxlength="10000" class="{{ $inputClass }}">{{ old('body', $draft->body) }}</textarea>
                    @if($option->channel === 'sms')<p class="mt-1 text-sm text-slate-600">Text messages must be 1,600 characters or fewer before creating the message.</p>@endif
                </div>
                @if($availableFields !== [])
                    <details class="rounded-xl border border-slate-200 p-4">
                        <summary class="cursor-pointer font-semibold">Available personalized information</summary>
                        @foreach($availableFields as $group)
                            <h3 class="mt-3 text-sm font-bold">{{ $group['label'] }}</h3>
                            <div class="mt-2 space-y-1">
                                @foreach($group['fields'] as $field)
                                    <p class="break-words text-sm"><span class="font-medium">{{ $field['label'] }}</span> · <code>{{ $field['syntax'] }}</code></p>
                                @endforeach
                            </div>
                        @endforeach
                    </details>
                @endif
            @elseif($panel === 'review')
                <h2 class="text-xl font-bold">Review your message</h2>
                <p class="text-sm text-slate-600">This creates reusable copy, not a delivery. Personalized fields are shown as written here; their values are filled when the message is used.</p>
                <dl class="space-y-2 rounded-xl border border-slate-200 p-4 text-sm">
                    <div><dt class="font-semibold">Name</dt><dd class="break-words">{{ $draft->name }}</dd></div>
                    <div><dt class="font-semibold">Related to</dt><dd>{{ $contexts[$draft->related_to] }}</dd></div>
                    <div><dt class="font-semibold">Use</dt><dd>{{ $option->label }}</dd></div>
                    @if($option->channel === 'email')<div><dt class="font-semibold">Subject</dt><dd class="break-words">{{ $draft->subject }}</dd></div>@endif
                    <div><dt class="font-semibold">Message</dt><dd class="whitespace-pre-wrap break-words">{{ $draft->body }}</dd></div>
                </dl>
            @endif
        </section>
        <footer class="flex shrink-0 flex-wrap items-center justify-between gap-2 border-t border-slate-200 bg-white p-4 sm:px-8">
            <div class="flex flex-wrap items-center gap-2">
                @if($panel !== 'context')
                    <button name="intent" value="back" class="rounded-lg border border-slate-300 px-4 py-2 font-semibold">Back</button>
                @endif
                <button name="intent" value="save" class="rounded-lg border border-slate-300 px-4 py-2 font-semibold">Save current state</button>
            </div>
            @if($panel === 'review')
                <button name="intent" value="publish" class="rounded-lg bg-slate-950 px-5 py-2 font-semibold text-white">Create message</button>
            @elseif($panel !== 'context' || $contexts !== [])
                <button name="intent" value="next" class="rounded-lg bg-slate-950 px-5 py-2 font-semibold text-white">Next</button>
            @endif
        </footer>
    </form>
    <div class="flex shrink-0 flex-wrap items-center justify-between gap-3 px-4 pb-4 text-sm sm:px-8">
        <a href="{{ route('crm.messaging.composer.index') }}" class="font-semibold text-slate-600 underline">Saved drafts</a>
        <details>
            <summary class="cursor-pointer font-semibold text-red-700">Discard draft</summary>
            <form method="POST" action="{{ route('crm.messaging.composer.destroy', ['draft' => $draft->getKey()]) }}" class="mt-2 space-y-2">
                @csrf
                @method('DELETE')
                <input type="hidden" name="revision" value="{{ $draft->revision }}">
                <p>Discard this unfinished message permanently?</p>
                <button class="rounded-lg bg-red-700 px-3 py-2 font-semibold text-white">Confirm discard</button>
            </form>
        </details>
    </div>
</x-messaging.composer.frame>