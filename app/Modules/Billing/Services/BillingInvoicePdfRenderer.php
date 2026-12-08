<?php

namespace App\Modules\Billing\Services;

use App\Modules\Billing\Models\BillingInvoice;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\File;
use LogicException;
use RuntimeException;

final class BillingInvoicePdfRenderer
{
    public function render(BillingInvoice $invoice): string
    {
        if ($invoice->isDraft()) {
            throw new LogicException('Only issued invoices can be downloaded.');
        }

        return $this->renderDocument($invoice, false);
    }

    public function renderSample(BillingInvoice $invoice): string
    {
        if ($invoice->exists || $invoice->number !== 'SAMPLE' || ! $invoice->isDraft()) {
            throw new LogicException('PDF samples require a non-persisted sample invoice.');
        }

        return $this->renderDocument($invoice, true);
    }

    private function renderDocument(BillingInvoice $invoice, bool $sample): string
    {
        $directory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'engage-invoice-'.bin2hex(random_bytes(16));
        if (! mkdir($directory, 0700)) {
            throw new RuntimeException('Unable to create a private PDF rendering workspace.');
        }

        try {
            $options = new Options;
            $options->setIsRemoteEnabled(false);
            $options->setIsPhpEnabled(false);
            $options->setIsJavascriptEnabled(false);
            $options->setChroot($directory);
            $options->setTempDir($directory);
            $options->setFontCache($directory);
            $options->setDefaultFont('DejaVu Sans');
            $renderer = new Dompdf($options);
            $renderer->setPaper('letter', 'portrait');
            $renderer->loadHtml(view('crm.billing.invoices.pdf', ['invoice' => $invoice, 'sample' => $sample])->render(), 'UTF-8');
            $renderer->render();

            return $renderer->output();
        } finally {
            File::deleteDirectory($directory);
        }
    }
}