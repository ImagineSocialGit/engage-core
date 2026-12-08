<article class="invoice-document">
    <header class="invoice-header" style="border-color: {{ $invoice->brandColor() }}">
        @if($logo = $invoice->brandLogo())
            <img src="{{ $logo }}" alt="" class="invoice-logo">
        @endif
        <h1>Invoice {{ $invoice->number ?? '(draft)' }}</h1>
        @if($invoice->schedule_sequence && $invoice->schedule?->kind === \App\Modules\Billing\Models\BillingInvoiceSchedule::KIND_INSTALLMENTS)
            <p>Installment {{ $invoice->schedule_sequence }} of {{ $invoice->schedule->installment_count }}</p>
        @endif
        @if($invoice->issue_date)<p>Issued: {{ $invoice->issue_date->toDateString() }}</p>@endif
        @if(!$invoice->isDraft() && $invoice->due_date)<p>Due: {{ $invoice->due_date->toDateString() }}</p>@endif
    </header>
    <table class="invoice-parties"><tbody><tr>
        @foreach(['From' => $invoice->issuer, 'Bill to' => $invoice->recipient] as $label => $party)
            <td>
                <h2>{{ $label }}</h2>
                <p><strong>{{ $party['name'] }}</strong></p>
                @if(!empty($party['email']))<p>{{ $party['email'] }}</p>@endif
                @if(!empty($party['address']))<p class="invoice-multiline">{{ $party['address'] }}</p>@endif
            </td>
        @endforeach
    </tr></tbody></table>
    <table class="invoice-lines">
        <thead><tr><th scope="col">Description</th><th scope="col" class="invoice-amount">Amount ({{ $invoice->currency }})</th></tr></thead>
        <tbody>
            @foreach($invoice->line_items as $line)
                <tr><td>{{ $line['description'] }}</td><td class="invoice-amount">{{ $invoice::formatCents($line['amount_cents']) }}</td></tr>
            @endforeach
        </tbody>
        <tfoot><tr><th scope="row">Total</th><td class="invoice-amount"><strong>{{ $invoice::formatCents($invoice->total_cents) }}</strong></td></tr></tfoot>
    </table>
    @if($invoice->terms)
        <section class="invoice-terms"><h2>Payment terms / instructions</h2><p class="invoice-multiline">{{ $invoice->terms }}</p></section>
    @endif
</article>