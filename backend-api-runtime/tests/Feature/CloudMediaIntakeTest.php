<?php

namespace Tests\Feature;

use App\Models\AccountVerificationProfile;
use App\Models\CloudTaskEvent;
use App\Models\ListingMediaUpload;
use App\Models\Property;
use App\Models\Role;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\BrokerAvailabilityService;
use App\Services\CloudEventOutbox;
use App\Services\CloudTaskTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as CloudRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class CloudMediaIntakeTest extends TestCase
{
    use RefreshDatabase;

    private array $objects = [];
    private array $tasks = [];
    private array $sessions = [];
    private bool $storageUnavailable = false;
    private bool $dispatchUnavailable = false;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key'=>'base64:'.base64_encode(random_bytes(32)),
            'cloud_events.dispatch'=>true, 'cloud_events.receive'=>true,
            'cloud_events.image_uploads'=>true, 'cloud_events.availability'=>false,
            'cloud_events.project'=>'test-project', 'cloud_events.worker_origin'=>'https://aqer-tests.run.app',
            'cloud_events.invoker'=>'tasks@example.test', 'cloud_events.signing_key'=>str_repeat('x',32),
            'cloud_events.upload_origins'=>'https://site.example.test',
            'services.supabase_storage.enabled'=>true, 'services.uat_storage_provider'=>'gcs',
            'services.google_cloud_storage.bucket'=>'aqer-unit-media',
        ]);
        Http::preventStrayRequests();
        Http::fake(fn (CloudRequest $request) => $this->provider($request));
    }

    public function test_resumable_intent_is_private_idempotent_and_confirms_only_after_processing(): void
    {
        [, $owner]=$this->actor('owner');
        [, $other]=$this->actor('other');
        [$draft,$keys]=$this->draft($owner,2);
        $key=$keys[0];
        $route=$draft.'/uploads/'.$key;
        $jpeg=$this->jpeg();
        $declaration=$this->declaration($jpeg);
        $this->postJson($route,$declaration,$other)->assertNotFound();
        $this->postJson($route,$declaration,$owner+['Origin'=>'https://other.example.test'])->assertForbidden();
        $issue=$this->postJson($route,$declaration,$owner+['Origin'=>'https://site.example.test'])->assertOk()
            ->assertJsonPath('data.status','issued')->assertHeader('Cache-Control','no-store, private');
        $url=$issue->json('data.upload_url');
        $this->postJson($route,$declaration,$owner)->assertOk()->assertJsonPath('data.upload_url',$url);
        $this->postJson($route,$this->declaration($jpeg.'different'),$owner)->assertConflict();
        $this->assertCount(1,$this->sessions);
        $intent=ListingMediaUpload::sole();
        $this->assertStringNotContainsString('upload_id=', $intent->getRawOriginal('session_uri'));
        $this->assertSame('https://site.example.test',array_values($this->sessions)[0]['origin']);
        $this->getJson($draft,$owner)->assertOk()->assertJsonCount(0,'data.images')
            ->assertJsonPath('data.uploads.0.status','issued')->assertJsonMissingPath('data.uploads.0.upload_url');
        $this->postJson($route.'/offset',[],$owner)->assertOk()->assertJsonPath('data.offset',256);
        $this->postJson($route.'/complete',[],$owner)->assertConflict();
        $this->finishAtProvider($intent,$jpeg,$declaration['mime']);
        $this->postJson($route.'/complete',[],$owner)->assertAccepted()->assertJsonPath('data.status','received');
        $this->postJson($route.'/complete',[],$owner)->assertAccepted();
        $this->assertDatabaseCount('cloud_task_events',2);
        $job=CloudTaskEvent::where('kind','media.prepare')->sole();
        $this->getJson($draft,$owner)->assertJsonCount(0,'data.images');
        $this->postJson('/api/internal/cloud-events',['id'=>$job->id,'delivery'=>1])->assertNotFound();
        config(['cloud_events.worker_only'=>true]);
        $this->postJson('/api/internal/cloud-events',['id'=>$job->id,'delivery'=>1])->assertForbidden();
        config(['cloud_events.worker_only'=>false]);
        $this->storageUnavailable=true;
        $this->deliver($job)->assertServiceUnavailable();
        $this->assertSame('retryable_failure',$job->fresh()->last_failure);
        $this->storageUnavailable=false;
        $this->deliver($job)->assertNoContent();
        $this->deliver($job)->assertNoContent();
        $data=$this->getJson($draft,$owner)->assertJsonCount(1,'data.images')->assertJsonPath('data.revision',2)
            ->assertJsonPath('data.uploads.0.status','ready')->json('data');
        $this->assertSame($key,$data['images'][0]['key']);
        $this->assertArrayHasKey('card',$data['images'][0]['variants']);
        $this->assertArrayHasKey('detail',$data['images'][0]['variants']);
        $this->getJson(parse_url($data['images'][0]['url'],PHP_URL_PATH),$other)->assertNotFound();
        $this->assertSame(2,$job->fresh()->attempts);
        $this->assertCount(7,array_filter(array_keys($this->objects),fn($name)=>!str_contains($name,'listing-intake/')));
        $this->deliver(CloudTaskEvent::where('kind','media.cleanup')->sole())->assertNoContent();
        $intent->refresh();
        $this->assertNull($intent->session_uri);
        $this->assertArrayHasKey('private/'.$intent->original_path,$this->objects);
        $this->assertArrayNotHasKey('private/'.$intent->stagingPath(),$this->objects);
        foreach ($this->tasks as $task) {
            $this->assertSame(['id','delivery'],array_keys(json_decode(base64_decode($task['httpRequest']['body']),true)));
            $this->assertSame('https://aqer-tests.run.app',$task['httpRequest']['oidcToken']['audience']);
        }
    }

    public function test_cancelled_upload_cannot_reattach_and_corrupt_bytes_do_not_change_the_draft(): void
    {
        [, $owner]=$this->actor('cancel');
        [$draft,$keys,$payload]=$this->draft($owner,2);
        $good=$this->jpeg();
        foreach ($keys as $key) {
            $this->postJson($draft.'/uploads/'.$key,$this->declaration($good),$owner)->assertOk();
        }
        $cancelled=ListingMediaUpload::where('image_key',$keys[0])->sole();
        $this->finishAtProvider($cancelled,$good,'image/jpeg');
        $this->postJson($draft.'/uploads/'.$keys[0].'/complete',[],$owner)->assertAccepted();
        $payload['checkpoint_key']=(string)Str::uuid();
        $payload['image_order']=[$keys[1]];
        $this->putJson($draft,['payload'=>$payload,'expected_revision'=>1],$owner)->assertOk()->assertJsonPath('data.revision',2);
        $this->assertSame('cancelled',$cancelled->fresh()->state);
        $this->deliver(CloudTaskEvent::where('kind','media.prepare')->sole())->assertNoContent();

        $corrupt=ListingMediaUpload::where('image_key',$keys[1])->sole();
        $this->finishAtProvider($corrupt,str_repeat('x',strlen($good)),'image/jpeg');
        $this->postJson($draft.'/uploads/'.$keys[1].'/complete',[],$owner)->assertAccepted();
        $this->deliver(CloudTaskEvent::where('kind','media.prepare')->latest('created_at')->get()->first(fn($row)=>$row->payload['upload_id']===$corrupt->id))->assertNoContent();
        $this->getJson($draft,$owner)->assertOk()->assertJsonPath('data.revision',2)
            ->assertJsonPath('data.payload.fields.title',$payload['fields']['title'])->assertJsonCount(0,'data.images')
            ->assertJsonPath('data.uploads.0.status','failed');
        foreach (CloudTaskEvent::where('kind','media.cleanup')->get() as $event) $this->deliver($event)->assertNoContent();
        $this->assertEmpty($this->objects);
    }

    public function test_promoted_property_image_aliases_do_not_enter_uuid_intake_queries(): void
    {
        [$actor, $owner] = $this->actor('promoted_order');
        [$path, $keys] = $this->draft($owner, 2);
        $property = Property::create([
            'user_id' => $actor->id, 'title' => 'إعلان اختبار الصور المحفوظة', 'type' => 'shop',
            'purpose' => 'sale', 'price' => 100000, 'currency' => 'YER', 'address' => 'صنعاء',
            'latitude' => 15.31, 'longitude' => 44.19, 'status' => 'draft',
        ]);
        $image = $property->images()->create(['path' => 'listing-originals/synthetic/promoted.jpg']);
        foreach ($keys as $key) {
            $this->postJson($path.'/uploads/'.$key, $this->declaration($this->jpeg()), $owner)->assertOk();
        }
        $draft = \App\Models\ListingEditorDraft::query()->where('user_id', $actor->id)->sole();
        $payload = $draft->payload;
        $payload['image_order'] = ['property-'.$image->id, $keys[0]];
        $draft->forceFill(['property_id' => $property->id, 'payload' => $payload])->save();
        $intake = app(\App\Services\ListingMediaIntake::class);
        $this->assertSame([$keys[0]], array_column($intake->statuses($draft), 'key'));
        $intake->cancelOmitted($draft);
        $this->assertSame('issued', ListingMediaUpload::where('image_key', $keys[0])->sole()->state);
        $this->assertSame('cancelled', ListingMediaUpload::where('image_key', $keys[1])->sole()->state);
        try {
            $intake->assertReadyForSubmission($actor, $property);
            $this->fail('An outstanding UUID upload must still block submission.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $payload['image_order'] = ['property-'.$image->id];
        $draft->forceFill(['payload' => $payload])->save();
        $this->assertSame([], $intake->statuses($draft));
        $intake->cancelOmitted($draft);
        $intake->assertReadyForSubmission($actor, $property);
        $this->assertSame('cancelled', ListingMediaUpload::where('image_key', $keys[0])->sole()->state);
        $this->assertSame(['property-'.$image->id], $draft->fresh()->payload['image_order']);
        $this->assertTrue($property->images()->whereKey($image->id)->exists());
    }

    public function test_expiry_cleans_abandoned_bytes_without_publishing_or_losing_fields(): void
    {
        [, $owner]=$this->actor('expire');
        [$draft,$keys,$payload]=$this->draft($owner,1);
        $image=$this->jpeg();
        $this->postJson($draft.'/uploads/'.$keys[0],$this->declaration($image),$owner)->assertOk();
        $intent=ListingMediaUpload::sole();
        $this->finishAtProvider($intent,$image,'image/jpeg');
        $expiry=CloudTaskEvent::where('kind','media.expire')->sole();
        $this->deliver($expiry)->assertServiceUnavailable();
        $this->travel(25)->hours();
        $this->deliver($expiry)->assertNoContent();
        $this->assertSame('expired',$intent->fresh()->state);
        $this->assertEmpty($this->objects);
        $this->assertDatabaseCount('properties',0);
        $this->assertDatabaseHas('listing_editor_drafts',['id'=>$intent->draft_id,'revision'=>1]);
        $this->assertSame($payload['fields']['title'],\App\Models\ListingEditorDraft::find($intent->draft_id)->payload['fields']['title']);
        if (DB::getDriverName() === 'pgsql') {
            foreach (['listing_media_uploads','cloud_task_events'] as $table) {
                $security=DB::selectOne("SELECT relrowsecurity FROM pg_class WHERE oid = ?::regclass",[$table]);
                $this->assertTrue($security->relrowsecurity);
                foreach (['anon','authenticated'] as $role) {
                    $allowed=DB::selectOne("SELECT has_table_privilege(?, ?, 'SELECT') AS allowed",[$role,$table]);
                    $this->assertFalse($allowed->allowed);
                }
            }
        }
    }

    public function test_canonical_photo_is_bounded_without_rewriting_preexisting_media(): void
    {
        config(['services.supabase_storage.enabled'=>false]);
        \Illuminate\Support\Facades\Storage::fake('local');
        $image=imagecreatetruecolor(3200,1600);
        imagefilledrectangle($image,0,0,712,820,imagecolorallocate($image,30,100,165));
        ob_start();
        imagejpeg($image,null,100);
        $source=ob_get_clean();
        imagedestroy($image);
        $storage=\Illuminate\Support\Facades\Storage::disk('local');
        $storage->put('listing-originals/historical/source.jpg',$source);
        $photos=app(\App\Services\ListingImageService::class);
        $output=$photos->prepareUpload($source,'listing-originals/synthetic');
        $photos->writeUpload($output);
        $dimensions=getimagesizefromstring($storage->get($output['path']));
        $this->assertSame(3072,max($dimensions[0],$dimensions[1]));
        $this->assertSame(640,getimagesizefromstring($output['variants']['card'])[0]);
        $this->assertSame(1280,getimagesizefromstring($output['variants']['detail'])[0]);
        $this->assertSame(hash('sha256',$source),hash('sha256',$storage->get('listing-originals/historical/source.jpg')));
    }

    public function test_dispatch_failure_is_durable_and_availability_replay_has_one_effect(): void
    {
        [$actor]=$this->actor('reminder');
        $property=Property::create(['user_id'=>$actor->id,'title'=>'إعلان تذكير تجريبي','type'=>'shop','purpose'=>'rent',
            'price'=>75000,'currency'=>'YER','address'=>'صنعاء حدة','latitude'=>13.96,'longitude'=>44.18,
            'status'=>'draft','review_status'=>'approved','published_at'=>now()->subDays(9)]);
        Property::withoutEvents(fn()=>$property->update(['status'=>'published','availability_due_at'=>now()->subDay()]));
        config(['cloud_events.availability'=>true,'background.reminders_via_scheduler'=>true]);
        $this->dispatchUnavailable=true;
        app(BrokerAvailabilityService::class)->requestSweep();
        app(BrokerAvailabilityService::class)->requestSweep(500);
        $job=CloudTaskEvent::sole();
        $this->assertSame('dispatch_failed',$job->last_failure);
        $this->assertNull($job->sent_at);
        $this->assertSame(0, UserNotification::where('type','broker_availability_due')->count());

        $this->travel(2)->minutes();
        $this->dispatchUnavailable=false;
        $this->assertSame(1,app(CloudEventOutbox::class)->flush(10));
        $this->assertSame($this->tasks[0]['name'],$this->tasks[1]['name']);
        $this->deliver($job)->assertNoContent();
        $this->deliver($job)->assertNoContent();
        $notice=UserNotification::where('type','broker_availability_due')->sole();
        $this->assertSame([$property->id],$notice->data['property_ids']);
        $this->assertNotNull($property->fresh()->availability_notified_at);
        config(['cloud_events.worker_only'=>true]);
        $this->getJson('/api/listing-editor-drafts')->assertNotFound();
        $this->getJson('/api/health')->assertOk();
    }

    public function test_rollback_and_exhausted_job_recovery_fence_old_deliveries(): void
    {
        $outbox=app(CloudEventOutbox::class);
        try {
            DB::transaction(function () use ($outbox) {
                $outbox->record('media.prepare','rolled-back',['upload_id'=>(string)Str::uuid()]);
                throw new \LogicException('roll back');
            });
        } catch (\LogicException) {
            $this->assertDatabaseCount('cloud_task_events',0);
            $this->assertEmpty($this->tasks);
        }
        DB::transaction(fn()=>$outbox->record('unknown','fails',[]));
        $job=CloudTaskEvent::sole();
        $this->assertSame(5,config('cloud_events.max_attempts'));
        for ($i=1;$i<5;$i++) $this->deliver($job)->assertServiceUnavailable();
        $this->deliver($job)->assertNoContent();
        $this->assertSame('failed',$job->fresh()->state);
        $this->assertTrue($outbox->retry($job->id));
        $this->deliver($job)->assertNoContent();
        $this->assertSame(0,$job->fresh()->attempts);
        $this->assertSame(2,$job->fresh()->delivery);
    }

    private function deliver(CloudTaskEvent $job)
    {
        $previous = config('cloud_events.worker_only');
        config(['cloud_events.worker_only'=>true]);
        try {
            return $this->postJson('/api/internal/cloud-events',['id'=>$job->id,'delivery'=>$job->delivery],[
                'X-Aqer-Event-Signature'=>app(CloudTaskTransport::class)->signature($job->id,$job->delivery),
            ]);
        } finally {
            config(['cloud_events.worker_only'=>$previous]);
        }
    }

    private function provider(CloudRequest $request)
    {
        $url=parse_url($request->url());
        parse_str($url['query'] ?? '',$query);
        if ($url['host']==='metadata.google.internal') return Http::response(['access_token'=>'test-only','expires_in'=>1200]);
        if ($url['host']==='cloudtasks.googleapis.com') {
            $this->tasks[]=$request->data()['task'];
            return Http::response($this->dispatchUnavailable?[]:['name'=>'recorded'],$this->dispatchUnavailable?503:200);
        }
        if ($url['host']!=='storage.googleapis.com') throw new \LogicException('Unexpected provider.');
        if (isset($query['upload_id'])) {
            return $request->method()==='DELETE' ? Http::response('',499) : Http::response('',308,['Range'=>'bytes=0-255']);
        }
        if (($query['uploadType'] ?? null)==='resumable') {
            $this->assertSame('0',$query['ifGenerationMatch']);
            $id='synthetic_'.count($this->sessions);
            $this->sessions[$id]=['path'=>$request->data()['name'],'origin'=>$request->header('Origin')[0] ?? null];
            return Http::response('',200,['Location'=>'https://storage.googleapis.com/upload/storage/v1/b/aqer-unit-media/o?uploadType=resumable&upload_id='.$id]);
        }
        if (($query['uploadType'] ?? null)==='media') {
            $this->objects[$query['name']]=['bytes'=>$request->body(),'mime'=>$request->header('Content-Type')[0],'generation'=>'165'];
            return Http::response([],200);
        }
        $path=rawurldecode(basename($url['path']));
        $object=$this->objects[$path] ?? null;
        if (!$object) return Http::response('',404);
        if ($request->method()==='DELETE') {
            $this->assertSame($object['generation'],$query['ifGenerationMatch']);
            unset($this->objects[$path]);
            return Http::response('',204);
        }
        if (($query['alt'] ?? null)==='media') {
            $this->assertSame($object['generation'],$query['ifGenerationMatch']);
            return Http::response($this->storageUnavailable?'':$object['bytes'],$this->storageUnavailable?503:200);
        }
        return Http::response(['name'=>$path,'generation'=>$object['generation'],'size'=>(string)strlen($object['bytes']),'contentType'=>$object['mime']]);
    }

    private function finishAtProvider(ListingMediaUpload $upload, string $bytes, string $mime): void
    {
        $this->objects['private/'.$upload->stagingPath()]=['bytes'=>$bytes,'mime'=>$mime,'generation'=>'166'];
    }

    private function jpeg(): string
    {
        $image=imagecreatetruecolor(120,60);
        ob_start();
        imagejpeg($image);
        imagedestroy($image);
        return ob_get_clean();
    }

    private function declaration(string $bytes): array
    {
        return ['mime'=>'image/jpeg','size'=>strlen($bytes),'sha256'=>hash('sha256',$bytes)];
    }

    private function draft(array $headers, int $count): array
    {
        $path='/api/listing-editor-drafts/'.Str::uuid();
        $keys=array_map(fn()=>(string)Str::uuid(),range(1,$count));
        $payload=['checkpoint_key'=>(string)Str::uuid(),'media_version'=>1,'type'=>'shop','image_order'=>$keys,
            'fields'=>['title'=>'تبقى الحقول عند تعثر الصورة']];
        $this->putJson($path,['payload'=>$payload,'expected_revision'=>0],$headers)->assertOk()->assertJsonPath('data.direct_uploads',true);
        return [$path,$keys,$payload];
    }

    private function actor(string $name): array
    {
        $actor=User::create(['name'=>'وسائط اختبار','email'=>$name.'@media.example.test','phone'=>'+96777'.substr((string)crc32($name),0,7),
            'password'=>Hash::make('fixture-pass'),'phone_verified_at'=>now(),'profile_completed_at'=>now(),
            'identity_policy_version'=>2,'account_status'=>'active']);
        $actor->roles()->sync([Role::where('key','registered_user')->firstOrFail()->id=>['created_at'=>now()]]);
        AccountVerificationProfile::create(['user_id'=>$actor->id,'type'=>'broker','status'=>'approved','submitted_at'=>now(),'reviewed_at'=>now()]);
        $token='cloud_media_fixture_'.$name;
        $actor->apiTokens()->create(['name'=>'test','token_hash'=>hash('sha256',$token),'token_prefix'=>substr($token,0,12),'expires_at'=>now()->addHour()]);
        return [$actor,['Authorization'=>'Bearer '.$token,'Accept'=>'application/json']];
    }
}
