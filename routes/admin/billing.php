<?php

use App\Http\Controllers\Admin\FinancialPeriodController;
use App\Http\Controllers\Admin\InvoiceAdjustmentController;
use App\Http\Controllers\Admin\InvoiceController;
use App\Http\Controllers\Admin\InvoiceVersionController;
use App\Http\Controllers\Admin\PaymentController;
use App\Http\Controllers\Admin\PeriodCorrectionRequestController;
use App\Http\Controllers\Admin\QuoteController;
use App\Http\Controllers\Admin\TransactionController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Admin Billing routes (Session 3A.1)
|--------------------------------------------------------------------------
| Self-contained route file — wired in bootstrap/app.php via withRouting(then:).
| Route names are the sidebar contract (config/adminlte.php menu):
|   - admin.invoices.index / create / show / edit / pdf
|   - admin.payments.index / create / show
|   - admin.quotes.index / create / show / edit
|   - admin.transactions.index / show
*/

Route::middleware(['web', 'auth', 'admin', 'throttle:admin'])->prefix('admin')->name('admin.')->group(function () {
    // Invoices
    Route::get('invoices', [InvoiceController::class, 'index'])
        ->middleware('permission:invoices.view')
        ->name('invoices.index');

    Route::get('invoices/create', [InvoiceController::class, 'create'])
        ->middleware('permission:invoices.create')
        ->name('invoices.create');

    Route::post('invoices', [InvoiceController::class, 'store'])
        ->middleware('permission:invoices.create')
        ->name('invoices.store');

    Route::get('invoices/{invoice}', [InvoiceController::class, 'show'])
        ->middleware('permission:invoices.view')
        ->name('invoices.show');

    Route::get('invoices/{invoice}/edit', [InvoiceController::class, 'edit'])
        ->middleware('permission:invoices.edit')
        ->name('invoices.edit');

    Route::put('invoices/{invoice}', [InvoiceController::class, 'update'])
        ->middleware('permission:invoices.edit')
        ->name('invoices.update');

    Route::post('invoices/{invoice}/payment', [InvoiceController::class, 'storePayment'])
        ->middleware('permission:payments.create')
        ->name('invoices.payment');

    Route::post('invoices/{invoice}/send', [InvoiceController::class, 'send'])
        ->middleware('permission:invoices.edit')
        ->name('invoices.send');

    Route::post('invoices/{invoice}/refund', [InvoiceController::class, 'refund'])
        ->middleware('permission:invoices.edit')
        ->name('invoices.refund');

    Route::post('invoices/{invoice}/transfer', [InvoiceController::class, 'transfer'])
        ->middleware('permission:invoices.edit')
        ->name('invoices.transfer');

    // Statutory reporting (e-invoice IRN / GSTR-1). Recording or cancelling an
    // IRN and recording a GSTR-1 entry are edits of the invoice's reported
    // state, so they share the invoice edit permission.
    Route::post('invoices/{invoice}/e-invoice', [InvoiceController::class, 'recordEInvoice'])
        ->middleware('permission:invoices.edit')
        ->name('invoices.e-invoice');

    Route::post('invoices/{invoice}/e-invoice/cancel', [InvoiceController::class, 'cancelEInvoice'])
        ->middleware('permission:invoices.edit')
        ->name('invoices.e-invoice.cancel');

    Route::post('invoices/{invoice}/gstr1', [InvoiceController::class, 'recordGstr1'])
        ->middleware('permission:invoices.edit')
        ->name('invoices.gstr1');

    Route::get('invoices/{invoice}/pdf', [InvoiceController::class, 'pdf'])
        ->middleware('permission:invoices.view')
        ->name('invoices.pdf');

    // Credit / debit notes raised against an invoice: create a note from the
    // invoice page, then issue (number) and apply (settle) it.
    Route::get('invoices/{invoice}/adjustments/create', [InvoiceAdjustmentController::class, 'create'])
        ->middleware('permission:invoices.edit')
        ->name('invoices.adjustments.create');

    Route::post('invoices/{invoice}/adjustments', [InvoiceAdjustmentController::class, 'store'])
        ->middleware('permission:invoices.edit')
        ->name('invoices.adjustments.store');

    Route::post('invoices/{invoice}/adjustments/{adjustment}/issue', [InvoiceAdjustmentController::class, 'issue'])
        ->middleware('permission:invoices.edit')
        ->name('invoices.adjustments.issue');

    Route::post('invoices/{invoice}/adjustments/{adjustment}/apply', [InvoiceAdjustmentController::class, 'apply'])
        ->middleware('permission:invoices.edit')
        ->name('invoices.adjustments.apply');

    Route::post('invoices/{invoice}/adjustments/{adjustment}/cancel', [InvoiceAdjustmentController::class, 'cancel'])
        ->middleware('permission:invoices.edit')
        ->name('invoices.adjustments.cancel');

    // Invoice version history. The history itself is immutable, but a previous
    // version can be restored as a new version (preview, then apply).
    // The export route is declared before the {version} routes on purpose.
    Route::get('invoices/{invoice}/history', [InvoiceVersionController::class, 'index'])
        ->middleware('permission:invoices.view')
        ->name('invoices.history');

    Route::get('invoices/{invoice}/history/export', [InvoiceVersionController::class, 'export'])
        ->middleware('permission:invoices.view')
        ->name('invoices.history.export');

    Route::get('invoices/{invoice}/history/{version}/compare', [InvoiceVersionController::class, 'compare'])
        ->whereNumber('version')
        ->middleware('permission:invoices.view')
        ->name('invoices.history.compare');

    Route::get('invoices/{invoice}/history/{version}/restore', [InvoiceVersionController::class, 'restorePreview'])
        ->whereNumber('version')
        ->middleware('permission:invoices.edit')
        ->name('invoices.history.restore.preview');

    Route::post('invoices/{invoice}/history/{version}/restore', [InvoiceVersionController::class, 'restore'])
        ->whereNumber('version')
        ->middleware('permission:invoices.edit')
        ->name('invoices.history.restore');

    // Period correction requests: an invoice frozen by a locked or closed
    // period asks for a correction, an authorized user decides it, and the
    // requester (or an admin) can withdraw it. Approval re-opens the period
    // through the audited transitions; the invoice edit still goes through
    // the normal guarded path afterwards.
    Route::post('invoices/{invoice}/correction-requests', [PeriodCorrectionRequestController::class, 'store'])
        ->middleware('permission:invoices.edit')
        ->name('invoices.correction-requests.store');

    Route::post('period-correction-requests/{correction}/approve', [PeriodCorrectionRequestController::class, 'approve'])
        ->middleware('permission:accounting.reopen_period')
        ->name('period-correction-requests.approve');

    Route::post('period-correction-requests/{correction}/reject', [PeriodCorrectionRequestController::class, 'reject'])
        ->middleware('permission:accounting.adjust')
        ->name('period-correction-requests.reject');

    Route::post('period-correction-requests/{correction}/cancel', [PeriodCorrectionRequestController::class, 'cancel'])
        ->middleware('permission:invoices.edit')
        ->name('period-correction-requests.cancel');

    // Financial periods. Viewing needs invoices.view; moving a period needs
    // the accounting period permissions, matching what the period gate itself
    // checks when an invoice edit is blocked.
    Route::get('financial-periods', [FinancialPeriodController::class, 'index'])
        ->middleware('permission:invoices.view')
        ->name('financial-periods.index');

    Route::post('financial-periods', [FinancialPeriodController::class, 'store'])
        ->middleware('permission:accounting.close_period')
        ->name('financial-periods.store');

    Route::post('financial-periods/{financialPeriod}/lock', [FinancialPeriodController::class, 'lock'])
        ->middleware('permission:accounting.close_period')
        ->name('financial-periods.lock');

    Route::post('financial-periods/{financialPeriod}/unlock', [FinancialPeriodController::class, 'unlock'])
        ->middleware('permission:accounting.reopen_period')
        ->name('financial-periods.unlock');

    Route::post('financial-periods/{financialPeriod}/close', [FinancialPeriodController::class, 'close'])
        ->middleware('permission:accounting.close_period')
        ->name('financial-periods.close');

    Route::post('financial-periods/{financialPeriod}/reopen', [FinancialPeriodController::class, 'reopen'])
        ->middleware('permission:accounting.reopen_period')
        ->name('financial-periods.reopen');

    // Payments
    Route::get('payments', [PaymentController::class, 'index'])
        ->middleware('permission:payments.view')
        ->name('payments.index');

    Route::get('payments/create', [PaymentController::class, 'create'])
        ->middleware('permission:payments.create')
        ->name('payments.create');

    Route::post('payments', [PaymentController::class, 'store'])
        ->middleware('permission:payments.create')
        ->name('payments.store');

    Route::get('payments/{payment}', [PaymentController::class, 'show'])
        ->middleware('permission:payments.view')
        ->name('payments.show');

    // Quotes
    Route::get('quotes', [QuoteController::class, 'index'])
        ->middleware('permission:invoices.view')
        ->name('quotes.index');

    Route::get('quotes/create', [QuoteController::class, 'create'])
        ->middleware('permission:invoices.create')
        ->name('quotes.create');

    Route::post('quotes', [QuoteController::class, 'store'])
        ->middleware('permission:invoices.create')
        ->name('quotes.store');

    Route::get('quotes/{quote}', [QuoteController::class, 'show'])
        ->middleware('permission:invoices.view')
        ->name('quotes.show');

    Route::get('quotes/{quote}/edit', [QuoteController::class, 'edit'])
        ->middleware('permission:invoices.edit')
        ->name('quotes.edit');

    Route::put('quotes/{quote}', [QuoteController::class, 'update'])
        ->middleware('permission:invoices.edit')
        ->name('quotes.update');

    Route::delete('quotes/{quote}', [QuoteController::class, 'destroy'])
        ->middleware('permission:invoices.delete')
        ->name('quotes.destroy');

    // Transactions
    Route::get('transactions', [TransactionController::class, 'index'])
        ->middleware('permission:invoices.view')
        ->name('transactions.index');

    Route::get('transactions/{transaction}', [TransactionController::class, 'show'])
        ->middleware('permission:invoices.view')
        ->name('transactions.show');
});
