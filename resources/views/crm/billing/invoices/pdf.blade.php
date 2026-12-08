<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $invoice->number }}</title>
    @include('crm.billing.invoices.document-styles')
    <style>
        @page { margin: 18mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10pt; margin: 0; }
        .invoice-lines { table-layout: fixed; }
        .invoice-lines .invoice-amount { width: 25%; }
        .invoice-lines thead { display: table-header-group; }
        .invoice-lines tfoot { display: table-row-group; }
        .invoice-lines tr, .invoice-parties tr { page-break-inside: avoid; }
    </style>
</head>
<body>
    @include('crm.billing.invoices.document', ['invoice' => $invoice, 'sample' => $sample ?? false])
</body>
</html>