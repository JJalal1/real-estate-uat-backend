<?php

namespace App\Http\Controllers\Api;

use App\Models\CloudTaskEvent;
use App\Services\BrokerAvailabilityService;
use App\Services\CloudEventOutbox;
use App\Services\CloudTaskTransport;
use App\Services\ListingMediaIntake;
use Illuminate\Http\Request;
use RuntimeException;

class CloudEventController
{
    public function receive(Request $request, CloudTaskTransport $transport, CloudEventOutbox $outbox)
    {
        abort_unless(config('cloud_events.receive') && strlen((string)config('cloud_events.signing_key'))>=32,404);
        $input=$request->validate(['id'=>['required','uuid'],'delivery'=>['required','integer','min:1']]);
        $signature=$transport->signature($input['id'],(int)$input['delivery']);
        abort_unless(hash_equals($signature,(string)$request->header('X-Aqer-Event-Signature')),403);

        $done=$outbox->run($input['id'],(int)$input['delivery'],static function (CloudTaskEvent $event): void {
            $upload=$event->payload['upload_id'] ?? '';
            match ($event->kind) {
                'media.prepare' => app(ListingMediaIntake::class)->prepare($upload),
                'media.cleanup' => app(ListingMediaIntake::class)->cleanup($upload),
                'media.expire' => app(ListingMediaIntake::class)->cleanup($upload,true),
                'availability.sweep' => app(BrokerAvailabilityService::class)->sweep(500),
                default => throw new RuntimeException('Unknown event type.'),
            };
        });
        return $done ? response()->noContent() : response()->json(['code'=>'cloud_event_retry'],503);
    }
}
