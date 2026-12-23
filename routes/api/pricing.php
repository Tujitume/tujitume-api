<?php

/*
|--------------------------------------------------------------------------
| Pricing & subscriptions (Commercial module)
|--------------------------------------------------------------------------
| Loaded ONLY by App\Modules\Commercial\CommercialServiceProvider (never required from routes/api.php). Every route
| answers 404 while config('commercial.enabled') is false; removing the module removes them all.
|
|   /api/lipr-callback/commercial            signed LIPR result callback (M-Pesa STK for invoices)
|   /api/v1/public/commercial/...            request-form settings + proposal web view (no auth, rate limited, never a price list)
|   /api/v1/commercial/org/...               organization requests and "Billing & AI usage" (Sanctum; tenant-scoped; writes: account admin)
|   /api/v1/commercial/admin/...             staff console API (admin session guard + commercial permissions)
*/

use App\Modules\Commercial\Http\Controllers\Admin\BillingAdminController;
use App\Modules\Commercial\Http\Controllers\Admin\ContractAdminController;
use App\Modules\Commercial\Http\Controllers\Admin\CostingAdminController;
use App\Modules\Commercial\Http\Controllers\Admin\LeadAdminController;
use App\Modules\Commercial\Http\Controllers\Admin\PolicyAdminController;
use App\Modules\Commercial\Http\Controllers\Admin\ProposalAdminController;
use App\Modules\Commercial\Http\Controllers\Admin\ReportAdminController;
use App\Modules\Commercial\Http\Controllers\Org\BillingController;
use App\Modules\Commercial\Http\Controllers\Org\BundleController;
use App\Modules\Commercial\Http\Controllers\Org\CommercialMpesaController;
use App\Modules\Commercial\Http\Controllers\Org\InvoiceController;
use App\Modules\Commercial\Http\Controllers\Org\RequestController;
use App\Modules\Commercial\Http\Controllers\Public\IntakeController;
use App\Modules\Commercial\Http\Controllers\Public\ExpiredDemoRequestController;
use App\Modules\Commercial\Http\Controllers\Public\PublicInvoiceController;
use App\Modules\Commercial\Http\Controllers\Public\PublicProposalController;
use Illuminate\Support\Facades\Route;

// ── LIPR callback (signed URL, same verification as the other LIPR callbacks) ────────────────────────
Route::middleware(['api', 'commercial.enabled', 'lipr.callback'])->prefix('api')->group(function () {
    Route::post(ltrim((string) config('commercial.mpesa.callback_path', '/lipr-callback/commercial'), '/'), [CommercialMpesaController::class, 'callback'])->name('commercial.mpesa.callback');
});

// ── Public ───────────────────────────────────────────────────────────────────────────────────────
Route::middleware(['api', 'commercial.enabled'])->prefix('api/v1/public/commercial')->group(function () {
    Route::get('intake-config', [IntakeController::class, 'config'])->middleware('throttle:60,1,commercial-intake');
    Route::get('proposals/{token}', [PublicProposalController::class, 'show'])->middleware('throttle:60,1,commercial-proposal');
    Route::post('proposals/{token}/accept', [PublicProposalController::class, 'accept'])->middleware('throttle:10,1,commercial-accept');
    // An invoice paid from its emailed link (no account yet)
    Route::get('invoices/{token}', [PublicInvoiceController::class, 'show'])->middleware('throttle:60,1,commercial-invoice');
    Route::post('invoices/{token}/mpesa', [PublicInvoiceController::class, 'pay'])->middleware('throttle:6,1,commercial-invoice-pay');
    Route::post('invoices/{token}/account', [PublicInvoiceController::class, 'account'])->middleware('throttle:10,1,commercial-invoice-account');
    Route::get('files/{type}/{id}', [PublicProposalController::class, 'download'])->whereIn('type', ['proposal', 'invoice'])->whereNumber('id')
        ->middleware('throttle:60,1')->name('commercial.files.download');
    Route::prefix('expired-demo/requests')->middleware('throttle:30,1,commercial-expired-demo')->group(function () {
        Route::get('{type}', [ExpiredDemoRequestController::class, 'show'])->whereIn('type', ['pilot', 'proposal']);
        Route::put('{type}/draft', [ExpiredDemoRequestController::class, 'saveDraft'])->whereIn('type', ['pilot', 'proposal']);
        Route::delete('{type}/draft', [ExpiredDemoRequestController::class, 'clearDraft'])->whereIn('type', ['pilot', 'proposal']);
        Route::post('{type}', [ExpiredDemoRequestController::class, 'submit'])->whereIn('type', ['pilot', 'proposal']);
    });
});

