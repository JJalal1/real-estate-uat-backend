<?php

namespace App\Services;

use App\Models\UserNotification;
use App\Models\UserPushDevice;
use Illuminate\Support\Facades\DB;

class PushNotificationDelivery
{
    public function send(int $notificationId, int $deviceId, FcmPushSender $sender): void
    {
        if (!config('push.enabled',false)) return;
        $notice=UserNotification::withoutGlobalScopes()->find($notificationId);
        if (!$notice || $notice->created_at?->lt(now()->subMinutes(15))) return;

        // Both database-queue and Cloud Tasks workers use the same database
        // lock and receipt. A provider reply lost in transit can still repeat;
        // the client's notification ID is the final deduplication key.
        DB::transaction(function () use ($notice,$deviceId,$sender): void {
            $device=UserPushDevice::query()->whereKey($deviceId)->where('user_id',$notice->user_id)
                ->whereNull('disabled_at')->lockForUpdate()->first();
            if (!$device) return;
            $key=hash('sha256',"push:$notice->id:$device->id");
            if (DB::table('background_receipts')->where('event_key',$key)->exists()) return;
            $sender->send($notice,$device);
            DB::table('background_receipts')->insertOrIgnore(['event_key'=>$key,'expires_at'=>now()->addDay()]);
        });
    }
}
