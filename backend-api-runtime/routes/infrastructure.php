<?php
use App\Http\Controllers\Api\InfrastructureController;
use App\Http\Controllers\Api\InfrastructureInvitationController;
use App\Http\Middleware\EnsureInfrastructureReader;
use Illuminate\Support\Facades\Route;

Route::post('/admin/infrastructure/access/accept',[InfrastructureInvitationController::class,'accept'])->middleware('throttle:5,1');
Route::middleware(['auth.api',EnsureInfrastructureReader::class])->prefix('admin/infrastructure')->group(function (): void {
    Route::get('/',[InfrastructureController::class,'index']);
    Route::get('/records',[InfrastructureController::class,'records']);
    Route::get('/series',[InfrastructureController::class,'series']);
    Route::get('/providers/{provider}',[InfrastructureController::class,'show'])->where('provider','[a-z-]+');
    Route::get('/providers/{provider}/records/{record}',[InfrastructureController::class,'record'])->whereNumber('record');
    Route::get('/providers/{provider}/records/{record}/receipt',[InfrastructureController::class,'receipt'])->whereNumber('record');
});
