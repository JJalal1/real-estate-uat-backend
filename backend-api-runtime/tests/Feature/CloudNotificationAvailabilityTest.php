<?php

namespace Tests\Feature;

use App\Jobs\SendUserPushNotification;
use App\Models\CloudTaskEvent;
use App\Models\Property;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\UserPushDevice;
use App\Services\AvailabilityReminderSchedule;
use App\Services\BrokerAvailabilityService;
use App\Services\CloudEventOutbox;
use App\Services\CloudTaskTransport;
use App\Services\FcmPushSender;
use App\Services\UserNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CloudNotificationAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN='https://aqer.example.test';
    private int $providerStatus=200;
    private array $messages=[];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key'=>'base64:'.base64_encode(random_bytes(32)),
            'cloud_events.dispatch'=>true, 'cloud_events.receive'=>true, 'cloud_events.push'=>true,
            'cloud_events.availability'=>true, 'cloud_events.availability_per_listing'=>true,
            'cloud_events.project'=>'test-project','cloud_events.worker_origin'=>'https://aqer-test.run.app',
            'cloud_events.invoker'=>'tasks@example.test','cloud_events.signing_key'=>str_repeat('x',32),
            'background.reminders_via_scheduler'=>true,'background.registration'=>true,
            'background.features.push_other'=>true,'background.features.push_messages'=>true,
            'push.enabled'=>true,'push.fcm.project_id'=>'test-project','push.fcm.metadata_identity'=>true,
            'push.web.enabled'=>true,'push.web.origin'=>self::ORIGIN,'push.web.app_id'=>'1:123456789012:web:deadcafe',
            'push.web.api_key'=>str_repeat('x',35),'push.web.vapid_public_key'=>str_repeat('y',87),
        ]);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $host=parse_url($request->url(),PHP_URL_HOST);
            if ($host==='metadata.google.internal') return Http::response(['access_token'=>'fixture','expires_in'=>3600]);
            if ($host==='cloudtasks.googleapis.com') return Http::response(['name'=>'fixture']);
            if ($host==='fcm.googleapis.com') {
                $this->messages[]=$request['message'];
                return Http::response([],$this->providerStatus,['Retry-After'=>'60']);
            }
            throw new \RuntimeException('Unexpected test HTTP request.');
        });
    }

    public function test_reassessment_cancels_the_previous_period_and_replay_cannot_duplicate_the_notice(): void
    {
        [$owner,$auth]=$this->actor();
        [, $other]=$this->actor();
        $rent=$this->listing($owner,'rent');
        $sale=$this->listing($owner,'sale');
        $schedule=app(AvailabilityReminderSchedule::class);
        $schedule->sync($rent->id);
        $schedule->sync($sale->id);
        $rent->refresh();$sale->refresh();
        $old=CloudTaskEvent::findOrFail($rent->availability_event_id);
        $this->assertTrue($rent->availability_due_at->equalTo($rent->published_at->copy()->addDays(7)));
        $this->assertTrue($sale->availability_due_at->equalTo($sale->published_at->copy()->addDays(14)));
        $this->assertNull($old->sent_at);
        $this->assertSame(2,app(CloudEventOutbox::class)->flush(25));
        $this->deliver($old)->assertServiceUnavailable();
        $this->travel(1)->days();
        $this->postJson('/api/broker/listings/availability',['property_ids'=>[$rent->id],'state'=>'available'],$other)->assertForbidden();
        $this->postJson('/api/broker/listings/availability',['property_ids'=>[$rent->id],'state'=>'available'],$auth)->assertOk();
        $new=CloudTaskEvent::findOrFail($rent->fresh()->availability_event_id);
        $this->assertNotSame($old->id,$new->id);
        $this->assertSame('cancelled',$old->fresh()->last_failure);
        $this->travelTo($old->due_at->copy()->addMinute());
        $this->deliver($old)->assertNoContent();
        $this->assertDatabaseCount('user_notifications',0);
        $this->travelTo($new->due_at->copy()->addMinute());
        $this->deliver($new)->assertNoContent();
        $this->deliver($new)->assertNoContent();
        app(BrokerAvailabilityService::class)->sweep();
        $notice=UserNotification::where('type','broker_availability_due')->sole();
        $this->assertSame([$rent->id],$notice->data['property_ids']);
        $this->assertSame('available',$rent->fresh()->availability_status);
        $this->postJson('/api/notifications/'.$notice->id.'/open',[],$other)->assertNotFound();
        $this->postJson('/api/notifications/'.$notice->id.'/open',[],$auth)->assertOk()
            ->assertJsonPath('data.type','broker_availability_due');
    }

    public function test_far_date_and_recovery_sweep_keep_original_due_dates(): void
    {
        [$owner]=$this->actor();
        $future=now()->addDays(35);
        $listing=$this->listing($owner,'sale',$future);
        $schedule=app(AvailabilityReminderSchedule::class);
        $schedule->sync($listing->id);
        $task=CloudTaskEvent::findOrFail($listing->fresh()->availability_event_id);
        $this->assertTrue($task->due_at->equalTo($future->copy()->startOfSecond()));
        $this->assertSame(0,app(CloudEventOutbox::class)->flush(25));
        $this->travel(7)->days();
        $this->assertSame(1,app(CloudEventOutbox::class)->flush(25));
        $this->travelTo($task->due_at->copy()->addHour());
        $schedule->reconcile(10);
        $this->deliver($task)->assertNoContent();
        $this->assertSame(1,UserNotification::where('type','broker_availability_due')->count());
        $this->assertTrue($listing->fresh()->availability_due_at->equalTo($task->due_at));
    }

    public function test_cloud_and_legacy_worker_share_retries_and_receipts_and_logout_revokes_web_binding(): void
    {
        [$owner,$auth]=$this->actor();
        [$other,$otherAuth]=$this->actor();
        $web=$auth+['Origin'=>self::ORIGIN];
        $register=['platform'=>'web','protocol_version'=>2,'installation_id'=>str_repeat('i',32),'token'=>str_repeat('a',64)];
        $this->getJson('/api/push/config',$auth+['Origin'=>'https://other.example.test'])->assertJsonPath('data.web',null);
        $this->postJson('/api/push/devices',$register,$web)->assertOk();
        $device=UserPushDevice::sole();
        $this->assertNotNull($device->api_token_id);
        $this->assertStringNotContainsString($register['token'],$device->getRawOriginal('token'));

        $notice=app(UserNotificationService::class)->create($owner->id,'message_received','Private title','PRIVATE BODY','message_thread',77);
        $event=CloudTaskEvent::where('kind','push.deliver')->sole();
        $this->providerStatus=429;
        $this->deliver($event)->assertServiceUnavailable();
        $this->deliver($event)->assertServiceUnavailable();
        $this->assertCount(1,$this->messages);
        $this->travel(61)->seconds();
        $this->providerStatus=200;
        $this->deliver($event)->assertNoContent();
        $this->deliver($event)->assertNoContent();
        (new SendUserPushNotification($notice->id,$device->id))->handle(app(FcmPushSender::class));
        $this->assertCount(2,$this->messages);
        $message=$this->messages[1];
        $this->assertSame('/notifications',$message['data']['route']);
        $this->assertStringNotContainsString('PRIVATE',json_encode($message));
        $this->assertArrayHasKey('webpush',$message);

        $this->postJson('/api/push/devices',array_replace($register,['token'=>str_repeat('b',64)]),$otherAuth+['Origin'=>self::ORIGIN])->assertOk();
        $this->assertSame($other->id,UserPushDevice::sole()->user_id);
        $this->deleteJson('/api/push/devices',['installation_id'=>$register['installation_id']],$auth)->assertJsonPath('data.removed',false);
        $this->postJson('/api/auth/logout',[],$otherAuth)->assertOk();
        $this->assertDatabaseCount('user_push_devices',0);
    }

    private function deliver(CloudTaskEvent $event)
    {
        config(['cloud_events.worker_only'=>true]);
        try {
            return $this->postJson('/api/internal/cloud-events',['id'=>$event->id,'delivery'=>$event->delivery],[
                'X-Aqer-Event-Signature'=>app(CloudTaskTransport::class)->signature($event->id,$event->delivery),
            ]);
        } finally {
            config(['cloud_events.worker_only'=>false]);
        }
    }

    private function actor(): array
    {
        $user=User::factory()->create(['account_status'=>'active','phone_verified_at'=>now(),'profile_completed_at'=>now()]);
        $token=bin2hex(random_bytes(32));
        $user->apiTokens()->create(['name'=>'fixture','token_hash'=>hash('sha256',$token),'token_prefix'=>substr($token,0,12),'expires_at'=>now()->addDays(90)]);
        return [$user,['Authorization'=>'Bearer '.$token]];
    }

    private function listing(User $owner,string $purpose,?\Illuminate\Support\Carbon $due=null): Property
    {
        $listing=Property::withoutEvents(fn () => Property::create([
            'user_id'=>$owner->id,'status'=>'published','review_status'=>'approved','published_at'=>now()->subDays(2),
            'title'=>'Fixture','type'=>'shop','purpose'=>$purpose,'price'=>75000,'currency'=>'YER','address'=>'Fixture',
            'latitude'=>15.36,'longitude'=>44.19,
        ]));
        $listing->forceFill(['availability_status'=>'available','availability_due_at'=>$due])->saveQuietly();
        return $listing->refresh();
    }
}
