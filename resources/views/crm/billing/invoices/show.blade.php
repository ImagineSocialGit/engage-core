<x-layouts.crm title="Billing" :heading="$invoice->number ?? 'Draft invoice'" module="billing">
    @include('crm.billing.invoices.document-styles')
    <div class="space-y-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <a href="{{ route('crm.billing.invoices.index') }}" class="text-sm font-semibold underline">All invoices</a>
            <div class="flex flex-wrap items-center gap-3">
                <span class="rounded-lg bg-slate-100 px-3 py-2 font-semibold">{{ ucfirst($invoice->status()) }}</span>
                @if($invoice->isDraft())
                    <a href="{{ route('crm.billing.invoices.edit', $invoice) }}" class="rounded-lg border px-3 py-2">Edit draft</a>
                    <form method="POST" action="{{ route('crm.billing.invoices.issue', $invoice) }}" onsubmit="return confirm('Issue this invoice? The invoice details will become permanent.')">
                        @csrf
                        <button class="rounded-lg bg-slate-900 px-3 py-2 font-semibold text-white">Issue invoice</button>
                    </form>
                @else
                    <a href="{{ route('crm.billing.invoices.print', $invoice) }}" class="rounded-lg border border-slate-300 px-3 py-2 font-semibold">Print</a>
                    <a href="{{ route('crm.billing.invoices.pdf', $invoice) }}" class="rounded-lg bg-slate-900 px-3 py-2 font-semibold text-white">Download PDF</a>
                @endif
            </div>
        </div>
        @if($errors->any())
            <div role="alert" class="rounded-xl border border-red-300 bg-red-50 p-4 text-red-800">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>
        @endif
        <x-ui.card>
            @include('crm.billing.invoices.document', ['invoice' => $invoice])
        </x-ui.card>
        @unless($invoice->isDraft())
            <x-ui.card>
                <p>Paid: USD {{ $invoice::formatCents($invoice->paymentRequest->paid_cents) }}</p>
                <p class="font-semibold">Outstanding: USD {{ $invoice::formatCents($invoice->outstandingCents()) }}</p>
            </x-ui.card>
        @endunless
    </div>
</x-layouts.crm>