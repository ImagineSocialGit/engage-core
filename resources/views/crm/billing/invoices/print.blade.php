<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $invoice->number }}</title>
    @include('crm.billing.invoices.document-styles')
    <style>
        body { font-family: system-ui, sans-serif; max-width: 780px; margin: 2rem auto; padding: 0 1rem; }
        .invoice-print-controls { margin-bottom: 2rem; }
        @media print { body { margin: 0; padding: 0; max-width: none; } }
    </style>
</head>
<body>
    <div class="invoice-print-controls">
        <button type="button" onclick="window.print()">Print / save as PDF</button>
        <a href="{{ route('crm.billing.invoices.show', $invoice) }}">Return to invoice</a>
    </div>
    @include('crm.billing.invoices.document', ['invoice' => $invoice])
</body>
</html>