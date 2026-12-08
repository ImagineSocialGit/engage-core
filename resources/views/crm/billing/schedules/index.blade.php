<x-layouts.crm title="Billing" heading="Billing schedules" module="billing">
    <div class="space-y-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <a class="font-semibold underline" href="{{ route('crm.billing.invoices.index') }}">All invoices</a>
            <a class="rounded-xl bg-slate-900 px-4 py-2 font-semibold text-white" href="{{ route('crm.billing.invoices.create') }}">New billing arrangement</a>
        </div>
        <x-ui.card>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="border-b text-slate-600"><tr><th class="p-3">Schedule</th><th class="p-3">Customer</th><th class="p-3">Type</th><th class="p-3">Status</th><th class="p-3">Next date</th><th class="p-3">Issued</th></tr></thead>
                    <tbody>
                        @forelse($schedules as $schedule)
                            <tr class="border-b">
                                <td class="p-3"><a class="font-semibold underline" href="{{ route('crm.billing.schedules.show', $schedule) }}">{{ $schedule->label }}</a></td>
                                <td class="p-3">{{ $schedule->invoice_snapshot['recipient']['name'] }}</td>
                                <td class="p-3">{{ ucfirst($schedule->kind) }}</td>
                                <td class="p-3">{{ ucfirst($schedule->status) }}</td>
                                <td class="p-3">{{ $schedule->next_on?->toDateString() ?? '—' }}</td>
                                <td class="p-3">{{ $schedule->generated_count }}@if($schedule->installment_count) / {{ $schedule->installment_count }}@endif</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="p-4 text-slate-600">No billing schedules yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $schedules->links() }}
        </x-ui.card>
    </div>
</x-layouts.crm>