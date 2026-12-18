<?php

namespace App\Services;

use App\Models\CloudTaskEvent;
use App\Models\Property;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AvailabilityReminderSchedule
{
    public const EVENT = 'availability.due';

    public function __construct(
        private readonly CloudEventOutbox $events,
        private readonly BrokerAvailabilityService $availability,
    ) {}

    public static function enabled(): bool
    {
        return config('cloud_events.dispatch') && config('cloud_events.availability')
            && config('cloud_events.availability_per_listing') && config('background.reminders_via_scheduler');
    }

    public function sync(int $id): void
    {
        if (!self::enabled()) return;
        DB::transaction(function () use ($id): void {
            $property=Property::withoutGlobalScopes()->lockForUpdate()->find($id);
            if (!$property) return;
            $active=$this->eligible()->whereKey($id)->exists();
            $previous=$property->availability_event_id;
            $old=$previous ? CloudTaskEvent::find($previous) : null;

            if (!$active) {
                if ($previous) $this->setEvent($property,null);
                return;
            }
            $this->availability->initializeDue($property);
            $due=$property->availability_due_at;
            if ($old && in_array($old->state,['pending','running'],true)
                && (int)($old->payload['owner_id'] ?? 0) === (int)$property->user_id
                && $old->due_at->equalTo($due)) return;

            $event=$this->events->record(self::EVENT, (string)Str::uuid(), [
                'property_id'=>$id, 'owner_id'=>(int)$property->user_id,
            ], $due, immediate:false);
            $this->setEvent($property,$event);
        });
    }

    public function reconcile(int $limit): void
    {
        if (!self::enabled()) return;
        $limit=max(1,min(500,$limit));
        // Search only the published outstanding index. An old/failed delivery
        // falls back to the same inbox write after a short recovery window.
        $this->availability->sweep($limit,now()->subMinutes(45));
        $ids=$this->eligible()->where(function (Builder $query): void {
            $query->whereNull('availability_event_id')
                ->orWhereNotExists(function ($event): void {
                    $event->selectRaw('1')->from('cloud_task_events')
                        ->whereColumn('cloud_task_events.id','properties.availability_event_id')
                        ->whereColumn('cloud_task_events.due_at','properties.availability_due_at')
                        ->whereIn('cloud_task_events.state',['pending','running']);
                });
        })->orderBy('availability_due_at')->orderBy('id')->limit($limit)->pluck('id');
        foreach ($ids as $id) $this->sync((int)$id);
    }

    public function deliver(CloudTaskEvent $event): void
    {
        if (!self::enabled()) return;
        DB::transaction(function () use ($event): void {
            $property=$this->eligible()->whereKey($event->payload['property_id'] ?? null)->lockForUpdate()->first();
            if (!$property || $property->availability_event_id !== $event->id
                || (int)$property->user_id !== (int)($event->payload['owner_id'] ?? 0)
                || !$property->availability_due_at?->equalTo($event->due_at)
                || $property->availability_due_at->isFuture()) return;
            $this->availability->recordDue([$property]);
        });
    }

    public function cancel(?string $id): void
    {
        if ($id && self::enabled()) $this->events->cancel($id);
    }

    private function setEvent(Property $property, ?string $id): void
    {
        $this->cancel($property->availability_event_id);
        DB::table('properties')->where('id',$property->id)->update(['availability_event_id'=>$id]);
    }

    private function eligible(): Builder
    {
        return Property::withoutGlobalScopes()->publiclyVisible()->whereNull('availability_notified_at');
    }
}
