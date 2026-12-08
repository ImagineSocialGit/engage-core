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
                $savedServices = array_map(fn ($line) => ['description' => $line['description'], 'amount' => \App\Modules\Billing\Models\BillingInvoice::formatCents($line['amount_cents'])], $settings->services);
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
                <x-ui.card>
                    <div x-data="{
                        lines: @js($oldLines), saved: @js($savedServices), selection: '', nextId: 0,
                        init() { this.lines = this.lines.map(line => ({ ...line, id: this.nextId++ })); },
                        add(line = {description: '', amount: ''}) { if (this.lines.length < 50) this.lines.push({ ...line, id: this.nextId++ }); },
                        addSaved() {
                            if (this.selection === '' || !this.saved[this.selection]) return;
                            const line = this.saved[this.selection];
                            if (this.lines.length === 1 && !this.lines[0].description && !this.lines[0].amount) Object.assign(this.lines[0], line);
                            else this.add(line);
                            this.selection = '';
                        },
                        cents(value) { if (!/^[0-9]{1,7}(\.[0-9]{1,2})?$/.test(value)) return 0; const [whole, fraction = ''] = value.split('.'); return Number(whole) * 100 + Number(fraction.padEnd(2, '0')); },
                        total() { return (this.lines.reduce((sum, line) => sum + this.cents(line.amount), 0) / 100).toLocaleString('en-US', { style: 'currency', currency: 'USD' }); }
                    }" class="space-y-3">
                        <h2 class="text-lg font-semibold">Services (USD)</h2>
                        @unless($invoice)
                            <p x-show="arrangement === 'installments'" class="text-sm text-slate-600">Enter the entire agreed amount. It will be divided across the scheduled invoices.</p>
                            <p x-show="arrangement === 'recurring'" class="text-sm text-slate-600">Enter the amount to invoice on each scheduled date.</p>
                        @endunless
                        @if(count($savedServices))
                            <div class="flex flex-wrap items-end gap-3">
                                <label class="flex-1">Saved service<select x-model="selection" class="mt-1 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2"><option value="">Choose a saved service</option><template x-for="(item, index) in saved" :key="index"><option :value="index" x-text="item.description + ' — $' + item.amount"></option></template></select></label>
                                <button type="button" @click="addSaved()" :disabled="selection === '' || lines.length >= 50" class="rounded-lg border border-slate-300 px-3 py-2 disabled:opacity-40">Add saved service</button>
                            </div>
                        @endif
                        <template x-for="(line, index) in lines" :key="line.id">
                            <div class="grid gap-2 sm:grid-cols-[1fr_10rem_auto] sm:items-end">
                                <label>Description<input class="mt-1 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2" :name="`line_items[${index}][description]`" x-model="line.description" maxlength="500" required></label>
                                <label>Amount<input class="mt-1 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2" :name="`line_items[${index}][amount]`" x-model="line.amount" inputmode="decimal" pattern="[0-9]{1,7}(\.[0-9]{1,2})?" required></label>
                                <button type="button" class="rounded-lg border px-3 py-2 text-red-700 disabled:opacity-40" :disabled="lines.length === 1" @click="lines.splice(index, 1)">Remove</button>
                            </div>
                        </template>
                        <button type="button" :disabled="lines.length >= 50" @click="add()" class="rounded-lg border px-3 py-2 disabled:opacity-40">Add service</button>
                        <div class="flex justify-end gap-3 border-t border-slate-200 pt-3 text-lg font-semibold"><span>Invoice total</span><output x-text="total()" aria-live="polite"></output></div>
                    </div>
                </x-ui.card>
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