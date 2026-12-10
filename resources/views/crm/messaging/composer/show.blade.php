<x-messaging.composer.frame>
    @php
        $labels = ['context' => 'Related to', 'setup' => 'Message setup', 'previous' => 'Existing message', 'content' => 'Content', 'review' => 'Review'];
        $inputClass = 'block w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 text-slate-900';
    @endphp
    @if($panel === 'previous')
        <form id="composer-previous-search" method="GET" action="{{ route('crm.messaging.composer.show', ['draft' => $draft->getKey()]) }}"></form>
    @endif
    <form method="POST" action="{{ route('crm.messaging.composer.update', ['draft' => $draft->getKey()]) }}" class="flex min-h-0 flex-1 flex-col" data-message-composer-panel="{{ $panel }}"
        x-data="{ dirty: {{ $errors->any() && $panel !== 'review' ? 'true' : 'false' }} }"
        x-on:input="if ($event.target.form === $el) dirty = true"
        x-on:change="if ($event.target.form === $el) dirty = true"
        x-on:submit="dirty = false"
        x-on:beforeunload.window="if (dirty) { $event.preventDefault(); $event.returnValue = '' }"
    >
        @csrf
        @method('PATCH')
        <input type="hidden" name="revision" value="{{ $draft->revision }}">
        <input type="hidden" name="panel" value="{{ $panel }}">
        {{-- Implicit submission (Enter in a text field) saves, never publishes. --}}
        <button type="submit" name="intent" value="save" hidden></button>
        <div class="shrink-0 border-b border-slate-200 px-4 py-4 sm:px-8">
            <ol aria-label="Message creation progress" class="grid grid-cols-4 gap-2 text-xs sm:text-sm">
                @foreach($panels as $index => $item)
                    <li @if($item === $panel) aria-current="step" @endif class="border-t-4 pt-2 {{ $item === $panel ? 'border-slate-950 font-bold text-slate-950' : (in_array($item, $visitedPanels, true) ? 'border-slate-400 text-slate-700' : 'border-slate-200 text-slate-500') }}">
                        @if($item !== $panel && in_array($item, $visitedPanels, true))
                            <button type="submit" name="intent" value="jump:{{ $item }}" class="w-full text-left font-semibold text-slate-700 hover:underline focus-visible:underline">
                                {{ $index + 1 }}. {{ $labels[$item] }}
                            </button>
                        @else
                            {{ $index + 1 }}. {{ $labels[$item] }}
                        @endif
                    </li>
                @endforeach
            </ol>
        </div>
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
                <div class="space-y-3" x-data="{ context: @js(old('related_to', $draft->related_to)), details: @js($contextDetails) }">
                    <label for="composer-context" class="block text-xl font-bold">What is this message related to?</label>
                    <select id="composer-context" name="related_to" class="{{ $inputClass }}" x-model="context">
                        <option value="">Choose what this message is about</option>
                        @foreach($contexts as $key => $label)
                            <option value="{{ $key }}" @selected(old('related_to', $draft->related_to) === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <p class="min-h-6 text-sm text-slate-600" x-text="details[context]?.help || 'Choose a topic to see examples.'"></p>
                    @if($contexts === [])<p class="text-slate-600">No message uses are currently available.</p>@endif
                    <fieldset class="space-y-3 pt-4">
                        <legend class="text-lg font-bold">How would you like to create your message?</legend>
                        <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-4">
                            <input type="radio" class="mt-1" name="creation_method" value="previous" @checked(old('creation_method', $draft->creation_method) === 'previous')>
                            <span><span class="block font-semibold">Create from an existing message</span><span class="block text-sm text-slate-600">Start with a copy of a message you already have.</span></span>
                        </label>
                        <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-4">
                            <input type="radio" class="mt-1" name="creation_method" value="new" @checked(old('creation_method', $draft->creation_method) === 'new')>
                            <span><span class="block font-semibold">Create a new message</span><span class="block text-sm text-slate-600">Start from scratch.</span></span>
                        </label>
                    </fieldset>
                </div>
            @elseif($panel === 'setup')
                @php
                    $initialPurpose = old('message_purpose', $selectedPurpose);
                    if (! is_string($initialPurpose) || ! isset($purposes[$initialPurpose])) $initialPurpose = count($purposes) === 1 ? array_key_first($purposes) : '';
                    $initialChannel = old('channel', $selectedChannel);
                    $channels = $purposes[$initialPurpose]['channels'] ?? [];
                    if (! is_string($initialChannel) || ! isset($channels[$initialChannel])) $initialChannel = count($channels) === 1 ? array_key_first($channels) : '';
                @endphp
                <div class="space-y-6" x-data="{ purposes: @js($purposes), purpose: @js($initialPurpose), channel: @js($initialChannel), chooseChannel() { const available = Object.keys(this.purposes[this.purpose]?.channels || {}); if (!available.includes(this.channel)) this.channel = available.length === 1 ? available[0] : ''; } }">
                    <fieldset class="space-y-3">
                        <legend class="mb-3 text-xl font-bold">What will this message be used for?</legend>
                        @foreach($purposes as $key => $purpose)
                            <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-4">
                                <input type="radio" class="mt-1" name="message_purpose" value="{{ $key }}" x-model="purpose" x-on:change="chooseChannel()" @checked($initialPurpose === $key)>
                                <span class="min-w-0">
                                    <span class="block font-semibold">{{ $purpose['label'] }}</span>
                                    <span class="block text-sm text-slate-600">{{ $purpose['help'] }}</span>
                                </span>
                            </label>
                        @endforeach
                    </fieldset>
                    <fieldset class="space-y-3" x-show="purpose !== ''">
                        <legend class="mb-2 text-lg font-bold">How will the message be sent?</legend>
                        @foreach(['email' => 'Email', 'sms' => 'Text message (SMS)'] as $key => $label)
                            @if(collect($purposes)->contains(fn ($item) => isset($item['channels'][$key])))
                                <label class="flex cursor-pointer items-center gap-3 rounded-xl border border-slate-200 p-4" x-show="purposes[purpose]?.channels?.[@js($key)]">
                                    <input type="radio" name="channel" value="{{ $key }}" x-model="channel" :disabled="!purposes[purpose]?.channels?.[@js($key)]" @checked($initialChannel === $key)>
                                    <span class="font-semibold">{{ $label }}</span>
                                </label>
                            @endif
                        @endforeach
                    </fieldset>
                    <p class="text-sm text-slate-600">You'll choose who receives this message when you use it.</p>
                </div>
            @elseif($panel === 'previous')
                <h2 class="text-xl font-bold">Choose an existing message</h2>
                <p class="text-sm text-slate-600">Choose a message to copy. The original and its delivery rules will not change. Messages with attachments, buttons or other advanced settings are not yet copyable in this composer.</p>
                <div class="flex gap-2">
                    <input type="search" form="composer-previous-search" name="search" value="{{ is_string(request()->query('search')) ? request()->query('search') : '' }}" maxlength="100" aria-label="Search previous messages" placeholder="Search by name" class="{{ $inputClass }}">
                    <button type="submit" form="composer-previous-search" class="rounded-lg border border-slate-300 px-4 py-2 font-semibold">Search</button>
                </div>
                @if($draft->source_version_id !== null && $option !== null)
                    <p class="rounded-lg bg-slate-50 p-3 text-sm">Your copy, <strong>{{ $draft->name }}</strong>, is saved. Continue to keep your edits, or select a different message to replace the copy.</p>
                @endif
                @php
                    $previousSelection = old('previous_version', $draft->source_version_id);
                    $previousSelection = is_scalar($previousSelection) ? (string) $previousSelection : '';
                @endphp
                <div class="grid gap-4 lg:grid-cols-2" x-data="{ selected: @js($previousSelection), messages: @js($previousMessages->items()) }">
                    <fieldset class="space-y-2">
                        <legend class="sr-only">Existing messages</legend>
                        @forelse($previousMessages as $message)
                            <label class="flex items-start gap-3 rounded-xl border border-slate-200 p-3 {{ $message['available'] ? 'cursor-pointer' : 'opacity-60' }}">
                                <input type="radio" class="mt-1" name="previous_version" value="{{ $message['version'] }}" x-model="selected" @disabled(! $message['available']) @checked($message['available'] && $previousSelection === (string) $message['version'])>
                                <span class="min-w-0">
                                    <span class="block break-words font-semibold">{{ $message['name'] }}</span>
                                    <span class="block text-sm text-slate-600">{{ $message['channel'] === 'email' ? 'Email' : 'Text message' }} · {{ $message['purpose'] }}</span>
                                    <span class="block truncate text-xs text-slate-600">{{ $message['subject'] ?: \Illuminate\Support\Str::limit($message['body'], 72) }}</span>
                                    <span class="block text-xs text-slate-500">Updated {{ $message['updated'] }}</span>
                                    @unless($message['available'])<span class="block text-xs">Not yet supported in this editor</span>@endunless
                                </span>
                            </label>
                        @empty
                            <p class="rounded-lg border border-slate-200 p-4 text-sm">No matching messages. Search again or go back and choose to create a new message.</p>
                        @endforelse
                    </fieldset>
                    <aside class="min-w-0 rounded-xl border border-slate-200 p-4" aria-label="Selected message preview">
                        <h3 class="mb-3 font-semibold">Message preview</h3>
                        <template x-for="message in messages.filter(item => String(item.version) === String(selected) && item.available)" :key="message.version">
                            <div class="space-y-3 text-sm">
                                <p class="break-words font-semibold" x-text="message.subject" x-show="message.subject"></p>
                                <p class="whitespace-pre-wrap break-words" x-text="message.body"></p>
                            </div>
                        </template>
                        <p class="text-sm text-slate-600" x-show="!messages.some(item => String(item.version) === String(selected) && item.available)">Select a message to see its content.</p>
                        <p class="mt-4 text-xs text-slate-500">Personalized information is shown as written until the message is rendered for a recipient.</p>
                    </aside>
                </div>
                {{ $previousMessages->links() }}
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
                    <div><dt class="font-semibold">Use</dt><dd>{{ $option->composerPurposeLabel ?? $option->label }} · {{ $option->channel === 'email' ? 'Email' : 'Text message' }}</dd></div>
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