<x-layouts.crm title="Billing" :heading="$schedule->label" module="billing">
    @php
        $snapshot = $schedule->invoice_snapshot;
        $isInstallment = $schedule->kind === \App\Modules\Billing\Models\BillingInvoiceSchedule::KIND_INSTALLMENTS;
        $money = static fn (int $cents) => '$'.\App\Modules\Billing\Models\BillingInvoice::formatCents($cents);
    @endphp
    <div class="space-y-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <a href="{{ route('crm.billing.schedules.index') }}" class="font-semibold underline">Billing schedules</a>
            <div class="flex flex-wrap items-center gap-3">
                <span class="rounded-lg bg-slate-100 px-3 py-2 font-semibold">{{ ucfirst($schedule->status) }}</span>
                @unless($schedule->isTerminal())
                    @if($customerAvailable)
                        <a href="{{ route('crm.billing.schedules.edit', $schedule) }}" class="rounded-lg border px-3 py-2 font-semibold">Edit arrangement</a>
                    @endif
                    @if($schedule->status === 'active')
                        <form method="POST" action="{{ route('crm.billing.schedules.update', $schedule) }}">@csrf @method('PATCH')<button name="status" value="paused" class="rounded-lg border px-3 py-2">Pause</button></form>
                    @elseif($customerAvailable)
                        <form method="POST" action="{{ route('crm.billing.schedules.update', $schedule) }}" onsubmit="return confirm('Activate this schedule? Any missed scheduled dates will be issued automatically.')">@csrf @method('PATCH')<button name="status" value="active" class="rounded-lg bg-slate-900 px-3 py-2 font-semibold text-white">{{ $schedule->generated_count ? 'Resume' : 'Activate' }}</button></form>
                    @endif
                    <form method="POST" action="{{ route('crm.billing.schedules.update', $schedule) }}" onsubmit="return confirm('Cancel this schedule permanently? Existing invoices will remain unchanged.')">@csrf @method('PATCH')<button name="status" value="canceled" class="rounded-lg border border-red-300 px-3 py-2 text-red-700">Cancel schedule</button></form>
                @endunless
            </div>
        </div>
        @if($errors->any())
            <div role="alert" class="rounded-xl border border-red-300 bg-red-50 p-4 text-red-800">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>
        @endif
        @unless($customerAvailable)
            <p role="alert" class="rounded-lg border border-amber-300 p-3">The original customer is no longer available. This schedule cannot generate more invoices.</p>
        @endunless
        <x-ui.card>
            <div class="space-y-4">
                <h2 class="text-lg font-semibold">Arrangement</h2>
                <dl class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <div><dt class="text-sm text-slate-600">Customer</dt><dd class="font-semibold">{{ $snapshot['recipient']['name'] }}</dd></div>
                    <div><dt class="text-sm text-slate-600">Type</dt><dd class="font-semibold">{{ $isInstallment ? 'Installments' : 'Recurring' }}</dd></div>
                    <div><dt class="text-sm text-slate-600">{{ $isInstallment ? 'Agreed total' : 'Per invoice' }}</dt><dd class="font-semibold">{{ $money($snapshot['total_cents']) }}</dd></div>
                    <div><dt class="text-sm text-slate-600">Next scheduled date</dt><dd class="font-semibold">{{ $schedule->next_on?->toDateString() ?? '—' }}</dd></div>
                    <div><dt class="text-sm text-slate-600">Start</dt><dd>{{ $schedule->starts_on->toDateString() }}</dd></div>
                    <div><dt class="text-sm text-slate-600">End</dt><dd>{{ $schedule->ends_on?->toDateString() ?? ($isInstallment ? 'After final installment' : 'Until canceled') }}</dd></div>
                    <div><dt class="text-sm text-slate-600">Timezone</dt><dd>{{ $schedule->timezone }}</dd></div>
                    <div><dt class="text-sm text-slate-600">Frequency</dt><dd>{{ $schedule->recurrence['mode'] === 'annual_dates' ? implode(', ', $schedule->recurrence['dates']) : 'Every '.$schedule->recurrence['interval'].' '.$schedule->recurrence['unit'] }}</dd></div>
                </dl>
                <div class="border-t pt-3">
                    @foreach($snapshot['line_items'] as $line)
                        <div class="flex justify-between gap-3 py-1"><span>{{ $line['description'] }}</span><span>{{ $money($line['amount_cents']) }}</span></div>
                    @endforeach
                </div>
            </div>
        </x-ui.card>
        <x-ui.card>
            <h2 class="mb-3 text-lg font-semibold">Financial summary</h2>
            <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <div><dt class="text-sm text-slate-600">Invoiced</dt><dd class="text-xl font-semibold">{{ $money($issuedCents) }}</dd></div>
                <div><dt class="text-sm text-slate-600">Paid</dt><dd class="text-xl font-semibold">{{ $money($paidCents) }}</dd></div>
                <div><dt class="text-sm text-slate-600">Outstanding invoices</dt><dd class="text-xl font-semibold">{{ $money(max(0, $issuedCents - $paidCents)) }}</dd></div>
                @if($isInstallment && $schedule->status !== 'canceled')
                    <div><dt class="text-sm text-slate-600">Not yet invoiced</dt><dd class="text-xl font-semibold">{{ $money(max(0, $snapshot['total_cents'] - $issuedCents)) }}</dd></div>
                @endif
            </dl>
        </x-ui.card>
        <x-ui.card>
            <h2 class="mb-2 text-lg font-semibold">Upcoming invoices</h2>
            @if($schedule->status === 'paused')<p class="mb-3 text-sm text-slate-600">Generation is paused. Activating will issue any missed dates as well as future occurrences.</p>@endif
            @if(count($preview))
                <p class="mb-3 text-sm text-slate-600">Next {{ count($preview) }} scheduled occurrences. Issuance does not send an invoice or move funds.</p>
                <table class="w-full text-left text-sm">
                    <thead class="border-b"><tr><th class="p-2">Occurrence</th><th class="p-2">Scheduled date</th><th class="p-2 text-right">Amount</th></tr></thead>
                    <tbody>@foreach($preview as $row)<tr class="border-b"><td class="p-2">{{ $row['sequence'] }}</td><td class="p-2">{{ $row['date'] }}</td><td class="p-2 text-right">{{ $money($row['total_cents']) }}</td></tr>@endforeach</tbody>
                </table>
            @else
                <p class="text-sm text-slate-600">No remaining scheduled occurrences.</p>
            @endif
        </x-ui.card>
        <x-ui.card>
            <h2 class="mb-3 text-lg font-semibold">Issued invoices ({{ $schedule->generated_count }})</h2>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="border-b"><tr><th class="p-2">Invoice</th><th class="p-2">Scheduled</th><th class="p-2">Issued</th><th class="p-2">Status</th><th class="p-2 text-right">Total</th><th class="p-2 text-right">Outstanding</th></tr></thead>
                    <tbody>
                        @forelse($invoices as $invoice)
                            <tr class="border-b"><td class="p-2"><a class="font-semibold underline" href="{{ route('crm.billing.invoices.show', $invoice) }}">{{ $invoice->number }}</a></td><td class="p-2">{{ $invoice->scheduled_on->toDateString() }}</td><td class="p-2">{{ $invoice->issue_date->toDateString() }}</td><td class="p-2">{{ $invoice->statusLabel() }}</td><td class="p-2 text-right">{{ $money($invoice->total_cents) }}</td><td class="p-2 text-right">{{ $money($invoice->outstandingCents() ?? 0) }}</td></tr>
                        @empty
                            <tr><td colspan="6" class="p-3 text-slate-600">No invoices generated.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $invoices->links() }}
        </x-ui.card>
    </div>
</x-layouts.crm>