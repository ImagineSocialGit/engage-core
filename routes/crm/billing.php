<?php

use App\Http\Middleware\AuditProtectedDataRead;
use App\Modules\Billing\Access\BillingAccessCapabilityContributor;
use App\Modules\Billing\Controllers\CRM\BillingInvoiceController;
use App\Modules\Billing\Controllers\CRM\BillingInvoiceDesignController;
use App\Modules\Billing\Controllers\CRM\BillingInvoiceScheduleController;
use App\Modules\Billing\Controllers\CRM\BillingInvoicePaymentController;
use App\Modules\Billing\Controllers\CRM\BillingInvoiceSettingsController;
use App\Modules\Billing\Controllers\CRM\BillingManualPaymentMethodController;
use Illuminate\Support\Facades\Route;

Route::middleware(['module:billing', 'capability:'.BillingAccessCapabilityContributor::MANAGE_INVOICES, 'cache.headers:private;no_store'])
    ->prefix('billing/invoices')
    ->name('crm.billing.invoices.')
    ->group(function (): void {
        Route::get('/', [BillingInvoiceController::class, 'index'])->middleware(AuditProtectedDataRead::class.':billing_invoice,list')->name('index');
        Route::get('/create', [BillingInvoiceController::class, 'create'])->middleware(AuditProtectedDataRead::class.':contact,lookup')->name('create');
        Route::post('/', [BillingInvoiceController::class, 'store'])->name('store');
        Route::get('/settings', [BillingInvoiceSettingsController::class, 'edit'])->name('settings.edit');
        Route::put('/settings', [BillingInvoiceSettingsController::class, 'update'])->name('settings.update');
        Route::get('/settings/design', [BillingInvoiceDesignController::class, 'edit'])->name('design.edit');
        Route::post('/settings/design', [BillingInvoiceDesignController::class, 'update'])->name('design.update');
        Route::match(['get', 'post'], '/settings/design/preview', [BillingInvoiceDesignController::class, 'preview'])->name('design.preview');
        Route::post('/settings/payment-methods', [BillingManualPaymentMethodController::class, 'store'])->name('settings.methods.store');
        Route::patch('/settings/payment-methods/{method}', [BillingManualPaymentMethodController::class, 'update'])->name('settings.methods.update');
        Route::get('/{invoice}', [BillingInvoiceController::class, 'show'])->middleware(AuditProtectedDataRead::class.':billing_invoice,view')->name('show');
        Route::get('/{invoice}/edit', [BillingInvoiceController::class, 'edit'])->middleware(AuditProtectedDataRead::class.':billing_invoice,view')->name('edit');
        Route::patch('/{invoice}', [BillingInvoiceController::class, 'update'])->name('update');
        Route::post('/{invoice}/issue', [BillingInvoiceController::class, 'issue'])->name('issue');
        Route::post('/{invoice}/payments', [BillingInvoicePaymentController::class, 'store'])->name('payments.store');
        Route::post('/{invoice}/payments/{payment}/reverse', [BillingInvoicePaymentController::class, 'reverse'])->name('payments.reverse');
        Route::get('/{invoice}/pdf', [BillingInvoiceController::class, 'pdf'])->middleware(AuditProtectedDataRead::class.':billing_invoice,view')->name('pdf');
        Route::get('/{invoice}/print', [BillingInvoiceController::class, 'print'])->middleware(AuditProtectedDataRead::class.':billing_invoice,view')->name('print');
    });

Route::middleware(['module:billing', 'capability:'.BillingAccessCapabilityContributor::MANAGE_INVOICES, 'cache.headers:private;no_store'])
    ->prefix('billing/schedules')
    ->name('crm.billing.schedules.')
    ->group(function (): void {
        Route::get('/', [BillingInvoiceScheduleController::class, 'index'])->middleware(AuditProtectedDataRead::class.':billing_schedule,list')->name('index');
        Route::get('/{schedule}', [BillingInvoiceScheduleController::class, 'show'])->middleware(AuditProtectedDataRead::class.':billing_schedule,view')->name('show');
        Route::get('/{schedule}/edit', [BillingInvoiceScheduleController::class, 'edit'])->middleware(AuditProtectedDataRead::class.':billing_schedule,view')->name('edit');
        Route::put('/{schedule}', [BillingInvoiceScheduleController::class, 'revise'])->name('revise');
        Route::patch('/{schedule}', [BillingInvoiceScheduleController::class, 'update'])->name('update');
    });