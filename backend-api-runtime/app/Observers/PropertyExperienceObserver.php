<?php

namespace App\Observers;

use App\Jobs\NotifyFavoritePrice;
use App\Models\Property;
use App\Services\AvailabilityReminderSchedule;
use App\Services\BackgroundQueue;
use App\Services\PropertyPriceChangeAlertService;
use App\Services\PropertyDiscoveryFilterService;
use App\Services\PropertySemanticIndex;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PropertyExperienceObserver
{
    public function created(Property $property): void
    {
        if ($property->status === 'published' && config('ai_semantic.enabled')) {
            app(PropertySemanticIndex::class)->queue((int) $property->id);
        }
        if ($property->status === 'published' && AvailabilityReminderSchedule::enabled()) {
            app(AvailabilityReminderSchedule::class)->sync((int)$property->id);
        }
        if ($property->status === 'published' && config('background.discovery_cache_public_feeds')) {
            PropertyDiscoveryFilterService::refreshNearbyVisibilityAfterCommit();
        }
    }

    public function deleted(Property $property): void
    {
        if (config('ai_semantic.enabled')) {
            app(PropertySemanticIndex::class)->cancelProperty((int) $property->id);
        }
        if ($property->availability_event_id && AvailabilityReminderSchedule::enabled()) {
            app(AvailabilityReminderSchedule::class)->cancel($property->availability_event_id);
        }
        if ($property->status === 'published' && config('background.discovery_cache_public_feeds')) {
            PropertyDiscoveryFilterService::refreshNearbyVisibilityAfterCommit();
        }
    }

    public function updated(Property $property): void
    {
        $id = (int) $property->id;
        if (!$property->recordingPriceReduction && $property->wasChanged(Property::PRICE_FIELDS)) {
            app(\App\Services\AuditLogService::class)->record(request()->user(), Property::PRICE_EDITED,
                $property, ['changed_fields' => array_values(array_intersect(Property::PRICE_FIELDS,
                    array_keys($property->getChanges())))], request(), (int) $property->user_id);
        }
        if (config('ai_semantic.enabled') && $property->wasChanged(['status', 'availability_status', 'title', 'description', 'user_id'])) {
            app(PropertySemanticIndex::class)->queue($id);
        }
        if (AvailabilityReminderSchedule::enabled() && $property->wasChanged([
            'status','user_id','purpose','availability_status','availability_due_at','availability_confirmed_at','availability_notified_at',
        ])) app(AvailabilityReminderSchedule::class)->sync($id);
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
