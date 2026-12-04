<style>
    .invoice-document { color: #172033; overflow-wrap: break-word; word-wrap: break-word; line-height: 1.5; }
    .invoice-document h1 { font-size: 1.75rem; font-weight: 700; margin: 0 0 .5rem; }
    .invoice-document h2 { font-size: 1rem; font-weight: 700; margin: 0 0 .5rem; }
    .invoice-document p { margin: .15rem 0; }
    .invoice-header { padding-bottom: 1rem; border-bottom: 2px solid #172033; }
    .invoice-logo { display: block; max-width: 160px; max-height: 72px; width: auto; height: auto; margin-bottom: 16px; }
    .invoice-parties { width: 100%; table-layout: fixed; margin: 1.5rem 0; border-collapse: collapse; }
    .invoice-parties td { width: 50%; vertical-align: top; padding: 0 12px 0 0; word-wrap: break-word; }
    .invoice-lines { width: 100%; border-collapse: collapse; }
    .invoice-lines th, .invoice-lines td { text-align: left; padding: .65rem .35rem; border-bottom: 1px solid #d6dce4; vertical-align: top; }
    .invoice-lines .invoice-amount { text-align: right; white-space: nowrap; }
    .invoice-lines tfoot th, .invoice-lines tfoot td { border-bottom: 0; }
    .invoice-terms { margin-top: 1.5rem; }
    .invoice-multiline { white-space: pre-wrap; }
    @media screen and (max-width: 480px) { .invoice-parties td { display: block; width: auto; padding-bottom: 12px; } }
    @media print {
        @page { margin: 16mm; }
        .invoice-lines thead { display: table-header-group; }
        .invoice-lines tfoot { display: table-row-group; }
        .invoice-lines tr, .invoice-parties tr { break-inside: avoid; }
        .invoice-print-controls { display: none; }
    }
</style>