// ── Organization: Billing & AI usage ────────────────────────────────────────────────────────────
Route::middleware(['api', 'commercial.enabled', 'auth:sanctum', 'throttle:api', 'commercial.org', 'access.gate'])->prefix('api/v1/commercial/org')->group(function () {
    Route::get('billing/overview', [BillingController::class, 'overview']);
    Route::get('credits', [BillingController::class, 'credits']);
    Route::get('usage', [BillingController::class, 'usage']);
    Route::get('ai-status', [BillingController::class, 'aiStatus']);
    Route::get('bundle-options', [BundleController::class, 'index']);
    Route::get('continuation-requests', [BundleController::class, 'continuations']);
    Route::get('invoices', [InvoiceController::class, 'index']);
    Route::get('invoices/{invoice}', [InvoiceController::class, 'show'])->whereNumber('invoice');
    Route::get('invoices/{invoice}/pdf', [InvoiceController::class, 'pdf'])->whereNumber('invoice');
    Route::get('payments', [InvoiceController::class, 'payments']);
    Route::get('payments/{payment}/status', [CommercialMpesaController::class, 'status'])->whereNumber('payment');
    // The private "Start a Pilot" / "Request a Proposal" form
    Route::get('requests', [RequestController::class, 'index']);
    Route::get('requests/{type}', [RequestController::class, 'show'])->whereIn('type', ['pilot', 'proposal']);

    // Account administrator only (organization owner or super_admin)
    Route::middleware('commercial.org:admin')->group(function () {
        Route::put('requests/{type}/draft', [RequestController::class, 'saveDraft'])->whereIn('type', ['pilot', 'proposal']);
        Route::delete('requests/{type}/draft', [RequestController::class, 'clearDraft'])->whereIn('type', ['pilot', 'proposal']);
        Route::post('requests/{type}', [RequestController::class, 'submit'])->whereIn('type', ['pilot', 'proposal'])->middleware('throttle:10,1,commercial-request');
        Route::patch('controls', [BillingController::class, 'controls']);
        Route::post('bundle-options/{bundleOption}/purchase', [BundleController::class, 'purchase'])->whereNumber('bundleOption');
        Route::post('continuation-requests/{continuationRequest}/approve', [BundleController::class, 'approve'])->whereNumber('continuationRequest');
        Route::post('continuation-requests/{continuationRequest}/decline', [BundleController::class, 'decline'])->whereNumber('continuationRequest');
        Route::post('payments/mpesa/initiate', [CommercialMpesaController::class, 'initiate_payment'])->middleware('throttle:6,1,commercial-mpesa');
    });
});

