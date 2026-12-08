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
    .invoice-font-serif { font-family: "DejaVu Serif", Georgia, serif; }
    .invoice-font-modern { font-family: Helvetica, Arial, sans-serif; }
    .invoice-header-table { width: 100%; border-collapse: collapse; table-layout: fixed; }
    .invoice-header-table td { width: 50%; vertical-align: top; }
    .invoice-header-details { text-align: right; }
    .invoice-header-split .invoice-logo { margin-bottom: 0; }
    .invoice-header-centered { text-align: center; }
    .invoice-header-centered .invoice-logo { margin-left: auto; margin-right: auto; }
    .invoice-header-note { padding-top: .65rem; }
    .invoice-density-compact .invoice-parties { margin: .85rem 0; }
    .invoice-density-compact .invoice-lines th, .invoice-density-compact .invoice-lines td { padding: .35rem .35rem; }
    .invoice-density-compact .invoice-terms { margin-top: .85rem; }
    .invoice-row-alternate { background: #f4f6f8; }
    .invoice-lines-accent .invoice-lines thead th { background: #f4f6f8; border-bottom-width: 2px; }
    .invoice-footer { border-top: 1px solid #d6dce4; margin-top: 1.5rem; padding-top: .75rem; }
    .invoice-sample { font-size: 9pt; font-weight: bold; text-align: center; padding: .25rem; background: #f4f6f8; }
    @media screen and (max-width: 480px) { .invoice-parties td { display: block; width: auto; padding-bottom: 12px; } }
    @media print {
        @page { margin: 16mm; }
        .invoice-lines thead { display: table-header-group; }
        .invoice-lines tfoot { display: table-row-group; }
        .invoice-lines tr, .invoice-parties tr { break-inside: avoid; }
        .invoice-print-controls { display: none; }
    }
</style>