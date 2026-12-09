<?php

namespace App\Observers;

use App\Jobs\NotifyFavoritePrice;
use App\Models\Property;
use App\Services\BackgroundQueue;
use App\Services\PropertyPriceChangeAlertService;
use App\Services\PropertyDiscoveryFilterService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PropertyExperienceObserver
{
    public function created(Property $property): void
    {
        if ($property->status === 'published' && config('background.discovery_cache_public_feeds')) {
            PropertyDiscoveryFilterService::refreshNearbyVisibilityAfterCommit();
        }
    }

    public function deleted(Property $property): void
    {
        if ($property->status === 'published' && config('background.discovery_cache_public_feeds')) {
            PropertyDiscoveryFilterService::refreshNearbyVisibilityAfterCommit();
        }
    }

    public function updated(Property $property): void
    {
        $id = (int) $property->id;
        if (($property->status === 'published' || $property->getOriginal('status') === 'published')
            && ($property->wasChanged(['status','availability_status','purpose','type','price','monthly_rent','latitude','longitude','address','title'])
                || (config('background.discovery_cache_public_feeds')
                    && array_diff(array_keys($property->getChanges()), ['updated_at']) !== []))) {
            PropertyDiscoveryFilterService::refreshNearbyVisibilityAfterCommit();
        }
        if ($property->status !== 'published') return;
        $queues = app(BackgroundQueue::class);
        if ($property->wasChanged('price')) {
            $old = (float) $property->getOriginal('price');
            $new = (float) $property->price;
            $job = new NotifyFavoritePrice($id, $old, $new, (string) Str::uuid(), (string) $property->currency, now()->timestamp);
            if (! $queues->submit('favorite_price', $job)) {
                DB::afterCommit(static fn () => app(PropertyPriceChangeAlertService::class)->notify($id, $old, $new));
            }
        }
    }
}
