<?php

namespace App\Services;

use App\Models\CloudTaskEvent;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CloudEventOutbox
{
    private const IN_FLIGHT_SECONDS = 210;
    public const VIDEO_LEASE_SECONDS = 780;

    public function __construct(private readonly CloudTaskTransport $transport) {}

    /** Called in the transaction that saves the domain change. Payloads contain IDs only. */
    public function record(string $kind, string $key, array $payload, ?CarbonInterface $due = null, bool $immediate = true): string
    {
        $eventId=(string) Str::uuid();
        $due ??= now();
        $eventKey=hash('sha256',$kind.':'.$key);
        $requestedAt=now()->max($due->copy()->subDays(29));
        $inserted=DB::table('cloud_task_events')->insertOrIgnore([
            'id'=>$eventId,'event_key'=>$eventKey,'kind'=>$kind,
            'payload'=>json_encode($payload, JSON_THROW_ON_ERROR),'due_at'=>$due,
            'dispatch_after'=>$requestedAt,'created_at'=>now(),'updated_at'=>now(),
        ]);
        if ($inserted && $immediate && !$requestedAt->isFuture()) DB::afterCommit(fn ()=>$this->dispatch($eventId));
        return $inserted ? $eventId : (string)CloudTaskEvent::query()->where('event_key',$eventKey)->value('id');
    }

    public function cancel(string $id): void
    {
        CloudTaskEvent::query()->whereKey($id)->whereIn('state',['pending','running','failed'])
            ->update(['state'=>'done','last_failure'=>'cancelled','lease_until'=>null,'run_token'=>null,'finished_at'=>now()]);
    }

    public function cancelFor(string $kind, string $key, array $values): void
    {
        if (DB::getDriverName() === 'pgsql') $values = array_map('strval', $values);
        foreach (array_chunk($values, 100) as $chunk) {
            CloudTaskEvent::query()->where('kind', $kind)->whereIn('payload->'.$key, $chunk)
                ->whereIn('state', ['pending', 'running', 'failed'])
                ->update(['state'=>'done','last_failure'=>'cancelled','lease_until'=>null,'run_token'=>null,'finished_at'=>now()]);
        }
    }

    public function dispatch(string $id): bool
    {
        if (!config('cloud_events.dispatch')) return false;
        try {
            $event=DB::transaction(function () use ($id) {
                $row=CloudTaskEvent::query()->lockForUpdate()->find($id);
                if (!$row || in_array($row->state,['done','failed'],true) || $row->dispatch_after->isFuture()
                    || $row->due_at->gt(now()->addDays(29)) || $row->lease_until?->isFuture()) return null;
                // Reconcile a lost enqueue reply with the same provider name. A confirmed
                // but stale delivery gets a new name, while stale requests are fenced.
                if ($row->sent_at !== null) {
                    $row->delivery++;
                    $row->sent_at=null;
                }
                $row->dispatch_after=now()->addMinute();
                $row->save();
                return $row;
            });
            if (!$event) return false;
            $this->transport->send($event);
            CloudTaskEvent::query()->whereKey($id)->where('delivery',$event->delivery)->update([
                'sent_at'=>now(),'dispatch_after'=>now()->max($event->due_at)->addMinutes(45),
            ]);
            return true;
        } catch (\Throwable) {
            // The durable row remains retryable even if the dispatcher itself dies.
            // Provider exceptions may contain URLs or credentials.
            if (isset($event)) {
                try {
                    CloudTaskEvent::query()->whereKey($id)->where('delivery',$event->delivery)
                        ->whereNotIn('state',['done','failed'])->update(['last_failure'=>'dispatch_failed']);
                } catch (\Throwable) {
                    // A subsequent flush uses the original persisted row.
                }
            }
            return false;
        }
    }

    public function flush(int $limit, ?string $kind = null): int
    {
        if (!config('cloud_events.dispatch')) return 0;
        $ids=CloudTaskEvent::query()->whereIn('state',['pending','running'])->when($kind,fn ($query) => $query->where('kind',$kind))
            ->where('dispatch_after','<=',now())->where('due_at','<=',now()->addDays(29))
            ->where(fn($query)=>$query->whereNull('lease_until')->orWhere('lease_until','<=',now()))
            ->orderBy('dispatch_after')->limit($limit)->pluck('id');
        return $ids->filter(fn($id)=>$this->dispatch($id))->count();
    }

    /** Returns true for terminal/obsolete deliveries, false when Cloud Tasks should retry. */
    public function run(string $id, int $delivery, Closure $handler): bool
    {
        $claim=DB::transaction(function () use ($id,$delivery) {
            $row=CloudTaskEvent::query()->lockForUpdate()->find($id);
            if (!$row || $row->delivery !== $delivery || in_array($row->state,['done','failed'],true)) return true;
            if ($row->due_at->isFuture() || $row->lease_until?->isFuture()) return false;
            if ($row->attempts >= $this->maxAttempts($row)) {
                $row->update(['state'=>'failed','last_failure'=>'attempts_exhausted','finished_at'=>now(),'lease_until'=>null,'run_token'=>null]);
                return true;
            }
            $row->update(['state'=>'running','attempts'=>$row->attempts+1,
                'lease_until'=>now()->addSeconds($row->isVideo() ? self::VIDEO_LEASE_SECONDS : self::IN_FLIGHT_SECONDS),
                'run_token'=>(string) Str::uuid()]);
            return $row;
        });
        if (is_bool($claim)) return $claim;
        $delay=null;
        try {
            $handler($claim);
            $complete=true;
        } catch (PushDeliveryException|CloudEventRetryAfter $failure) {
            $complete=false;
            $delay=now()->addSeconds($failure->retryAfterSeconds);
        } catch (\Throwable) {
            $complete=false;
        }
        $finished=$complete || $claim->attempts >= $this->maxAttempts($claim);
        CloudTaskEvent::query()->whereKey($id)->where('run_token',$claim->run_token)->update([
            'state'=>$complete ? 'done' : ($finished ? 'failed' : 'pending'),
            'lease_until'=>null,'run_token'=>null,'finished_at'=>$finished ? now() : null,
            'last_failure'=>$complete ? null : ($finished ? 'attempts_exhausted' : 'retryable_failure'),
            ...($delay && !$finished ? ['due_at'=>$delay,'dispatch_after'=>$delay->copy()->addMinutes(45)] : []),
        ]);
        return $finished;
    }

    private function maxAttempts(CloudTaskEvent $event): int
    {
        return $event->kind === 'video.process' ? 3 : (int) config('cloud_events.max_attempts');
    }

    public function retry(string $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $row=CloudTaskEvent::query()->whereKey($id)->lockForUpdate()->first();
            if (!$row || $row->state !== 'failed') return false;
            $row->update(['state'=>'pending','attempts'=>0,'finished_at'=>null,'sent_at'=>null,
                'dispatch_after'=>now(),'delivery'=>$row->delivery+1,'last_failure'=>null]);
            DB::afterCommit(fn ()=>$this->dispatch($id));
            return true;
        });
    }
}
