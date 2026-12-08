<x-ui.card>
    <div class="space-y-4">
        <h2 class="text-lg font-semibold">Manual payment methods</h2>
        <p class="text-sm text-slate-600">Choose which methods can be used to record funds already received. These settings never enable a payment processor or change existing receipts. Lower order values appear first.</p>
        @foreach($paymentMethods as $method)
            <form method="POST" action="{{ route('crm.billing.invoices.settings.methods.update', $method->getKey()) }}" class="grid gap-3 border-t border-slate-200 pt-4 sm:grid-cols-[minmax(0,1fr)_6rem_auto_auto_auto] sm:items-end">
                @csrf @method('PATCH')
                <label class="block">Name<x-ui.form.input name="label" class="mt-1 border-slate-300" :value="$method->label" maxlength="120" required /></label>
                <label class="block">Order<x-ui.form.input name="sort_order" type="number" class="mt-1 border-slate-300" :value="$method->sort_order" min="0" max="65535" required /></label>
                <label class="flex items-center gap-2 pb-2"><input type="hidden" name="active" value="0"><input type="checkbox" name="active" value="1" @checked($method->active)>Active</label>
                <label class="flex items-center gap-2 pb-2"><input type="hidden" name="reference_required" value="0"><input type="checkbox" name="reference_required" value="1" @checked($method->reference_required)>Require reference</label>
                <button class="rounded-lg border border-slate-300 px-3 py-2 font-semibold">Save</button>
            </form>
        @endforeach
        <form method="POST" action="{{ route('crm.billing.invoices.settings.methods.store') }}" class="grid gap-3 border-t border-slate-200 pt-4 sm:grid-cols-[minmax(0,1fr)_6rem_auto_auto_auto] sm:items-end">
            @csrf
            <label class="block">New method<x-ui.form.input name="label" class="mt-1 border-slate-300" maxlength="120" required /></label>
            <label class="block">Order<x-ui.form.input name="sort_order" type="number" class="mt-1 border-slate-300" value="100" min="0" max="65535" required /></label>
            <label class="flex items-center gap-2 pb-2"><input type="hidden" name="active" value="0"><input type="checkbox" name="active" value="1" checked>Active</label>
            <label class="flex items-center gap-2 pb-2"><input type="hidden" name="reference_required" value="0"><input type="checkbox" name="reference_required" value="1">Require reference</label>
            <button class="rounded-lg bg-slate-900 px-3 py-2 font-semibold text-white">Add method</button>
        </form>
    </div>
</x-ui.card>