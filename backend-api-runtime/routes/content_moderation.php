<?php

use App\Http\Controllers\Api\ContentModerationAdminController;
use App\Http\Controllers\Api\ContentModerationSimulationController;
use App\Http\Controllers\Api\ModerationEnforcementController;
use Illuminate\Support\Facades\Route;

// Registered once with the API prefix/middleware in bootstrap/app.php.
// Existing authentication, active-account and permission rules remain authoritative.
Route::prefix('admin/content-moderation')->middleware(['auth.api', 'account.active', 'permission:content.moderate', 'throttle:90,1', 'cache.headers:no_store;private'])->group(function (): void {
    Route::get('/workspace', [ContentModerationAdminController::class, 'workspace']);
    Route::get('/rules', [ContentModerationAdminController::class, 'rules']);
    Route::post('/rules', [ContentModerationAdminController::class, 'createRule']);
    Route::get('/rules/{rule}', [ContentModerationAdminController::class, 'rule'])->whereNumber('rule');
    Route::patch('/rules/{rule}', [ContentModerationAdminController::class, 'updateRule'])->whereNumber('rule');
    Route::delete('/rules/{rule}', [ContentModerationAdminController::class, 'archiveRule'])->whereNumber('rule');
    Route::patch('/surfaces/{surface}', [ContentModerationAdminController::class, 'updateSurface']);
    Route::patch('/policies', [ContentModerationAdminController::class, 'updatePolicies']);
    Route::get('/events', [ContentModerationAdminController::class, 'events']);
    Route::get('/events/{event}', [ContentModerationAdminController::class, 'event'])->whereNumber('event');
    Route::post('/events/{event}/decision', [ContentModerationAdminController::class, 'decide'])->whereNumber('event');
    Route::get('/statistics', [ContentModerationAdminController::class, 'statistics']);
    Route::get('/penalty-simulation', [ContentModerationSimulationController::class, 'show'])->middleware('permission:settings.manage');
    Route::post('/penalty-simulation', [ContentModerationSimulationController::class, 'simulate'])->middleware('permission:settings.manage');
    Route::prefix('enforcement')->middleware('permission:settings.manage')->group(function (): void {
        Route::get('/', [ModerationEnforcementController::class, 'show']);
        Route::patch('/', [ModerationEnforcementController::class, 'update']);
        Route::patch('/emergency', [ModerationEnforcementController::class, 'emergency']);
        Route::get('/violations', [ModerationEnforcementController::class, 'violations']);
        Route::get('/sanctions', [ModerationEnforcementController::class, 'sanctions']);
        Route::get('/appeals', [ModerationEnforcementController::class, 'appeals']);
    });
});
