<?php

use App\Http\Controllers\IssuedDocumentController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\CompanyProfileController;
use App\Http\Controllers\CompanyTokenController;
use App\Http\Controllers\CreditNoteController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DespatchController;
use App\Http\Controllers\FiscalOperationController;
use App\Http\Controllers\FiscalPreviewController;
use App\Http\Controllers\FiscalSetupProbeController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\InternalPurchaseOrderPdfController;
use App\Http\Controllers\InternalQuotePdfController;
use App\Http\Controllers\InternalTaxpayerController;
use App\Http\Controllers\InvoiceDraftController;
use App\Http\Middleware\RequireCompanyProfileBridge;
use App\Http\Middleware\RequireFiscalDiagnosticsBridge;
use App\Http\Resources\CompanyResource;
use App\Services\CompanyContext;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => response()->json([
    'status' => 'ok',
    'ai_driver' => config('facturaya.ai.driver'),
    'tenancy' => 'company_token',
]));

Route::post('/fiscal-setup/probe', [FiscalSetupProbeController::class, 'probe'])
    ->middleware(RequireFiscalDiagnosticsBridge::class);

Route::prefix('internal')->middleware(RequireCompanyProfileBridge::class)->group(function (): void {
    Route::get('/company-profile/{company}', [CompanyProfileController::class, 'show']);
    Route::post('/company-profile/{company}/sync', [CompanyProfileController::class, 'sync']);
    Route::post('/company-profile/{company}/fiscal-config', [CompanyProfileController::class, 'fiscalConfig']);
    // Portal app.meowlab.tech (ADR-0010): consulta de RUC sin crear clientes.
    Route::get('/taxpayers/{ruc}', [InternalTaxpayerController::class, 'show'])->where('ruc', '[0-9]{11}');
    // ADR-0013: PDF de una cotización de Sales Cat con la plantilla única; no guarda nada.
    Route::post('/quotes/pdf', InternalQuotePdfController::class);
    // ADR-0016: PDF de una orden de compra de Reorder Cat con la misma plantilla; no guarda nada.
    Route::post('/purchase-orders/pdf', InternalPurchaseOrderPdfController::class);
});

Route::prefix('admin')->middleware('platform.admin')->group(function (): void {
    Route::put('/companies/{company}/gre-credentials', [DespatchController::class, 'credentials']);
    Route::apiResource('companies', CompanyController::class)->except('destroy');
    Route::post('/companies/{company}/tokens', [CompanyTokenController::class, 'store']);
    Route::delete('/companies/{company}/tokens/{companyApiToken}', [CompanyTokenController::class, 'destroy']);
    Route::post('/fiscal-operations/{operationId}/declare-not-issued', [FiscalOperationController::class, 'adminDeclareNotIssued']);
});

Route::middleware('company.auth')->group(function (): void {
    Route::get('/despatch-invoices', [DespatchController::class, 'invoices']);
    Route::get('/despatches', [DespatchController::class, 'index']);
    Route::post('/despatches', [DespatchController::class, 'store']);
    Route::get('/despatches/{despatch}', [DespatchController::class, 'show']);
    Route::post('/despatches/{despatch}/issue', [DespatchController::class, 'issue'])->middleware('idempotent');
    Route::post('/despatches/{despatch}/status', [DespatchController::class, 'refresh']);
    Route::get('/despatches/{despatch}/files/{type}', [DespatchController::class, 'file'])->whereIn('type', ['xml', 'cdr']);
    Route::get('/company', fn (CompanyContext $context) => new CompanyResource($context->company()));
    Route::get('/customers/lookup-dni/{dni}', [CustomerController::class, 'lookupDni']);
    Route::get('/customers/lookup/{ruc}', [CustomerController::class, 'lookup']);
    Route::get('/customers', [CustomerController::class, 'index']);
    Route::post('/customers', [CustomerController::class, 'store']);
    Route::get('/invoice-drafts', [InvoiceDraftController::class, 'index']);
    Route::post('/invoice-drafts/import', [InvoiceDraftController::class, 'store']);
    Route::get('/invoice-drafts/{invoiceDraft}', [InvoiceDraftController::class, 'show']);
    Route::put('/invoice-drafts/{invoiceDraft}', [InvoiceDraftController::class, 'update']);
    Route::post('/invoice-drafts/{invoiceDraft}/issue', [InvoiceController::class, 'store'])->middleware('idempotent');
    Route::post('/fiscal-previews', [FiscalPreviewController::class, 'store']);
    Route::post('/fiscal-operations/issue', [FiscalOperationController::class, 'issue'])->middleware('idempotent');
    Route::get('/fiscal-operations/{operationId}', [FiscalOperationController::class, 'show']);
    Route::post('/fiscal-operations/{operationId}/reconcile', [FiscalOperationController::class, 'reconcile']);
    Route::get('/fiscal-operations/{operationId}/files/{type}', [FiscalOperationController::class, 'file'])
        ->whereIn('type', ['pdf', 'xml', 'cdr'])
        ->name('api.fiscal-operations.file');
    Route::get('/invoices/{invoice}/files/{type}', [InvoiceController::class, 'file'])
        ->whereIn('type', ['pdf', 'xml', 'cdr'])
        ->name('api.invoices.file');
    // Portal app.meowlab.tech (ADR-0006, fase 3): sólo lectura.
    Route::get('/issued-documents', [IssuedDocumentController::class, 'index']);
    Route::get('/reports/monthly', [IssuedDocumentController::class, 'monthly']);
    Route::get('/invoices/{invoice}/credit-notes', [CreditNoteController::class, 'index']);
    Route::post('/invoices/{invoice}/credit-notes', [CreditNoteController::class, 'store'])->middleware('idempotent');
    Route::get('/credit-notes/{creditNote}/files/{type}', [CreditNoteController::class, 'file'])
        ->whereIn('type', ['xml', 'cdr', 'pdf'])
        ->name('api.credit-notes.file');
});
