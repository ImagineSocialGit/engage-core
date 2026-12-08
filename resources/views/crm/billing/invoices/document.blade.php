@php($design = \App\Modules\Billing\Services\BillingInvoiceDesign::options($invoice->branding))
<article class="invoice-document invoice-font-{{ $design['font'] }} invoice-density-{{ $design['density'] }} invoice-lines-{{ $design['line_style'] }}">
    @if($sample ?? false)<p class="invoice-sample">SAMPLE — NOT A PAYMENT REQUEST</p>@endif
    <header class="invoice-header invoice-header-{{ $design['layout'] }}" style="border-color: {{ $invoice->brandColor() }}">
        @if($design['layout'] === 'split')<table class="invoice-header-table"><tbody><tr><td>@endif
        @if($logo = $invoice->brandLogo())
            <img src="{{ $logo }}" alt="" class="invoice-logo">
        @endif
        @if($design['layout'] === 'split')</td><td class="invoice-header-details">@endif
        <h1>Invoice {{ $invoice->number ?? '(draft)' }}</h1>
        @if($invoice->schedule_sequence && $invoice->schedule?->kind === \App\Modules\Billing\Models\BillingInvoiceSchedule::KIND_INSTALLMENTS)
            <p>Installment {{ $invoice->schedule_sequence }} of {{ $invoice->schedule->installment_count }}</p>
        @endif
        @if($invoice->issue_date)<p>Issued: {{ $invoice->issue_date->toDateString() }}</p>@endif
        @if(!$invoice->isDraft() && $invoice->due_date)<p>Due: {{ $invoice->due_date->toDateString() }}</p>@endif
        @if($design['layout'] === 'split')</td></tr></tbody></table>@endif
        @if($design['header_text'] !== '')<p class="invoice-multiline invoice-header-note">{{ $design['header_text'] }}</p>@endif
    </header>
    <table class="invoice-parties"><tbody><tr>
        @foreach(['issuer' => 'From', 'recipient' => 'Bill to'] as $key => $label)
            @php($party = $invoice->{$key} ?? [])
            <td>
                <h2>{{ $label }}</h2>
                <p><strong>{{ $party['name'] ?? '' }}</strong></p>
                @if($design[$key.'_email'] && !empty($party['email']))<p>{{ $party['email'] }}</p>@endif
                @if($design[$key.'_address'] && !empty($party['address']))<p class="invoice-multiline">{{ $party['address'] }}</p>@endif
            </td>
        @endforeach
    </tr></tbody></table>
    <table class="invoice-lines">
        <thead><tr><th scope="col" style="border-color: {{ $design['line_style'] === 'accent' ? $invoice->brandColor() : '#d6dce4' }}">Description</th><th scope="col" class="invoice-amount" style="border-color: {{ $design['line_style'] === 'accent' ? $invoice->brandColor() : '#d6dce4' }}">Amount ({{ $invoice->currency }})</th></tr></thead>
        <tbody>
            @foreach($invoice->line_items as $line)
                <tr @class(['invoice-row-alternate' => $design['line_style'] === 'striped' && $loop->even])><td>{{ $line['description'] }}</td><td class="invoice-amount">{{ $invoice::formatCents($line['amount_cents']) }}</td></tr>
            @endforeach
        </tbody>
        <tfoot><tr><th scope="row">Total</th><td class="invoice-amount"><strong>{{ $invoice::formatCents($invoice->total_cents) }}</strong></td></tr></tfoot>
    </table>
    @if($invoice->terms)
        <section class="invoice-terms"><h2>Payment terms / instructions</h2><p class="invoice-multiline">{{ $invoice->terms }}</p></section>
    @endif
    @if($design['footer_text'] !== '')<footer class="invoice-footer invoice-multiline">{{ $design['footer_text'] }}</footer>@endif
</article>