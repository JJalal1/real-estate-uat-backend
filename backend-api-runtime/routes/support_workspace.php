<?php

use App\Http\Controllers\Api\GeneralManagerDashboardController;
use App\Http\Controllers\Api\ExecutiveAccountRestrictionController;
use App\Http\Controllers\Api\SupportReceivableController;
use App\Http\Controllers\Api\GeneralManagerInsightsController;
use App\Http\Controllers\Api\GeneralManagerOperationsController;
use App\Http\Controllers\Api\SupportStaffMessageController;
use App\Http\Controllers\Api\SupportReportWorkspaceController;
use App\Http\Controllers\Api\SupportWorkspaceController;
use Illuminate\Support\Facades\Route;

Route::get('/dashboard', [SupportWorkspaceController::class, 'dashboard']);
Route::get('/general-manager/insights', GeneralManagerDashboardController::class);
Route::post('/general-manager/assistant', \App\Http\Controllers\Api\GeneralManagerAssistantController::class)
    ->middleware('throttle:8,1,manager-assistant');
Route::get('/general-manager/records', [GeneralManagerOperationsController::class, 'records']);
Route::get('/general-manager/operations', [GeneralManagerOperationsController::class, 'overview']);
Route::get('/general-manager/market', [GeneralManagerOperationsController::class, 'market']);
Route::get('/general-manager/activity', [GeneralManagerOperationsController::class, 'activity']);
Route::get('/general-manager/restrictions', [ExecutiveAccountRestrictionController::class, 'index']);
Route::get('/general-manager/accounts/{user}/restriction-receivables', [ExecutiveAccountRestrictionController::class, 'receivables'])->whereNumber('user');
Route::post('/general-manager/accounts/{user}/restrictions', [ExecutiveAccountRestrictionController::class, 'apply'])->whereNumber('user');
Route::post('/general-manager/restrictions/{restriction}/lift', [ExecutiveAccountRestrictionController::class, 'lift'])->whereNumber('restriction');
Route::get('/receivables', [SupportReceivableController::class, 'index']);
Route::post('/receivables/{receivable}/reminder', [SupportReceivableController::class, 'remind'])
    ->whereNumber('receivable')->middleware('throttle:20,1,receivable-reminder');
Route::get('/general-manager/decisions', [GeneralManagerOperationsController::class, 'decisions']);
Route::get('/general-manager/decisions/{task}', [GeneralManagerOperationsController::class, 'decision'])->whereNumber('task');
Route::post('/general-manager/decisions/{task}/resolve', [GeneralManagerOperationsController::class, 'resolve'])->whereNumber('task');
Route::get('/general-manager/place-search', [GeneralManagerInsightsController::class, 'placeSearch']);
Route::get('/tasks', [SupportWorkspaceController::class, 'index']);
Route::get('/staff-contacts', [SupportStaffMessageController::class, 'contacts']);
Route::get('/staff-messages', [SupportStaffMessageController::class, 'index']);
Route::post('/staff-messages', [SupportStaffMessageController::class, 'open'])->middleware('throttle:30,1,staff-message-open');
Route::get('/staff-messages/{threadId}', [SupportStaffMessageController::class, 'show'])->whereNumber('threadId');
Route::post('/staff-messages/{threadId}', [SupportStaffMessageController::class, 'send'])
    ->whereNumber('threadId')->middleware('throttle:60,1,staff-message-send');
Route::get('/support-messages', [SupportWorkspaceController::class, 'messages']);
Route::get('/tasks/{taskId}', [SupportWorkspaceController::class, 'show'])->whereNumber('taskId');
Route::get('/tasks/{task}/reports', [SupportReportWorkspaceController::class, 'show']);
Route::get('/tasks/{task}/reports/{case}/listing', [SupportReportWorkspaceController::class, 'listing']);
Route::get('/tasks/{task}/reports/{case}/listing/photos/{image}', [SupportReportWorkspaceController::class, 'listingPhoto']);
Route::post('/tasks/{task}/reports/{case}/listing/video/preview-grant', [\App\Http\Controllers\Api\ListingVideoController::class, 'evidenceGrant'])
    ->middleware('throttle:30,1,listing-video-grant');
Route::post('/tasks/{task}/reports/{case}/contact', [SupportReportWorkspaceController::class, 'contact'])->middleware('throttle:30,1,report-contact');
Route::post('/tasks/{task}/report-decision', [SupportReportWorkspaceController::class, 'decide']);
Route::post('/tasks/{task}/claim', [SupportWorkspaceController::class, 'claim']);
Route::post('/tasks/{task}/release', [SupportWorkspaceController::class, 'release']);
Route::put('/tasks/{task}/assign', [SupportWorkspaceController::class, 'assign']);
Route::patch('/tasks/{task}/classification', [SupportWorkspaceController::class, 'classify']);
Route::patch('/tasks/{task}/operational-status', [SupportWorkspaceController::class, 'operationalStatus']);
Route::post('/tasks/{task}/escalate', [SupportWorkspaceController::class, 'escalate']);
Route::post('/tasks/{task}/resolve-escalation', [SupportWorkspaceController::class, 'resolveEscalation']);
Route::post('/tasks/{task}/reopen', [SupportWorkspaceController::class, 'reopen']);
Route::post('/tasks/{task}/request-documents', [SupportWorkspaceController::class, 'requestDocuments']);
Route::post('/tasks/{task}/reject-verification', [SupportWorkspaceController::class, 'rejectVerification']);
Route::get('/tasks/{task}/events', [SupportWorkspaceController::class, 'events']);
Route::get('/staff', [SupportWorkspaceController::class, 'staff']);
