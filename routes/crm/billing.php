<?php

use App\Http\Middleware\AuditProtectedDataRead;
use App\Modules\Billing\Access\BillingAccessCapabilityContributor;
use App\Modules\Billing\Controllers\CRM\BillingInvoiceController;
use Illuminate\Support\Facades\Route;

Route::middleware(['module:billing', 'capability:'.BillingAccessCapabilityContributor::MANAGE_INVOICES, 'cache.headers:private;no_store'])
    ->prefix('billing/invoices')
    ->name('crm.billing.invoices.')
    ->group(function (): void {
        Route::get('/', [BillingInvoiceController::class, 'index'])->middleware(AuditProtectedDataRead::class.':billing_invoice,list')->name('index');
        Route::get('/create', [BillingInvoiceController::class, 'create'])->middleware(AuditProtectedDataRead::class.':contact,lookup')->name('create');
        Route::post('/', [BillingInvoiceController::class, 'store'])->name('store');
        Route::get('/{invoice}', [BillingInvoiceController::class, 'show'])->middleware(AuditProtectedDataRead::class.':billing_invoice,view')->name('show');
        Route::get('/{invoice}/edit', [BillingInvoiceController::class, 'edit'])->middleware(AuditProtectedDataRead::class.':billing_invoice,view')->name('edit');
        Route::patch('/{invoice}', [BillingInvoiceController::class, 'update'])->name('update');
        Route::post('/{invoice}/issue', [BillingInvoiceController::class, 'issue'])->name('issue');
        Route::get('/{invoice}/print', [BillingInvoiceController::class, 'print'])->middleware(AuditProtectedDataRead::class.':billing_invoice,view')->name('print');
    });