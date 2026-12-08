<x-layouts.crm title="Billing" heading="Billing settings" module="billing">
    <div class="space-y-5">
        <a href="{{ route('crm.billing.invoices.index') }}" class="text-sm font-semibold underline">All invoices</a>
        @if(session('status'))<p role="status" class="rounded-lg bg-green-50 p-3 text-green-800">{{ session('status') }}</p>@endif
        @if($errors->any())<div role="alert" class="rounded-lg bg-red-50 p-4 text-red-800">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        @php
            $oldText = static function (string $key, $fallback = ''): string {
                $value = old($key, $fallback);
                return is_string($value) || is_int($value) ? (string) $value : '';
            };
            $services = \App\Modules\Billing\Services\BillingServiceTemplate::authoringOptions($settings->services);
            $oldServices = old('services', old('services_present') ? [] : $services);
            $oldServices = is_array($oldServices) ? array_values(array_filter($oldServices, 'is_array')) : $services;
            $oldServices = array_map(fn ($line) => [
                'name' => is_string($line['name'] ?? null) ? $line['name'] : '',
                'description' => is_string($line['description'] ?? null) ? $line['description'] : '',
                'amount' => is_string($line['amount'] ?? null) ? $line['amount'] : '',
                'parameterized' => in_array($line['parameterized'] ?? null, ['1', 1, true], true) ? '1' : '0',
            ], array_slice($oldServices, 0, 100));
        @endphp
        <form method="POST" action="{{ route('crm.billing.invoices.settings.update') }}" enctype="multipart/form-data" class="space-y-5">
            @csrf @method('PUT')
            <x-ui.card>
                <h2 class="mb-2 text-lg font-semibold">Business identity</h2>
                <p class="mb-4 text-sm text-slate-600">These defaults are copied into new drafts. Existing invoices are unchanged.</p>
                <div class="grid gap-4 sm:grid-cols-2">
                    <label class="block">Business name<x-ui.form.input name="issuer[name]" class="mt-1 border-slate-300" :value="$oldText('issuer.name', $settings->issuer['name'] ?? '')" required maxlength="200" /></label>
                    <label class="block">Billing email<x-ui.form.input name="issuer[email]" type="email" class="mt-1 border-slate-300" :value="$oldText('issuer.email', $settings->issuer['email'] ?? '')" maxlength="254" /></label>
                    <label class="block sm:col-span-2">Billing address<x-ui.form.textarea name="issuer[address]" class="mt-1" rows="3" maxlength="2000">{{ $oldText('issuer.address', $settings->issuer['address'] ?? '') }}</x-ui.form.textarea></label>
                    <label class="block sm:col-span-2">Default payment terms<x-ui.form.textarea name="terms" class="mt-1" rows="3" maxlength="4000">{{ $oldText('terms', $settings->terms) }}</x-ui.form.textarea></label>
                </div>
            </x-ui.card>
            <x-ui.card>
                <h2 class="mb-4 text-lg font-semibold">Invoice branding</h2>
                <div class="space-y-4">
                    <label class="block">Accent color<input type="color" name="color" class="mt-1 block h-10 w-20 rounded border border-slate-300 bg-white p-1" value="{{ $oldText('color', $settings->branding['color']) }}" required></label>
                    @if(!empty($settings->branding['logo']))
                        <img src="{{ $settings->branding['logo'] }}" alt="Current invoice logo" class="max-h-20 max-w-48 object-contain">
                        <label class="flex items-center gap-2"><input type="checkbox" name="remove_logo" value="1">Remove logo</label>
                    @endif
                    <label class="block">Upload logo<input type="file" name="logo" accept="image/png,image/jpeg" class="mt-1 block w-full rounded-xl border border-slate-300 p-3"></label>
                    <p class="text-sm text-slate-600">PNG or JPEG, up to 256 KB and 1200 × 600 pixels. Use a small transparent PNG where possible.</p>
                </div>
            </x-ui.card>
            <x-ui.card>
                <div x-data="{ services: @js($oldServices), nextId: 0, init() { this.services = this.services.map(line => ({ ...line, id: this.nextId++ })); }, add() { if (this.services.length < 100) this.services.push({ id: this.nextId++, name: '', description: '', amount: '', parameterized: '0' }); } }" class="space-y-4">
                    <h2 class="text-lg font-semibold">Saved services (USD)</h2>
                    <p class="text-sm text-slate-600">Save fixed-fee services or use variables for details that differ between line items. Changes never alter existing invoices or schedules.</p>
                    <input type="hidden" name="services_present" value="1">
                    <template x-for="(line, index) in services" :key="line.id">
                        <div class="space-y-3 rounded-xl border border-slate-200 p-3">
                            <div class="grid gap-3 sm:grid-cols-2">
                                <label>Service name (optional)<input class="mt-1 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2" :name="`services[${index}][name]`" x-model="line.name" maxlength="120" placeholder="Website hosting"></label>
                                <label>Service type<select class="mt-1 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2" :name="`services[${index}][parameterized]`" x-model="line.parameterized"><option value="0">Fixed description</option><option value="1">Description with variables</option></select></label>
                            </div>
                            <div class="grid gap-3 sm:grid-cols-[1fr_10rem_auto] sm:items-end">
                                <label>Description<input class="mt-1 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2" :name="`services[${index}][description]`" x-model="line.description" maxlength="500" required></label>
                                <label>Amount<input class="mt-1 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2" :name="`services[${index}][amount]`" x-model="line.amount" inputmode="decimal" pattern="[0-9]{1,7}(\.[0-9]{1,2})?" required></label>
                                <button type="button" class="rounded-lg border border-slate-300 px-3 py-2 text-red-700" @click="services.splice(index, 1)">Remove</button>
                            </div>
                            <p x-show="line.parameterized === '1'" class="text-sm text-slate-600">Example: <code>@{{domain}} — Site hosting and updates</code>. Use lowercase variable names (letters, digits, underscores; starting with a letter). Up to eight distinct variables; a single variable accepts multiple values when adding the service.</p>
                        </div>
                    </template>
                    <button type="button" :disabled="services.length >= 100" @click="add()" class="rounded-lg border border-slate-300 px-3 py-2 disabled:opacity-40">Add saved service</button>
                </div>
            </x-ui.card>
            <button class="rounded-xl bg-slate-900 px-4 py-2 font-semibold text-white">Save settings</button>
        </form>
        @include('crm.billing.invoices.payment-methods')
    </div>
</x-layouts.crm>