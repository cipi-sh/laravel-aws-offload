<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ExportController;
use App\Http\Controllers\InvoiceMailController;
use App\Http\Controllers\PdfController;
use App\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| On the Cipi server: nginx + PHP-FPM, as always
|--------------------------------------------------------------------------
*/

Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
Route::get('/runtime', [DashboardController::class, 'runtime'])->name('runtime');

Route::post('/invoices/{invoice}/email', [InvoiceMailController::class, 'store'])
    ->middleware('throttle:mail')
    ->name('invoices.email');

/*
|--------------------------------------------------------------------------
| On AWS Lambda: serverless.offload.routes [/pdf/, /exports/, /webhooks/]
|--------------------------------------------------------------------------
|
| nginx sends these prefixes to cipi-lambda-proxy, which invokes the
| function cipi-billing-web on its alias "live". The routes are the same
| code, in the same release: before `enable`, and after `disable`, the
| server serves them itself.
|
*/

Route::prefix('pdf')->group(function (): void {
    Route::get('/runtime', [DashboardController::class, 'runtime'])->name('pdf.runtime');

    Route::get('/invoices/{invoice}', [PdfController::class, 'invoice'])
        ->middleware(['signed:relative', 'throttle:pdf'])
        ->name('pdf.invoice');
});

Route::prefix('exports')->group(function (): void {
    Route::get('/invoices.csv', [ExportController::class, 'invoices'])
        ->middleware(['signed:relative', 'throttle:pdf'])
        ->name('exports.invoices');

    Route::get('/heavy', [ExportController::class, 'heavy'])
        ->middleware(['signed:relative', 'throttle:heavy'])
        ->name('exports.heavy');
});

Route::post('/webhooks/payments', [WebhookController::class, 'payments'])->name('webhooks.payments');
