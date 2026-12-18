<?php

namespace Tests\Feature;

use App\Models\AccountVerificationProfile;
use App\Models\ListingEditorDraft;
use App\Models\ListingMediaUpload;
use App\Models\Property;
use App\Models\PropertyPayment;
use App\Models\User;
use App\Models\VerificationChallenge;
use App\Services\AccountErasureService;
use App\Services\ApiTokenService;
use App\Services\CloudAssetStorageService;
use App\Services\CloudEventOutbox;
use App\Services\DeadlineReminderService;
use App\Services\ListingImageService;
use App\Services\ListingMediaIntake;
use App\Services\PrivacyRetention;
use App\Services\PropertySemanticIndex;
use App\Services\SupportTaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

class AccountErasureLaunchTest extends TestCase
{
    use RefreshDatabase;

    public function test_service_erases_identity_archives_listing_and_removes_verification_files(): void
    {
        Storage::fake('local');
        $user=$this->user();

        $profile=AccountVerificationProfile::query()->create([
            'user_id'=>$user->id,
            'type'=>AccountVerificationProfile::TYPE_OWNER,
            'status'=>AccountVerificationProfile::STATUS_APPROVED,
            'details'=>['identity'=>'sensitive'],
            'submitted_at'=>now(),
            'reviewed_at'=>now(),
        ]);
        $path='account_verification/'.$user->id.'/identity.jpg';
        Storage::disk('local')->put($path,'private');
        $profile->documents()->create([
            'kind'=>'identity_document',
            'path'=>$path,
            'original_name'=>'id.jpg',
            'mime_type'=>'image/jpeg',
            'size_bytes'=>7,
        ]);

        $property=$this->property($user);
        $oldEmail=$user->email;
        $oldPhone=$user->phone;

        $request=Request::create('/api/account','DELETE');
        $result=app(AccountErasureService::class)->erase($user,$request);

        $fresh=$user->fresh();
        $this->assertTrue($result['account_deleted']);
        $this->assertTrue(Str::isUuid($result['receipt_reference']));
        $this->assertSame($result['receipt_reference'], app(AccountErasureService::class)->erase($user, $request)['receipt_reference']);
        $this->assertSame(User::STATUS_DELETED,$fresh->account_status);
        $this->assertSame('مستخدم محذوف',$fresh->name);
        $this->assertNull($fresh->phone);
        $this->assertNull($fresh->phone_verified_at);
        $this->assertNull($fresh->email_verified_at);
        $this->assertStringEndsWith('@deleted.invalid',$fresh->email);
        $this->assertNotSame($oldEmail,$fresh->email);
        $this->assertFalse(User::query()->where('email',$oldEmail)->exists());
        $this->assertFalse(User::query()->where('phone',$oldPhone)->exists());
        $this->assertFalse(Storage::disk('local')->exists($path));
        $this->assertDatabaseMissing('account_verification_profiles',['user_id'=>$user->id]);

        $archived=$property->fresh();
        $this->assertSame('archived',$archived->status);
        $this->assertNull($archived->contact_phone);
        $this->assertNull($archived->contact_whatsapp);
        $this->assertDatabaseHas('audit_logs',[
            'actor_user_id'=>$user->id,
            'action'=>'account.erased',
            'actor_name_snapshot'=>'مستخدم محذوف',
        ]);
    }

    public function test_external_web_flow_requires_verified_session_and_deletes_account(): void
    {
        Storage::fake('local');
        $user=$this->user();

        $this->get('/account-deletion')
            ->assertOk()
            ->assertSee('عقاري | Aqari')
            ->assertSee('حذف الحساب والبيانات');

        $this->post('/account-deletion/start',['login'=>$user->phone])
            ->assertRedirect()
            ->assertSessionHas('account_deletion_user_id',$user->id)
            ->assertSessionHas('account_deletion_started',true);

        $challenge=VerificationChallenge::query()
            ->where('user_id',$user->id)
            ->where('purpose',VerificationChallenge::PURPOSE_ACCOUNT_DELETION)
            ->latest('id')->firstOrFail();
        $challenge->forceFill(['code_hash'=>Hash::make('123456')])->save();

        $this->post('/account-deletion/verify', ['code'=>'123456'])->assertRedirect('/account-deletion');
        $this->get('/account-deletion')->assertOk()->assertSee('وضعك المالي قبل الحذف');
        $this->assertSame(User::STATUS_ACTIVE, $user->fresh()->account_status);

        $this->post('/account-deletion/confirm',[
            'confirm_phrase'=>'حذف حسابي نهائيًا',
        ])->assertRedirect('/account-deletion');

        $this->assertSame(User::STATUS_DELETED,$user->fresh()->account_status);
        $this->get('/account-deletion')
            ->assertOk()
            ->assertSee('تم حذف الحساب ومسح بيانات الهوية الشخصية')
            ->assertSee(DB::table('account_erasure_receipts')->where('user_id', $user->id)->value('id'));
    }

