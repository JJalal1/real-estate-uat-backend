<?php

namespace App\Providers;

use App\Http\Controllers\Api\NotificationPreferenceController;
use App\Http\Controllers\Api\ProfessionalWorkspaceController;
use App\Http\Controllers\Api\PropertyMarketContextController;
use App\Http\Controllers\Api\SavedPropertySearchController;
use App\Models\Property;
use App\Models\User;
use App\Models\SupportModerationAction;
use App\Observers\PropertyExperienceObserver;
use App\Services\PropertySemanticIndex;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class ExperienceServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Property::observe(PropertyExperienceObserver::class);
        User::updated(static function (User $user): void {
            if (config('ai_semantic.enabled') && $user->wasChanged(['support_publication_hold_case_id', 'account_status'])) {
                app(PropertySemanticIndex::class)->queueOwner((int) $user->id);
            }
        });
        SupportModerationAction::saved(static function (SupportModerationAction $action): void {
            if (! config('ai_semantic.enabled')) return;
            $index = app(PropertySemanticIndex::class);
            $expiry = $action->lifted_at === null && $action->expires_at?->isFuture() ? $action->expires_at : null;
            if ($action->scope === 'listing' && $action->property_id) {
                $index->queue((int) $action->property_id);
                if ($expiry) $index->queueVisibility((int) $action->property_id, $expiry);
            } elseif ($action->scope === 'account' && $action->user_id) {
                $index->queueOwner((int) $action->user_id);
                if ($expiry) $index->queueOwner((int) $action->user_id, due: $expiry);
            }
        });

        Route::prefix('api')->group(function (): void {
            Route::get('/properties/{property}/market-context', [PropertyMarketContextController::class, 'show']);
        });

        Route::prefix('api')
            ->middleware(['auth.api', 'account.active'])
            ->group(function (): void {
                Route::get('/saved-searches', [SavedPropertySearchController::class, 'index']);
                Route::post('/saved-searches', [SavedPropertySearchController::class, 'store']);
                Route::patch('/saved-searches/{savedSearch}', [SavedPropertySearchController::class, 'update']);
                Route::delete('/saved-searches/{savedSearch}', [SavedPropertySearchController::class, 'destroy']);
                Route::get('/professional/workspace', [ProfessionalWorkspaceController::class, 'show']);
                Route::get('/notification-preferences', [NotificationPreferenceController::class, 'show']);
                Route::patch('/notification-preferences', [NotificationPreferenceController::class, 'update']);
            });
    }
}
