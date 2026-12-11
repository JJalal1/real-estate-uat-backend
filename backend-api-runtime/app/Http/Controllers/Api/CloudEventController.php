<?php

namespace App\Http\Controllers\Api;

use App\Models\CloudTaskEvent;
use App\Services\AvailabilityReminderSchedule;
use App\Services\BrokerAvailabilityService;
use App\Services\CloudEventOutbox;
use App\Services\CloudTaskTransport;
use App\Services\ListingMediaIntake;
use App\Services\PropertySemanticIndex;
use Illuminate\Http\Request;
use RuntimeException;

class CloudEventController
{
    public function receive(Request $request, CloudTaskTransport $transport, CloudEventOutbox $outbox)
    {
        abort_unless(config('cloud_events.worker_only') && config('cloud_events.receive') && $transport->hasSigningKey(),404);
        $input=$request->validate(['id'=>['required','uuid'],'delivery'=>['required','integer','min:1']]);
        $signature=$transport->signature($input['id'],(int)$input['delivery']);
        abort_unless(hash_equals($signature,(string)$request->header('X-Aqer-Event-Signature')),403);

        $done=$outbox->run($input['id'],(int)$input['delivery'],function (CloudTaskEvent $event): void {
            $upload=$event->payload['upload_id'] ?? '';
            match ($event->kind) {
                'media.prepare' => app(ListingMediaIntake::class)->prepare($upload),
                'media.cleanup' => app(ListingMediaIntake::class)->cleanup($upload),
                'media.expire' => app(ListingMediaIntake::class)->cleanup($upload,true),
                'availability.sweep' => app(BrokerAvailabilityService::class)->requestLegacyDelivery(500),
                'push.deliver' => $this->sendPush($event),
                PropertySemanticIndex::REFRESH => app(PropertySemanticIndex::class)->refresh($event),
                PropertySemanticIndex::VISIBILITY => app(PropertySemanticIndex::class)->reconcileVisibility($event),
                AvailabilityReminderSchedule::EVENT => app(AvailabilityReminderSchedule::class)->deliver($event),
                default => throw new RuntimeException('Unknown event type.'),
            };
        });
        return $done ? response()->noContent() : response()->json(['code'=>'cloud_event_retry'],503);
    }

    private function sendPush(CloudTaskEvent $event): void
    {
        if (!config('cloud_events.push')) return;
        try {
            app(\App\Services\PushNotificationDelivery::class)->send(
                (int)$event->payload['notice_id'], (int)$event->payload['device_id'], app(\App\Services\FcmPushSender::class));
        } catch (\App\Services\PushDeliveryException $failure) {
            if ($failure->retryable) throw $failure;
            \Illuminate\Support\Facades\Log::warning('push.permanent_failure',['status'=>$failure->httpStatus]);
        }
    }
}