// ── Staff console API (platform staff; admin session) ─────────────────────────────────────────
Route::middleware(['web', 'commercial.enabled'])->prefix('api/v1/commercial/admin')->group(function () {
    Route::get('me', [ReportAdminController::class, 'me'])->middleware('commercial.staff:manage|approve|finance');

    Route::middleware('commercial.staff:manage')->group(function () {
        Route::get('leads', [LeadAdminController::class, 'index']);
        Route::get('leads/{lead}', [LeadAdminController::class, 'show'])->whereNumber('lead');
        Route::patch('leads/{lead}', [LeadAdminController::class, 'update'])->whereNumber('lead');
        Route::post('leads/{lead}/scopes', [LeadAdminController::class, 'storeScope'])->whereNumber('lead');
        Route::post('leads/{lead}/invite', [LeadAdminController::class, 'invite'])->whereNumber('lead')->middleware('throttle:10,1,commercial-invite');
        Route::get('leads/{lead}/calculator-defaults', [LeadAdminController::class, 'calculatorDefaults'])->whereNumber('lead');
        Route::get('organizations', [LeadAdminController::class, 'organizations']);
        Route::get('time-entries', [LeadAdminController::class, 'timeEntries']);
        Route::post('time-entries', [LeadAdminController::class, 'storeTimeEntry']);
        Route::patch('time-entries/{entry}', [LeadAdminController::class, 'updateTimeEntry'])->whereNumber('entry');
        Route::delete('time-entries/{entry}', [LeadAdminController::class, 'destroyTimeEntry'])->whereNumber('entry');

        Route::post('calculator/run', [ProposalAdminController::class, 'calculate']);
        Route::post('calculator/save-to-proposal', [ProposalAdminController::class, 'store']);
        Route::get('proposals', [ProposalAdminController::class, 'index']);
        Route::post('proposals', [ProposalAdminController::class, 'store']);
        Route::get('proposals/{proposal}', [ProposalAdminController::class, 'show'])->whereNumber('proposal');
        Route::patch('proposals/{proposal}', [ProposalAdminController::class, 'update'])->whereNumber('proposal');
        Route::post('proposals/{proposal}/submit-for-approval', [ProposalAdminController::class, 'submit'])->whereNumber('proposal');
        Route::post('proposals/{proposal}/send', [ProposalAdminController::class, 'send'])->whereNumber('proposal');
        Route::post('proposals/{proposal}/accept', [ProposalAdminController::class, 'accept'])->whereNumber('proposal');
        Route::get('proposals/{proposal}/pdf', [ProposalAdminController::class, 'pdf'])->whereNumber('proposal');
        Route::get('proposals/{proposal}/preview', [ProposalAdminController::class, 'preview'])->whereNumber('proposal');
        Route::get('approvals', [ProposalAdminController::class, 'approvals']);
        Route::get('concessions', [ProposalAdminController::class, 'concessions']);

        Route::get('contracts', [ContractAdminController::class, 'index']);
        Route::post('contracts', [ContractAdminController::class, 'store']);
        Route::get('contracts/{contract}', [ContractAdminController::class, 'show'])->whereNumber('contract');
        Route::patch('contracts/{contract}', [ContractAdminController::class, 'update'])->whereNumber('contract');
        Route::post('contracts/{contract}/launch', [ContractAdminController::class, 'launch'])->whereNumber('contract');
        Route::post('contracts/{contract}/{action}', [ContractAdminController::class, 'status'])->whereNumber('contract')->whereIn('action', ['suspend', 'resume', 'end']);
        Route::get('contracts/{contract}/pilot-review', [ContractAdminController::class, 'pilotReview'])->whereNumber('contract');
        Route::post('contracts/{contract}/pilot-review/complete', [ContractAdminController::class, 'completeReview'])->whereNumber('contract');
        Route::post('contracts/{contract}/renewal-draft', [ContractAdminController::class, 'renewalDraft'])->whereNumber('contract');
        Route::get('contracts/{contract}/ledger', [ContractAdminController::class, 'ledger'])->whereNumber('contract');
        Route::post('contracts/{contract}/credits/adjust', [ContractAdminController::class, 'adjust'])->whereNumber('contract');

        Route::get('reports/margin', [ReportAdminController::class, 'margin']);
        Route::get('reports/usage-classes', [ReportAdminController::class, 'usageClasses']);
        Route::get('reports/free-tier', [ReportAdminController::class, 'freeTier']);
        Route::get('reports/credits', [ReportAdminController::class, 'credits']);
        Route::get('reports/evidence', [ReportAdminController::class, 'evidence']);
        Route::get('reports/usage-events', [ReportAdminController::class, 'usageEvents']);
        Route::get('health', [ReportAdminController::class, 'health']);
        Route::get('audit', [ReportAdminController::class, 'audit']);
    });

    Route::middleware('commercial.staff:approve')->group(function () {
        Route::post('proposals/{proposal}/approve-and-send', [ProposalAdminController::class, 'approveAndSend'])->whereNumber('proposal');
        Route::post('proposals/{proposal}/approve', [ProposalAdminController::class, 'approve'])->whereNumber('proposal');
        Route::post('proposals/{proposal}/reject', [ProposalAdminController::class, 'reject'])->whereNumber('proposal');
        Route::post('proposals/{proposal}/request-changes', [ProposalAdminController::class, 'requestChanges'])->whereNumber('proposal');
        Route::post('approvals/{approval}/decide', [ProposalAdminController::class, 'decide'])->whereNumber('approval');
    });

    Route::middleware('commercial.staff:manage|finance')->group(function () {
        Route::get('costing/{kind}', [CostingAdminController::class, 'index'])->whereIn('kind', ['cost-items', 'staff-rates', 'ai-cost-rates', 'allocation-rules', 'action-types']);
        Route::get('pricing-settings', [PolicyAdminController::class, 'settings']);
        Route::get('policies', [PolicyAdminController::class, 'policies']);
        Route::get('rate-cards', [PolicyAdminController::class, 'rateCards']);
        Route::get('invoices', [BillingAdminController::class, 'invoices']);
        Route::get('invoices/{invoice}', [BillingAdminController::class, 'show'])->whereNumber('invoice');
        Route::get('invoices/{invoice}/pdf', [BillingAdminController::class, 'pdf'])->whereNumber('invoice');
        Route::get('payments', [BillingAdminController::class, 'payments']);
        Route::get('fx-rates', [BillingAdminController::class, 'fx']);
    });

    Route::middleware('commercial.staff:finance')->group(function () {
        $kinds = ['cost-items', 'staff-rates', 'ai-cost-rates', 'allocation-rules', 'action-types'];
        Route::post('costing/{kind}', [CostingAdminController::class, 'store'])->whereIn('kind', $kinds);
        Route::patch('costing/{kind}/{id}', [CostingAdminController::class, 'update'])->whereIn('kind', $kinds)->whereNumber('id');
        Route::post('costing/{kind}/{id}/request-approval', [CostingAdminController::class, 'requestApproval'])->whereIn('kind', ['ai-cost-rates', 'allocation-rules'])->whereNumber('id');
        Route::put('pricing-settings', [PolicyAdminController::class, 'saveSettings']);
        Route::post('policies', [PolicyAdminController::class, 'storePolicy']);
        Route::patch('policies/{policy}', [PolicyAdminController::class, 'updatePolicy'])->whereNumber('policy');
        Route::post('policies/{policy}/request-approval', [PolicyAdminController::class, 'requestPolicyApproval'])->whereNumber('policy');
        Route::post('rate-cards/derive', [PolicyAdminController::class, 'deriveRateCard']);
        Route::post('rate-cards/{rateCard}/request-approval', [PolicyAdminController::class, 'requestRateCardApproval'])->whereNumber('rateCard');
        Route::post('invoices', [BillingAdminController::class, 'store']);
        Route::post('invoices/{invoice}/issue', [BillingAdminController::class, 'issue'])->whereNumber('invoice');
        Route::post('invoices/{invoice}/void', [BillingAdminController::class, 'void'])->whereNumber('invoice');
        Route::post('invoices/{invoice}/payments', [BillingAdminController::class, 'recordPayment'])->whereNumber('invoice');
        Route::post('fx-rates', [BillingAdminController::class, 'storeFx']);
        Route::post('credits/reconcile', [ContractAdminController::class, 'reconcile']);
    });
});

// ── Staff console page (Blade, existing admin panel) ─────────────────────────────────────────────
Route::middleware(['web', 'commercial.enabled', 'auth:admin'])->get('admin/commercial', fn () => view('commercial.console'))->name('admin.commercial.console');
