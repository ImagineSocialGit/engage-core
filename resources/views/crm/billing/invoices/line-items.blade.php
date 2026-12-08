<x-ui.card>
    <div x-data="billingLineItemEditor(@js($oldLines), @js($savedServices))" class="space-y-4">
        <h2 class="text-lg font-semibold">Services (USD)</h2>
        @unless($invoice)
            <p x-show="arrangement === 'installments'" class="text-sm text-slate-600">Enter the entire agreed amount. It will be divided across the scheduled invoices.</p>
            <p x-show="arrangement === 'recurring'" class="text-sm text-slate-600">Enter the amount to invoice on each scheduled date.</p>
        @endunless
        @if(count($savedServices))
            <div class="space-y-3 rounded-xl border border-slate-200 bg-slate-50 p-3">
                <label class="block">Saved service
                    <select :value="selection" @change="choose($event.target.value)" class="mt-1 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2">
                        <option value="">Choose a saved service</option>
                        <template x-for="(item, index) in saved" :key="index"><option :value="String(index)" x-text="(item.name || item.description) + ' — $' + item.amount"></option></template>
                    </select>
                </label>
                <template x-if="selected">
                    <div class="space-y-3">
                        <p class="text-sm text-slate-600" x-text="selected.description"></p>
                        <template x-if="selected.variables.length === 1">
                            <label class="block">
                                <span x-text="variableLabel(selected.variables[0])"></span>
                                <textarea x-model="values[0]" rows="3" maxlength="26000" class="mt-1 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2"></textarea>
                                <span class="text-sm text-slate-600">Enter one value per line to add multiple separately itemized services.</span>
                            </label>
                        </template>
                        <template x-if="selected.variables.length > 1">
                            <div class="grid gap-3 sm:grid-cols-2">
                                <template x-for="(variable, index) in selected.variables" :key="variable">
                                    <label><span x-text="variableLabel(variable)"></span><input type="text" x-model="values[index]" maxlength="500" class="mt-1 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2"></label>
                                </template>
                            </div>
                        </template>
                        <button type="button" @click="addSaved()" :disabled="remaining === 0" class="rounded-lg border border-slate-300 bg-white px-3 py-2 disabled:opacity-40">Add saved service</button>
                    </div>
                </template>
            </div>
        @endif
        <p x-show="error" x-text="error" x-cloak role="alert" class="rounded-lg bg-red-50 p-3 text-sm text-red-800"></p>
        <template x-for="(line, index) in lines" :key="line.id">
            <div class="space-y-2 rounded-xl border border-slate-200 p-3">
                <div class="grid gap-2 sm:grid-cols-[1fr_10rem] sm:items-end">
                    <label>Description<input class="mt-1 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2" :name="`line_items[${index}][description]`" x-model="line.description" maxlength="500" required></label>
                    <label>Amount<input class="mt-1 block w-full rounded-xl border border-slate-300 bg-white px-3 py-2" :name="`line_items[${index}][amount]`" x-model="line.amount" inputmode="decimal" pattern="[0-9]{1,7}(\.[0-9]{1,2})?" required></label>
                </div>
                <div class="flex flex-wrap items-center justify-end gap-2">
                    <label class="flex items-center gap-2 text-sm text-slate-600">Additional copies<input type="text" x-model="line.copies" inputmode="numeric" maxlength="2" :disabled="lines.length >= 50" class="w-16 rounded-lg border border-slate-300 px-2 py-1.5"></label>
                    <button type="button" @click="duplicate(index)" :disabled="lines.length >= 50" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm disabled:opacity-40">Duplicate</button>
                    <button type="button" @click="remove(index)" :disabled="lines.length === 1" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm text-red-700 disabled:opacity-40">Remove</button>
                </div>
            </div>
        </template>
        <div class="flex flex-wrap items-center justify-between gap-2">
            <button type="button" :disabled="lines.length >= 50" @click="addBlank()" class="rounded-lg border border-slate-300 px-3 py-2 disabled:opacity-40">Add service</button>
            <span class="text-sm text-slate-600" x-text="lines.length + ' / 50 lines'"></span>
        </div>
        <div class="flex justify-end gap-3 border-t border-slate-200 pt-3 text-lg font-semibold"><span>Invoice total</span><output x-text="total()" aria-live="polite"></output></div>
    </div>
</x-ui.card>