    public function test_erasure_deletes_unused_draft_media_but_preserves_listing_and_other_account_references(): void
    {
        Storage::fake('local');
        $user = $this->user();
        $other = $this->user(['email'=>'other-erasure@example.invalid', 'phone'=>'+967711223345']);
        $token = app(ApiTokenService::class)->issue($user, request())['plain_text_token'];
        $unused = 'editor-drafts/'.$user->id.'/checkpoint/unused.jpg';
        $retained = 'editor-drafts/'.$user->id.'/checkpoint/retained.jpg';
        $foreign = 'editor-drafts/'.$other->id.'/checkpoint/foreign.jpg';
        $this->draft($user, [$unused, $retained]);
        $otherDraft = $this->draft($other, [$foreign]);
        $property = $this->property($user);
        $image = $property->images()->create(['path'=>$retained, 'sort_order'=>0]);
        $images = app(ListingImageService::class);
        foreach ([$unused, $retained, $foreign] as $path) {
            Storage::disk('local')->put($path, 'private original');
            foreach (array_keys(config('listing_media.variants')) as $variant) {
                Storage::disk('local')->put($images->variantPath($path, $variant), 'safe JPEG');
            }
        }

        $this->withToken($token)->deleteJson('/api/account', ['confirm_phrase'=>'حذف حسابي نهائيًا'])
            ->assertOk()->assertJsonPath('data.account_deleted', true)->assertJsonPath('data.access_revoked', true);
        $this->assertDatabaseMissing('listing_editor_drafts', ['user_id'=>$user->id]);
        $this->assertDatabaseHas('listing_editor_drafts', ['id'=>$otherDraft->id]);
        $this->assertDatabaseHas('property_images', ['id'=>$image->id, 'path'=>$retained]);
        $this->assertSame('archived', $property->fresh()->status);
        Storage::disk('local')->assertMissing($unused);
        Storage::disk('local')->assertExists([$retained, $foreign]);
        foreach (array_keys(config('listing_media.variants')) as $variant) {
            Storage::disk('local')->assertMissing($images->variantPath($unused, $variant));
            Storage::disk('local')->assertExists([$images->variantPath($retained, $variant), $images->variantPath($foreign, $variant)]);
        }
        $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_remote_cleanup_failure_rolls_back_erasure_and_preserves_paths_for_an_idempotent_retry(): void
    {
        $user = $this->user();
        $token = app(ApiTokenService::class)->issue($user, request())['plain_text_token'];
        $draft = $this->draft($user, ['editor-drafts/'.$user->id.'/checkpoint/retry.jpg']);
        $property = $this->property($user);
        config(['services.supabase_storage.enabled'=>true, 'services.supabase_storage.url'=>'https://fixture.supabase.co',
            'services.supabase_storage.bucket'=>'fixture', 'services.supabase_storage.server_key'=>'sb_secret_synthetic_only']);
        Http::preventStrayRequests();
        $fail = true;
        Http::fake(['https://fixture.supabase.co/storage/v1/object/fixture'=>function () use (&$fail) {
            return Http::response($fail ? ['message'=>'synthetic unavailable'] : [], $fail ? 503 : 200);
        }]);

        try {
            app(AccountErasureService::class)->erase($user, Request::create('/api/account', 'DELETE'));
            $this->fail('Storage failure must not produce an erasure receipt.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('HTTP 503', $error->getMessage());
        }
        $this->assertSame(User::STATUS_ACTIVE, $user->fresh()->account_status);
        $this->assertSame('published', $property->fresh()->status);
        $this->assertDatabaseHas('listing_editor_drafts', ['id'=>$draft->id]);
        $this->assertSame(1, $user->apiTokens()->count());
        $this->withToken($token)->getJson('/api/auth/me')->assertOk();

        $fail = false;
        $result = app(AccountErasureService::class)->erase($user->fresh(), Request::create('/api/account', 'DELETE'));
        $this->assertTrue($result['account_deleted']);
        $this->assertSame(User::STATUS_DELETED, $user->fresh()->account_status);
        $this->assertDatabaseMissing('listing_editor_drafts', ['id'=>$draft->id]);
        $this->assertSame(0, $user->apiTokens()->count());
    }

    public function test_inconsistent_draft_owner_never_deletes_a_foreign_object_or_confirms_erasure(): void
    {
        Storage::fake('local');
        $user = $this->user();
        $foreign = 'editor-drafts/999/checkpoint/foreign.jpg';
        Storage::disk('local')->put($foreign, 'private other account');
        $draft = $this->draft($user, [$foreign]);

        try {
            app(AccountErasureService::class)->erase($user, Request::create('/api/account', 'DELETE'));
            $this->fail('An inconsistent owner must require investigation.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('ownership is inconsistent', $error->getMessage());
        }
        Storage::disk('local')->assertExists($foreign);
        $this->assertSame(User::STATUS_ACTIVE, $user->fresh()->account_status);
        $this->assertDatabaseHas('listing_editor_drafts', ['id'=>$draft->id]);
    }

    public function test_external_start_does_not_reveal_whether_account_exists(): void
    {
        $this->post('/account-deletion/start',['login'=>'+967799999999'])
            ->assertRedirect()
            ->assertSessionHas('account_deletion_started',true)
            ->assertSessionMissing('account_deletion_user_id');

        $this->post('/account-deletion/verify', ['code'=>'123456'])->assertSessionHasErrors('code');
        $this->post('/account-deletion/confirm', ['confirm_phrase'=>'حذف حسابي نهائيًا'])->assertSessionHasErrors('code');
    }

    public function test_suspended_owner_can_confirm_from_public_web_with_a_verified_channel(): void
    {
        $user=$this->user(['account_status'=>User::STATUS_SUSPENDED]);
        $this->post('/account-deletion/start',['login'=>$user->phone])->assertRedirect();
        VerificationChallenge::where('user_id',$user->id)->latest('id')->firstOrFail()
            ->forceFill(['code_hash'=>Hash::make('123456')])->save();

        $this->post('/account-deletion/verify', ['code'=>'123456'])->assertRedirect('/account-deletion');
        $this->post('/account-deletion/confirm', ['confirm_phrase'=>'حذف حسابي نهائيًا'])->assertRedirect('/account-deletion');
        $this->assertSame(User::STATUS_DELETED,$user->fresh()->account_status);
    }

    public function test_financial_overview_is_private_and_erasure_preserves_partial_disputed_and_reviewing_balances(): void
    {
        $user = $this->user();
        $other = $this->user(['email'=>'other-finance@example.invalid', 'phone'=>'+967711223345']);
        $property = $this->property($user);
        $term = $this->receivable($property, $user, $other, 'DUE-LOCAL', 'YER', 450, 150, 'open');
        $usd = $this->receivable($property, $user, $other, 'DUE-USD', 'USD', 40, 10, 'disputed');
        $this->receivable($property, $user, $other, 'DUE-LATE', 'YER', 20, 0, 'overdue');
        $this->receivable($property, $other, $user, 'DUE-OTHER', 'USD', 100, 0, 'open', explicitDebtor: true);
        $review = DB::table('property_payments')->insertGetId([
            'reference'=>'PAY-REVIEW', 'deal_financial_term_id'=>$term, 'property_id'=>$property->id,
            'payer_user_id'=>$user->id, 'advertiser_user_id'=>$user->id, 'mode'=>'platform_receivable',
            'status'=>'proof_submitted', 'required_amount'=>30, 'currency'=>'YER', 'proof_path'=>'financial/private/synthetic.jpg',
        ]);
        $payout = DB::table('property_payouts')->insertGetId([
            'reference'=>'PAYOUT-TEST', 'deal_financial_term_id'=>$usd, 'advertiser_user_id'=>$user->id,
            'status'=>'pending', 'amount'=>200, 'currency'=>'USD',
        ]);
        DB::table('ugc_policy_acceptances')->insert([
            'user_id'=>$user->id, 'policy_id'=>str_repeat('a', 64), 'policy'=>json_encode(['kind'=>'registration_terms']),
            'approval_reference'=>'synthetic', 'accepted_at'=>now(),
        ]);
        $this->getJson('/api/account/deletion-overview')->assertUnauthorized();
        $this->get('/account-deletion')->assertOk()->assertDontSee('DUE-USD');

        $token = app(ApiTokenService::class)->issue($user, request())['plain_text_token'];
        $this->withToken($token)->getJson('/api/account/deletion-overview?user_id='.$other->id)
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.outstanding_by_currency.YER', 320)
            ->assertJsonPath('data.outstanding_by_currency.USD', 30)
            ->assertJsonPath('data.pending_payouts_by_currency.USD', 200)
            ->assertJsonPath('data.receivables.0.reference', 'DUE-LOCAL')
            ->assertJsonPath('data.receivables.0.proof_under_review', true)
            ->assertJsonPath('data.receivables.1.status', 'disputed')
            ->assertJsonCount(3, 'data.receivables')->assertDontSee('DUE-OTHER')->assertDontSee('financial/private');

        $this->withToken($token)->deleteJson('/api/account', ['confirm_phrase'=>'حذف حسابي نهائيًا'])
            ->assertOk()->assertJsonPath('data.account_deleted', true)->assertJsonStructure(['data'=>['receipt_reference']]);
        $this->withToken($token)->getJson('/api/account/deletion-overview')->assertUnauthorized();

        $this->assertDatabaseHas('property_platform_receivables', ['reference'=>'DUE-LOCAL','amount_paid'=>150,'status'=>'open']);
        $this->assertDatabaseHas('property_platform_receivables', ['reference'=>'DUE-USD','amount_paid'=>10,'status'=>'disputed']);
        $this->assertDatabaseHas('property_payments', ['id'=>$review,'status'=>'proof_submitted']);
        $this->assertDatabaseHas('property_payouts', ['id'=>$payout,'status'=>'pending']);
        $this->assertDatabaseHas('ugc_policy_acceptances', ['user_id'=>$user->id]);

        app(DeadlineReminderService::class)->receivables();
        $this->assertDatabaseMissing('user_notifications', ['user_id'=>$user->id]);

        $reviewer = $this->user(['email'=>'reviewer-finance@example.invalid', 'phone'=>'+967711223346', 'is_platform_owner'=>true]);
        $payment = PropertyPayment::query()->findOrFail($review);
        app(SupportTaskService::class)->projectPayment($payment);
        $reviewerToken = app(ApiTokenService::class)->issue($reviewer, request())['plain_text_token'];
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->withToken($reviewerToken)->postJson('/api/admin/finance/payments/'.$review.'/review', ['decision'=>'confirm'])
                ->assertOk()->assertJsonPath('data.status', 'confirmed');
        }
        $this->assertDatabaseHas('property_platform_receivables', ['reference'=>'DUE-LOCAL','amount_paid'=>180]);
        $this->assertDatabaseCount('property_payment_allocations', 1);
        $this->assertDatabaseMissing('user_notifications', ['user_id'=>$user->id]);
        $this->assertSame(User::STATUS_DELETED, $user->fresh()->account_status);
    }

    private function receivable(Property $property, User $debtor, User $other, string $reference, string $currency,
        int $total, int $paid, string $status, bool $explicitDebtor = false): int
    {
        $advertiser = $explicitDebtor ? $other : $debtor;
        $buyer = $explicitDebtor ? $debtor : $other;
        $term = DB::table('property_deal_financial_terms')->insertGetId([
            'property_id'=>$property->id,'buyer_user_id'=>$buyer->id,'advertiser_user_id'=>$advertiser->id,
            'transaction_type'=>'sale','advertiser_type'=>'broker','sai_payer'=>'buyer','currency'=>$currency,
            'base_amount'=>100000,'sai_total_amount'=>1000,'platform_share_amount'=>$total,'advertiser_sai_share_amount'=>900,
        ]);
        DB::table('property_platform_receivables')->insert([
            'reference'=>$reference,'deal_financial_term_id'=>$term,'property_id'=>$property->id,
            'advertiser_user_id'=>$advertiser->id,'debtor_user_id'=>$explicitDebtor ? $debtor->id : null,
            'debtor_role'=>$explicitDebtor ? 'buyer' : null,'currency'=>$currency,'amount_total'=>$total,'amount_paid'=>$paid,
            'status'=>$status,'confirmed_direct_at'=>now()->subDays(2),'due_at'=>now()->subDay(),
        ]);

        return $term;
    }

    public function test_erasure_fences_pending_uploads_and_semantic_jobs_and_can_verify_a_restored_ledger(): void
    {
        $user=$this->user();
        $property=$this->property($user);
        $draft=$this->draft($user, ['editor-drafts/'.$user->id.'/checkpoint/unused.jpg']);
        $upload=ListingMediaUpload::create([
            'id'=>(string) Str::uuid(), 'draft_id'=>$draft->id, 'actor_id'=>$user->id,
            'image_key'=>(string) Str::uuid(), 'sha256'=>str_repeat('a',64), 'size'=>10,
            'mime'=>'image/jpeg', 'state'=>'received', 'expires_at'=>now()->addHour(),
        ]);
        $outbox=app(CloudEventOutbox::class);
        $prepare=$outbox->record('media.prepare',$upload->id,['upload_id'=>$upload->id],immediate:false);
        $revision=(string) Str::uuid();
        DB::table('property_search_embeddings')->insert([
            'property_id'=>$property->id,'revision'=>$revision,'model'=>'fixture','fingerprint'=>str_repeat('b',64),'updated_at'=>now(),
        ]);
        $index=$outbox->record(PropertySemanticIndex::REFRESH,$revision,
            ['property_id'=>$property->id,'revision'=>$revision],immediate:false);
        $this->get('/l/properties/'.$property->id)->assertOk()->assertHeader('Cache-Control','no-store, private');
        $this->partialMock(CloudAssetStorageService::class)
            ->shouldReceive('clearListingIntake')->once()->with($upload->stagingPath(),null);

        app(AccountErasureService::class)->erase($user,Request::create('/api/account','DELETE'));
        $this->get('/l/properties/'.$property->id)->assertNotFound();
        $this->assertDatabaseMissing('property_search_embeddings',['property_id'=>$property->id]);
        foreach ([$prepare,$index] as $id) {
            $this->assertDatabaseHas('cloud_task_events',['id'=>$id,'state'=>'done','last_failure'=>'cancelled']);
        }
        $this->assertDatabaseHas('cloud_task_events',['kind'=>'media.cleanup','state'=>'pending']);
        $this->assertDatabaseHas('listing_media_uploads',['id'=>$upload->id,'state'=>'cancelled']);
        app(ListingMediaIntake::class)->prepare($upload->id);
        app(ListingMediaIntake::class)->cleanup($upload->id);
        $this->assertDatabaseMissing('listing_media_uploads',['id'=>$upload->id]);

        $receipt=DB::table('account_erasure_receipts')->where('user_id',$user->id)->value('id');
        $manifest=tempnam(sys_get_temp_dir(),'aqari-restore-');
        try {
            file_put_contents($manifest,json_encode([$receipt]));
            $this->artisan('privacy:verify-restored-erasure',['receipt-file'=>$manifest])->assertSuccessful();
            file_put_contents($manifest,json_encode([$receipt,(string) Str::uuid()]));
            $this->artisan('privacy:verify-restored-erasure',['receipt-file'=>$manifest])->assertFailed();
        } finally {
            unlink($manifest);
        }
    }

    public function test_document_hold_takes_priority_and_no_retention_period_is_inferred(): void
    {
        Storage::fake('local');
        $user=$this->user();
        $profile=AccountVerificationProfile::create([
            'user_id'=>$user->id, 'type'=>AccountVerificationProfile::TYPE_OWNER,
            'status'=>AccountVerificationProfile::STATUS_APPROVED, 'submitted_at'=>now(),
        ]);
        $path='account_verification/'.$user->id.'/held.jpg';
        Storage::disk('local')->put($path,'synthetic');
        $profile->documents()->create([
            'kind'=>'identity_document','path'=>$path,'original_name'=>'fixture.jpg','mime_type'=>'image/jpeg','size_bytes'=>9,
        ]);
        $retention=app(PrivacyRetention::class);
        $this->assertSame('awaiting_policy',$retention->disposition('R06',$user->id,now())['status']);
        config(['privacy_retention.approval_reference'=>'fixture', 'privacy_retention.rules'=>'{"R06":{"days":7}}']);
        $this->assertSame('eligible_for_review',$retention->disposition('R06',$user->id,now()->subDays(8))['status']);
        DB::table('privacy_retention_holds')->insert([
            'category'=>'R14','user_id'=>$user->id,'authority_reference'=>'fixture','placed_at'=>now(),
        ]);
        $this->assertSame('held',$retention->disposition('R06',$user->id,now()->subDays(8))['status']);
        $receipt=app(AccountErasureService::class)->erase($user,Request::create('/api/account','DELETE'));
        $this->assertTrue($receipt['verification_documents_held']);
        Storage::disk('local')->assertExists($path);
        $this->assertDatabaseHas('account_verification_profiles',['id'=>$profile->id]);
    }

    public function test_staff_account_cannot_use_consumer_erasure_path(): void
    {
        Storage::fake('local');
        $user=$this->user();
        $roleId=(int) DB::table('roles')->where('key','support_agent')->value('id');
        $this->assertGreaterThan(0,$roleId);
        DB::table('user_role')->insert([
            'user_id'=>$user->id,
            'role_id'=>$roleId,
            'assigned_by_user_id'=>null,
            'created_at'=>now(),
        ]);

        $this->expectException(ConflictHttpException::class);
        app(AccountErasureService::class)->erase(
            $user->fresh('roles'),
            Request::create('/api/account','DELETE'),
        );
    }

    public function test_platform_owner_cannot_be_erased(): void
    {
        Storage::fake('local');
        $user=$this->user(['is_platform_owner'=>true]);

        $this->expectException(ConflictHttpException::class);
        app(AccountErasureService::class)->erase(
            $user,
            Request::create('/api/account','DELETE'),
        );
    }

    private function user(array $overrides=[]): User
    {
        return User::query()->create(array_merge([
            'name'=>'مستخدم اختبار الحذف',
            'email'=>'erase-me@example.test',
            'phone'=>'+967711223344',
            'phone_verified_at'=>now(),
            'email_verified_at'=>now(),
            'password'=>Hash::make('StrongPass123!'),
            'account_type'=>User::ACCOUNT_TYPE_REGULAR,
            'account_status'=>User::STATUS_ACTIVE,
            'profile_completed_at'=>now(),
        ],$overrides));
    }

    private function draft(User $user, array $paths): ListingEditorDraft
    {
        return ListingEditorDraft::create([
            'user_id'=>$user->id, 'client_key'=>(string) Str::uuid(), 'revision'=>1,
            'payload'=>['fields'=>['title'=>'Synthetic unsubmitted media']],
            'images'=>array_combine(array_map(fn () => (string) Str::uuid(), $paths), $paths),
        ]);
    }

    private function property(User $user): Property
    {
        return Property::query()->create([
            'user_id'=>$user->id,
            'title'=>'عقار سيؤرشف',
            'description'=>'وصف للاختبار',
            'purpose'=>'sale',
            'type'=>'apartment',
            'price'=>30000000,
            'currency'=>'YER',
            'latitude'=>15.3694,
            'longitude'=>44.1910,
            'address'=>'صنعاء',
            'status'=>'published',
            'review_status'=>'approved',
            'availability_status'=>'available',
            'published_at'=>now(),
            'contact_phone'=>'711223344',
            'contact_whatsapp'=>'711223344',
            'ownership_document_type'=>'purchase_deed',
            'document_owner_name'=>'اسم حساس',
            'owner_relationship_type'=>'owner',
        ]);
    }
}
