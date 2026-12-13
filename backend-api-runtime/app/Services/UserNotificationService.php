<?php

namespace App\Services;

use App\Jobs\SendUserPushNotification;
use App\Models\PrivateMessage;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\UserNotificationPreference;
use App\Models\UserPushDevice;
use Illuminate\Support\Facades\DB;

class UserNotificationService
{
    public function create(
        int $userId,
        string $type,
        string $title,
        ?string $body = null,
        ?string $entityType = null,
        ?int $entityId = null,
        array $data = [],
        bool $deliverPush = true,
    ): ?UserNotification {
        if (in_array($type, UserNotification::RETIRED_TYPES, true) || $entityType === 'viewing_booking') return null;
        $category = $this->preferenceCategory($type);
        $canPush = $category === null || $this->enabled($userId, $category);
        // Review decisions remain accessible through the inbox even with listing push muted.
        if (!$canPush && !in_array($type, ['listing_duplicate_rejected', 'listing_returned_for_correction', 'listing_rejected'], true)) {
            return null;
        }

        return DB::transaction(function () use ($userId,$type,$title,$body,$entityType,$entityId,$data,$deliverPush,$canPush) {
            if (User::query()->whereKey($userId)->where('account_status', User::STATUS_DELETED)->exists()) return null;
            $notification=UserNotification::create([
                'user_id'=>$userId, 'type'=>$type, 'title'=>$title, 'body'=>$body,
                'entity_type'=>$entityType, 'entity_id'=>$entityId, 'data'=>$data ?: null, 'created_at'=>now(),
            ]);
            if ($deliverPush && $canPush && config('push.enabled',false)) $this->enqueue($notification);
            return $notification;
        });
    }

    private function enqueue(UserNotification $notice): void
    {
        $feature=$notice->type==='message_received' ? 'push_messages' : 'push_other';
        $legacy=app(BackgroundQueue::class);
        if (!$legacy->enabled($feature)) return;
        $cloud=config('cloud_events.dispatch') && config('cloud_events.push');
        $devices=UserPushDevice::query()->where('user_id',$notice->user_id)->whereNull('disabled_at')->pluck('id');
        foreach ($devices as $id) {
            if ($cloud) {
                app(CloudEventOutbox::class)->record('push.deliver',$notice->id.':'.$id,[
                    'notice_id'=>(int)$notice->id, 'device_id'=>(int)$id,
                ]);
            } else {
                $legacy->submit($feature,new SendUserPushNotification($notice->id,(int)$id,$feature));
            }
        }
    }

    private function enabled(int $userId, string $category): bool
    {
        $row = UserNotificationPreference::query()->whereKey($userId)->first();
        if (! $row) return true;
        return (bool) $row->{$category};
    }

    public function mayDeliver(UserNotification $notification): bool
    {
        if (in_array($notification->type, UserNotification::RETIRED_TYPES, true) || $notification->entity_type === 'viewing_booking') return false;
        if ($notification->type === 'support_handoff_waiting' && $notification->read_at !== null) return false;
        $user = User::query()->whereKey($notification->user_id)->where('account_status', User::STATUS_ACTIVE)->first();
        if (!$user) return false;
        $restriction = $user->supportAccountRestriction();
        if ($restriction && TemporaryAccountSuspension::appliesTo($user, $restriction)
            && !TemporaryAccountSuspension::onlyNotice(UserNotification::query(), $restriction)
                ->whereKey($notification->id)->exists()) return false;
        if ($notification->type === 'message_received' && $notification->entity_type === 'message_thread'
            && isset($notification->data['message_id'])) {
            $sender = PrivateMessage::query()->whereKey($notification->data['message_id'])
                ->where('thread_id', $notification->entity_id)->value('sender_user_id');
            if (!$sender || !app(UserMessagingBlockService::class)->canSend((int) $sender, (int) $user->id)) {
                return false;
            }
        }
        if ($notification->type === 'platform_receivable_reminder') {
            return \App\Models\PropertyPlatformReceivable::query()->whereKey($notification->entity_id)
                ->owedBy($notification->user_id)->remindable()->exists();
        }
        if ($notification->type === 'broker_availability_due') {
            return $notification->read_at === null && \App\Models\Property::query()->publiclyVisible()
                ->where('user_id',$notification->user_id)->whereIn('id',$notification->data['property_ids'] ?? [])
                ->whereNotNull('availability_notified_at')->where('availability_due_at','<=',now())->exists();
        }
        if ($notification->type === 'broker_customer_followup_due') {
            if ($notification->read_at !== null) return false;
            $time = $notification->data['remind_at'] ?? null;
            if ($time && ! \App\Models\BrokerCustomerFollowup::query()
                ->where('user_id', $notification->user_id)->where('message_thread_id', $notification->entity_id)
                ->where('remind_at', \Illuminate\Support\Carbon::parse($time)->utc())->exists()) return false;
        }
        if (in_array($notification->type, DeadlineReminderService::TYPES, true)
            && ! app(DeadlineReminderService::class)->stillDue($notification)) return false;
        $category=$this->preferenceCategory($notification->type);
        return $category === null || $this->enabled((int)$notification->user_id,$category);
    }

    private function preferenceCategory(string $type): ?string
    {
        if ($type === 'message_received') return 'messages';
        if (str_starts_with($type, 'booking_')) return 'viewings';
        if (str_starts_with($type, 'agreement_') || str_starts_with($type, 'rental_contract_')) {
            return 'agreements';
        }
        if ($type === 'favorite_price_changed') {
            return 'discovery_alerts';
        }
        if (str_starts_with($type, 'listing_') ||
            str_starts_with($type, 'broker_listing_') ||
            str_starts_with($type, 'listing_review_')) {
            return 'listing_activity';
        }
        if (str_starts_with($type, 'service_') ||
            str_starts_with($type, 'payment_') ||
            str_starts_with($type, 'entitlement_')) {
            return 'services';
        }

        // Support, account verification, security and staff-assignment events
        // remain essential. They are intentionally not suppressible by the
        // product-notification preference screen.
        return null;
    }
}
