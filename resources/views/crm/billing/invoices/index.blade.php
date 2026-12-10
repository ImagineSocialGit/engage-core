<x-layouts.crm title="Billing" heading="Invoices" module="billing">
    <div class="space-y-5">
        <div class="flex flex-wrap justify-end gap-3">
            <x-messaging.context-launch context="billing" />
            <a href="{{ route('crm.billing.schedules.index') }}" class="rounded-xl border border-slate-300 bg-white px-4 py-2 font-semibold">Billing schedules</a>
            <a href="{{ route('crm.billing.invoices.settings.edit') }}" class="rounded-xl border border-slate-300 bg-white px-4 py-2 font-semibold">Billing settings</a>
            <a href="{{ route('crm.billing.invoices.create') }}" class="rounded-xl bg-slate-900 px-4 py-2 font-semibold text-white">New invoice</a>
        </div>
        <nav aria-label="Invoice filters" class="flex flex-wrap gap-2">
            @foreach(\App\Modules\Billing\Models\BillingInvoice::filters() as $key => $label)
                <a href="{{ route('crm.billing.invoices.index', ['status' => $key]) }}"
                    @if($filter === $key) aria-current="page" @endif
                    @class(['rounded-lg border px-3 py-2 text-sm font-semibold', 'bg-slate-900 text-white border-slate-900' => $filter === $key, 'bg-white border-slate-300' => $filter !== $key])>{{ $label }}</a>
            @endforeach
        </nav>
        <x-ui.card>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="border-b text-slate-600"><tr><th class="p-3">Invoice</th><th class="p-3">Customer</th><th class="p-3">Issued</th><th class="p-3">Status</th><th class="p-3 text-right">Total (USD)</th><th class="p-3 text-right">Outstanding (USD)</th></tr></thead>
                    <tbody>
                        @forelse($invoices as $invoice)
                            <tr class="border-b">
                                <td class="p-3"><a class="font-semibold underline" href="{{ route('crm.billing.invoices.show', $invoice) }}">{{ $invoice->number ?? 'Draft #'.$invoice->id }}</a></td>
                                <td class="p-3">{{ $invoice->recipient['name'] }}</td>
                                <td class="p-3">{{ $invoice->issue_date?->toDateString() ?? '—' }}</td>
                                <td class="p-3">{{ $invoice->statusLabel() }}</td>
                                <td class="p-3 text-right">{{ $invoice::formatCents($invoice->total_cents) }}</td>
                                <td class="p-3 text-right">{{ $invoice->isDraft() ? '—' : $invoice::formatCents($invoice->outstandingCents()) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="p-4 text-slate-600">No invoices match this filter.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="mt-4">{{ $invoices->links() }}</div>
        </x-ui.card>
    </div>
</x-layouts.crm>