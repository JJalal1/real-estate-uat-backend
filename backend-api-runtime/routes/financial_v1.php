<?php

use App\Http\Controllers\Api\FinancialPropertyController;
use App\Http\Controllers\Api\PropertyFinanceAdminController;
use App\Http\Controllers\Api\PropertyFinancialController;
use App\Http\Controllers\Api\SupportStaffMessageController;
use Illuminate\Support\Facades\Route;

// Re-declare public property reads after routes/api.php so Financial V1 is
// authoritative for price display and overdue financial visibility.
Route::get('/properties', [FinancialPropertyController::class, 'index']);
Route::get('/properties/nearby', [FinancialPropertyController::class, 'nearby']);
Route::get('/properties/{property}', [FinancialPropertyController::class, 'show'])->whereNumber('property');

Route::middleware(['auth.api', 'account.active'])->group(function (): void {
    Route::get('/properties/mine/list', [FinancialPropertyController::class, 'mine']);
    Route::post('/properties', [FinancialPropertyController::class, 'store'])->middleware('ugc.accepted');
    Route::post('/properties/{property}', [FinancialPropertyController::class, 'update'])->middleware('ugc.accepted');
    Route::post('/properties/{property}/submit', [FinancialPropertyController::class, 'submit'])->middleware('ugc.accepted');
    Route::patch('/properties/{property}/financial-config', [PropertyFinancialController::class, 'configureListing']);

    Route::get('/finance/payments/mine', [PropertyFinancialController::class, 'paymentsMine'])->name('finance.payments.mine');
    Route::get('/finance/sai-attestations/pending', [PropertyFinancialController::class, 'pendingSaiAttestations']);
    Route::get('/finance/account', [PropertyFinancialController::class, 'financialAccount'])->name('finance.account');
    Route::get('/finance/agreements/{agreement}', [PropertyFinancialController::class, 'deal']);
    Route::post('/finance/agreements/{agreement}/payments', [PropertyFinancialController::class, 'createPayment']);
    Route::post('/finance/agreements/{agreement}/direct-confirmation', [PropertyFinancialController::class, 'confirmDirect']);
    Route::get('/finance/receivables/{receivable}', [PropertyFinancialController::class, 'receivable'])->name('finance.receivable.show');
    Route::post('/finance/receivables/{receivable}/payments', [PropertyFinancialController::class, 'createReceivablePayment'])->name('finance.receivable.pay');
    Route::post('/finance/payments/{payment}/proof', [PropertyFinancialController::class, 'submitProof'])
        ->name('finance.payment.proof.submit')->middleware('throttle:8,1');
    Route::get('/finance/payments/{payment}/proof', [PropertyFinancialController::class, 'proof'])->name('finance.payment.proof.show');
    Route::post('/properties/{property}/sai-attestation', [PropertyFinancialController::class, 'attestSai']);

    Route::get('/admin/finance/summary', [PropertyFinanceAdminController::class, 'summary'])->middleware('permission:finance.view');
    Route::get('/admin/finance/workspace', [PropertyFinanceAdminController::class, 'workspace'])->middleware('permission:finance.view');
    Route::get('/admin/finance/post-erasure-disputes/{dispute}', [PropertyFinanceAdminController::class, 'postErasureDispute'])
        ->whereNumber('dispute')->middleware('permission:finance.view');
    Route::post('/admin/finance/post-erasure-disputes/{dispute}/resolution', [PropertyFinanceAdminController::class, 'resolvePostErasureDispute'])
        ->whereNumber('dispute')->middleware(['permission:finance.manage', 'throttle:20,1,post-erasure-finance']);
Route::post('/admin/finance/receivables/{receivable}/follow-up/conversation',
    [SupportStaffMessageController::class, 'openReceivableConversation'])
    ->middleware(['permission:finance.view', 'throttle:30,1,collection-conversation']);
    Route::get('/admin/finance/receivables/{receivable}/follow-up', [PropertyFinanceAdminController::class, 'receivableFollowUp'])->whereNumber('receivable');
    Route::post('/admin/finance/receivables/{receivable}/follow-up/assign', [PropertyFinanceAdminController::class, 'assignReceivableFollowUp'])->whereNumber('receivable');
    Route::get('/admin/finance/payment-methods', [PropertyFinanceAdminController::class, 'paymentMethods'])->middleware('permission:finance.manage');
    Route::patch('/admin/finance/payment-methods/{method}', [PropertyFinanceAdminController::class, 'updatePaymentMethod'])->middleware('permission:finance.manage');
    Route::get('/admin/finance/payments/{payment}', [PropertyFinancialController::class, 'adminPayment'])->middleware('permission:payments.review');
    Route::post('/admin/finance/payments/{payment}/review', [PropertyFinancialController::class, 'review'])->middleware('permission:payments.review');
    Route::post('/admin/finance/payouts/{payout}/paid', [PropertyFinancialController::class, 'recordPayout'])->middleware('permission:finance.manage');
});
