<x-layouts.crm title="Billing" :heading="$invoice ? 'Edit draft' : 'New invoice'" module="billing">
    <div class="space-y-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <a href="{{ route('crm.billing.invoices.index') }}" class="text-sm font-semibold underline">All invoices</a>
            <a href="{{ route('crm.billing.invoices.settings.edit') }}" class="text-sm font-semibold underline">Billing settings</a>
        </div>
        @if($errors->any())
            <div role="alert" class="rounded-xl border border-red-300 bg-red-50 p-4 text-red-800">
                @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
            </div>
        @endif
        @if(!$contact)
            <x-ui.card>
                <div x-data="{
                    query: @js($search), results: [], loading: false, searched: false, failed: false, sequence: 0,
                    async lookup() {
                        const request = ++this.sequence;
                        const value = this.query.trim();
                        this.results = []; this.searched = false; this.failed = false; this.loading = false;
                        if (value.length < 2) return;
                        this.loading = true;
                        try {
                            const response = await fetch(@js(route('crm.contacts.lookup')) + '?q=' + encodeURIComponent(value), { headers: { Accept: 'application/json' } });
                            if (!response.ok) throw new Error('Lookup failed');
                            const data = await response.json();
                            if (request === this.sequence && value === this.query.trim()) { this.results = data.contacts || []; this.searched = true; }
                        } catch (error) { if (request === this.sequence) this.failed = true; }
                        finally { if (request === this.sequence) this.loading = false; }
                    },
                    choose(contact) { window.location.assign(@js(route('crm.billing.invoices.create')) + '?contact_id=' + encodeURIComponent(contact.id)); }
                }">
                    <form method="GET" action="{{ route('crm.billing.invoices.create') }}" class="flex flex-wrap items-end gap-3">
                        <label class="flex-1">Find customer<x-ui.form.input name="q" :value="$search" x-model="query" x-on:input.debounce.250ms="lookup()" class="mt-1 border-slate-300" required maxlength="200" placeholder="Name, email or phone" /></label>
                        <button class="rounded-xl bg-slate-900 px-4 py-2 text-white">Search</button>
                    </form>
                    <div x-cloak class="mt-2" aria-live="polite">
                        <p x-show="loading" class="text-sm text-slate-600">Searching…</p>
                        <p x-show="failed" class="text-sm text-red-700">Lookup unavailable. Use Search to retry.</p>
                        <p x-show="searched && results.length === 0" class="text-sm text-slate-600">No matching customers.</p>
                        <template x-for="result in results" :key="result.id">
                            <button type="button" class="block w-full rounded-lg border border-slate-300 p-3 text-left hover:bg-slate-50" @click="choose(result)" x-text="result.label"></button>
                        </template>
                    </div>
                <div class="mt-4 space-y-2" x-show="!searched && query.trim() === @js($search)">
                    @forelse($contacts as $result)
                        <a class="block rounded-lg border p-3 hover:bg-slate-50" href="{{ route('crm.billing.invoices.create', ['contact_id' => $result->id]) }}">{{ $result->name ?: trim($result->first_name.' '.$result->last_name) }} — {{ $result->email }}</a>
                    @empty
                        @if($search !== '')<p>No matching customers.</p>@endif
                    @endforelse
                </div>
                </div>
            </x-ui.card>
        @else
            @php
                $issuer = $invoice?->issuer ?? $settings->issuer;
                $recipient = $invoice?->recipient ?? ['name' => $contact->name ?: trim($contact->first_name.' '.$contact->last_name), 'email' => $contact->email];
                $savedServices = \App\Modules\Billing\Services\BillingServiceTemplate::authoringOptions($settings->services);
                $lines = $invoice ? array_map(fn ($line) => ['description' => $line['description'], 'amount' => $invoice::formatCents($line['amount_cents'])], $invoice->line_items) : [['description' => '', 'amount' => '']];
                $oldLines = old('line_items', $lines);
                $oldLines = is_array($oldLines) ? array_values(array_filter($oldLines, 'is_array')) : $lines;
                $oldLines = array_map(fn ($line) => ['description' => is_string($line['description'] ?? null) ? $line['description'] : '', 'amount' => is_string($line['amount'] ?? null) ? $line['amount'] : ''], array_slice($oldLines, 0, 50));
                $oldLines = $oldLines ?: $lines;
                $oldText = static function (string $key, $fallback = ''): string {
                    $value = old($key, $fallback);
                    return is_string($value) ? $value : '';
                };
            @endphp
            <form method="POST" action="{{ $invoice ? route('crm.billing.invoices.update', $invoice) : route('crm.billing.invoices.store') }}" class="space-y-5" @unless($invoice) x-data="{ arrangement: @js($oldText('arrangement', 'single')), recurrenceMode: @js($oldText('recurrence_mode', 'interval')) }" @endunless>
                @csrf
                @if($invoice) @method('PATCH') @endif
                <input type="hidden" name="contact_id" value="{{ $contact->id }}">
                @unless($invoice)
                    @include('crm.billing.schedules.fields')
                @endunless
                <div class="grid gap-4 lg:grid-cols-2">
                    @foreach(['issuer' => ['From', $issuer], 'recipient' => ['Bill to', $recipient]] as $key => [$label, $party])
                        <x-ui.card>
                            <h2 class="mb-4 text-lg font-semibold">{{ $label }}</h2>
                            <div class="space-y-3">
                                <label class="block">Name<x-ui.form.input class="mt-1 border-slate-300" name="{{ $key }}[name]" :value="$oldText($key.'.name', $party['name'] ?? '')" required maxlength="200" /></label>
                                <label class="block">Email<x-ui.form.input class="mt-1 border-slate-300" type="email" name="{{ $key }}[email]" :value="$oldText($key.'.email', $party['email'] ?? '')" maxlength="254" /></label>
                                <label class="block">Billing address<x-ui.form.textarea class="mt-1" name="{{ $key }}[address]" rows="3" maxlength="2000">{{ $oldText($key.'.address', $party['address'] ?? '') }}</x-ui.form.textarea></label>
                            </div>
                        </x-ui.card>
                    @endforeach
                </div>
                @include('crm.billing.invoices.line-items')
                <x-ui.card>
                    <div class="space-y-3">
                        <label class="block">Payment terms / instructions<x-ui.form.textarea class="mt-1" name="terms" rows="3" maxlength="4000">{{ $oldText('terms', $invoice ? $invoice->terms : $settings->terms) }}</x-ui.form.textarea></label>
                    </div>
                </x-ui.card>
                <button class="rounded-xl bg-slate-900 px-4 py-2 font-semibold text-white" @unless($invoice) x-text="arrangement === 'single' ? 'Save draft' : 'Preview schedule'" @endunless>Save draft</button>
            </form>
        @endif
    </div>
</x-layouts.crm>