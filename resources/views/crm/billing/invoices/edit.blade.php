<x-layouts.crm title="Billing" :heading="$invoice ? 'Edit draft' : 'New invoice'" module="billing">
    <div class="space-y-5">
        <a href="{{ route('crm.billing.invoices.index') }}" class="text-sm font-semibold underline">All invoices</a>
        @if($errors->any())
            <div role="alert" class="rounded-xl border border-red-300 bg-red-50 p-4 text-red-800">
                @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
            </div>
        @endif
        @if(!$contact)
            <x-ui.card>
                <form method="GET" action="{{ route('crm.billing.invoices.create') }}" class="flex flex-wrap items-end gap-3">
                    <label class="flex-1">Find customer<input name="q" value="{{ $search }}" class="mt-1 block w-full rounded-lg border-slate-300" required maxlength="200"></label>
                    <button class="rounded-xl bg-slate-900 px-4 py-2 text-white">Search</button>
                </form>
                <div class="mt-4 space-y-2">
                    @forelse($contacts as $result)
                        <a class="block rounded-lg border p-3 hover:bg-slate-50" href="{{ route('crm.billing.invoices.create', ['contact_id' => $result->id]) }}">{{ $result->name ?: trim($result->first_name.' '.$result->last_name) }} — {{ $result->email }}</a>
                    @empty
                        @if($search !== '')<p>No matching customers.</p>@endif
                    @endforelse
                </div>
            </x-ui.card>
        @else
            @php
                $issuer = $invoice?->issuer ?? config('billing.invoice_issuer', []);
                $recipient = $invoice?->recipient ?? ['name' => $contact->name ?: trim($contact->first_name.' '.$contact->last_name), 'email' => $contact->email];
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
            <form method="POST" action="{{ $invoice ? route('crm.billing.invoices.update', $invoice) : route('crm.billing.invoices.store') }}" class="space-y-5">
                @csrf
                @if($invoice) @method('PATCH') @endif
                <input type="hidden" name="contact_id" value="{{ $contact->id }}">
                <div class="grid gap-4 lg:grid-cols-2">
                    @foreach(['issuer' => ['From', $issuer], 'recipient' => ['Bill to', $recipient]] as $key => [$label, $party])
                        <x-ui.card>
                            <h2 class="mb-4 text-lg font-semibold">{{ $label }}</h2>
                            <div class="space-y-3">
                                <label class="block">Name<input class="mt-1 block w-full rounded-lg border-slate-300" name="{{ $key }}[name]" value="{{ $oldText($key.'.name', $party['name'] ?? '') }}" required maxlength="200"></label>
                                <label class="block">Email<input class="mt-1 block w-full rounded-lg border-slate-300" type="email" name="{{ $key }}[email]" value="{{ $oldText($key.'.email', $party['email'] ?? '') }}" maxlength="254"></label>
                                <label class="block">Billing address<textarea class="mt-1 block w-full rounded-lg border-slate-300" name="{{ $key }}[address]" rows="4" maxlength="2000">{{ $oldText($key.'.address', $party['address'] ?? '') }}</textarea></label>
                            </div>
                        </x-ui.card>
                    @endforeach
                </div>
                <x-ui.card>
                    <div x-data="{ lines: @js($oldLines) }" class="space-y-3">
                        <h2 class="text-lg font-semibold">Services (USD)</h2>
                        <template x-for="(line, index) in lines" :key="index">
                            <div class="grid gap-2 sm:grid-cols-[1fr_10rem_auto] sm:items-end">
                                <label>Description<input class="mt-1 block w-full rounded-lg border-slate-300" :name="`line_items[${index}][description]`" x-model="line.description" maxlength="500" required></label>
                                <label>Amount<input class="mt-1 block w-full rounded-lg border-slate-300" :name="`line_items[${index}][amount]`" x-model="line.amount" inputmode="decimal" pattern="[0-9]{1,7}(\.[0-9]{1,2})?" required></label>
                                <button type="button" class="rounded-lg border px-3 py-2 text-red-700 disabled:opacity-40" :disabled="lines.length === 1" @click="lines.splice(index, 1)">Remove</button>
                            </div>
                        </template>
                        <button type="button" :disabled="lines.length >= 50" @click="lines.push({description: '', amount: ''})" class="rounded-lg border px-3 py-2 disabled:opacity-40">Add service</button>
                    </div>
                </x-ui.card>
                <x-ui.card>
                    <div class="space-y-3">
                        <label class="block">Due date<input class="mt-1 block rounded-lg border-slate-300" type="date" name="due_date" value="{{ $oldText('due_date', $invoice?->due_date?->toDateString() ?? now(config('client.timezone', 'UTC'))->addDays(30)->toDateString()) }}" required></label>
                        <label class="block">Payment terms / instructions<textarea class="mt-1 block w-full rounded-lg border-slate-300" name="terms" rows="4" maxlength="4000">{{ $oldText('terms', $invoice?->terms ?? config('billing.invoice_terms')) }}</textarea></label>
                    </div>
                </x-ui.card>
                <button class="rounded-xl bg-slate-900 px-4 py-2 font-semibold text-white">Save draft</button>
            </form>
        @endif
    </div>
</x-layouts.crm>