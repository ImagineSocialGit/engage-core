<style>
    .invoice-document { color: #172033; overflow-wrap: anywhere; line-height: 1.5; }
    .invoice-document h1 { font-size: 1.75rem; font-weight: 700; margin: 0 0 .5rem; }
    .invoice-document h2 { font-size: 1rem; font-weight: 700; margin: 0 0 .5rem; }
    .invoice-document p { margin: .15rem 0; }
    .invoice-header { padding-bottom: 1rem; border-bottom: 2px solid #172033; }
    .invoice-parties { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 1.5rem; margin: 1.5rem 0; }
    .invoice-lines { width: 100%; border-collapse: collapse; }
    .invoice-lines th, .invoice-lines td { text-align: left; padding: .65rem .35rem; border-bottom: 1px solid #d6dce4; vertical-align: top; }
    .invoice-lines .invoice-amount { text-align: right; white-space: nowrap; }
    .invoice-lines tfoot th, .invoice-lines tfoot td { border-bottom: 0; }
    .invoice-terms { margin-top: 1.5rem; }
    .invoice-multiline { white-space: pre-wrap; }
    @media (max-width: 480px) { .invoice-parties { grid-template-columns: 1fr; } }
    @media print {
        @page { margin: 16mm; }
        .invoice-lines thead { display: table-header-group; }
        .invoice-lines tfoot { display: table-row-group; }
        .invoice-lines tr, .invoice-parties section { break-inside: avoid; }
        .invoice-print-controls { display: none; }
    }
</style>