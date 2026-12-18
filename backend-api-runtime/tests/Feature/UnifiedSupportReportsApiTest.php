<?php

namespace Tests\Feature;

use App\Models\ConversationReport;
use App\Models\ListingComment;
use App\Models\ModerationEnforcementSanction;
use App\Models\ModerationViolation;
use App\Models\Permission;
use App\Models\Property;
use App\Models\Role;
use App\Models\SupportCase;
use App\Models\SupportModerationAction;
use App\Models\SupportReportGroup;
use App\Models\SupportTask;
use App\Models\SupportTaskEvent;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\ApiTokenService;
use App\Services\ContentModeration\EnforcementPolicy;
use App\Services\ContentModeration\PenaltyEnforcement;
use App\Services\SupportReportGroups;
use App\Services\UserNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\SyntheticGeminiAccess;
use Tests\TestCase;

class UnifiedSupportReportsApiTest extends TestCase
{
    use SyntheticGeminiAccess;
    use RefreshDatabase;

    public function test_image_report_binds_one_visible_photo_and_hides_all_its_public_variants(): void
    {
        Storage::fake('local');
        config(['ugc_policy.immediate_review_reasons' => ['child_safety']]);
        [$owner, $ownerHeaders] = $this->account();
        [, $reporter] = $this->account();
        [, $reviewer] = $this->account('support_agent');
        [, $otherStaff] = $this->account('support_agent');
        [, $manager] = $this->account('super_admin');
        $listing = $this->listing($owner);
        $images = app(\App\Services\ListingImageService::class);
        $path = $images->store(UploadedFile::fake()->image('fixture.png'), 'listing-originals/'.$listing->id);
        $photo = $listing->images()->create(['path' => $path, 'is_primary' => true]);
        $otherPath = $images->store(UploadedFile::fake()->image('fixture-other.png', 201, 205), 'listing-originals/'.$listing->id);
        $another = $listing->images()->create(['path' => $otherPath, 'sort_order' => 1]);
        $body = [
            'target_type' => 'listing_image', 'target_id' => $photo->id, 'property_id' => $listing->id,
            'reason' => 'child_safety', 'details' => 'بلاغ اصطناعي لاختبار نطاق الصورة.',
        ];
        $this->postJson('/api/reports', array_replace($body, ['property_id' => $listing->id + 99]), $reporter)
            ->assertNotFound();
        $received = $this->postJson('/api/reports', $body, $reporter)->assertCreated()->assertJsonMissingPath('data');
        $case = SupportCase::query()->where('target_type', 'listing_image')->sole();
        $received->assertJsonPath('reference', $case->reference);
        $this->postJson('/api/reports', $body, $reporter)->assertConflict()->assertJsonPath('reference', $case->reference);
        $task = SupportTask::query()->where('source_type', 'report')->sole();
        $this->assertSame('urgent', $task->priority);
        $base = "/api/admin/workspace/tasks/{$task->id}";
        $evidence = "$base/reports/{$case->id}/listing";
        $photoUrl = "$evidence/photos/{$photo->id}";
        $this->getJson($photoUrl, $reporter)->assertForbidden();
        $this->postJson("$base/claim", [], $reviewer)->assertOk();
        $this->getJson("$base/reports?type=listing", $reviewer)->assertOk()
            ->assertJsonPath('data.reports.0.image_id', $photo->id);
        $this->getJson($evidence, $reviewer)->assertOk()->assertJsonCount(1, 'data.images');
        $this->get($photoUrl, $reviewer)->assertOk();
        $this->getJson("$evidence/photos/{$another->id}", $reviewer)->assertNotFound();
        $this->getJson($photoUrl, $otherStaff)->assertConflict();
        $decision = ['action' => 'hide_image', 'case_id' => $case->id,
            'reason' => 'قرار على الصورة المحددة', 'client_key' => (string) Str::uuid()];
        $publicPhoto = "/api/property-media/{$photo->id}";
        $etag = $this->get("$publicPhoto?variant=card")->assertOk()->headers->get('ETag');
        $this->postJson("$base/report-decision", $decision, $reviewer)->assertOk();
        $this->postJson("$base/report-decision", $decision, $reviewer)->assertOk();
        $this->getJson("/api/properties/{$listing->id}")->assertOk()
            ->assertJsonCount(1, 'data.images')->assertJsonPath('data.images.0.id', $another->id);
        foreach (array_keys(config('listing_media.variants')) as $variant) {
            $this->get("$publicPhoto?variant=$variant", ['If-None-Match' => $etag])->assertNotFound();
        }
        $this->get($photoUrl, $reviewer)->assertOk();
        $action = SupportModerationAction::query()->where('scope', 'image')->sole();
        $notice = "/api/support/moderation/{$action->id}";
        $appealBody = ['body' => 'سبب اعتراض اصطناعي على الإخفاء.'];
        config(['ugc_policy.appeal_window_hours' => null]);
        $this->postJson("$notice/appeal", $appealBody, $ownerHeaders)->assertConflict();
        config(['ugc_policy.appeal_window_hours' => 1]);
        $this->postJson("$notice/appeal", $appealBody, $reporter)->assertNotFound();
        $this->getJson($notice, $ownerHeaders)->assertOk()->assertJsonPath('data.can_request_review', true);
        $this->postJson("$notice/appeal", $appealBody, $ownerHeaders)->assertOk();
        $appeal = SupportCase::query()->where('target_type', 'moderation_appeal')->sole();
        $this->postJson("$notice/appeal", $appealBody, $ownerHeaders)->assertOk()->assertJsonPath('data.reference', $appeal->reference);
        $appealTask = SupportTask::query()->where('source_type', 'support_ticket')->where('source_id', $appeal->id)->sole();
        $appealRoute = "/api/admin/support/cases/{$appeal->id}/moderation-appeal";
        $outcome = ['decision' => 'lift', 'reason' => 'رفع بعد المراجعة المستقلة', 'client_key' => (string) Str::uuid()];
        $this->postJson("/api/admin/workspace/tasks/{$appealTask->id}/claim", [], $reviewer)->assertOk();
        $this->postJson($appealRoute, $outcome, $reviewer)->assertForbidden();
        $this->postJson("/api/admin/workspace/tasks/{$appealTask->id}/release", [], $manager)->assertOk();
        $this->postJson("/api/admin/workspace/tasks/{$appealTask->id}/claim", [], $otherStaff)->assertOk();
        $this->postJson($appealRoute, $outcome, $otherStaff)->assertOk();
        $this->getJson($notice, $ownerHeaders)->assertOk()->assertJsonPath('data.appeal.decision', 'lift');
        $this->get($publicPhoto)->assertOk();
        $violation = ModerationViolation::query()->sole();
        $this->assertEquals($appeal->id, $violation->appeal_case_id);
        $this->assertNotNull($violation->voided_at);
        $this->assertSame('appeal_accepted', $violation->void_reason);
    }

    public function test_video_report_scopes_evidence_and_a_revocable_native_grant_to_the_assigned_reviewer(): void
    {
        config(['listing_video.playback'=>true, 'ugc_policy.appeal_window_hours'=>1, 'ugc_policy.immediate_review_reasons'=>['child_safety']]);
        [$owner, $ownerHeaders] = $this->account();
        [, $reporter] = $this->account();
        [$reviewer, $staff] = $this->account('support_agent');
        [, $otherStaff] = $this->account('support_agent');
        $listing = $this->listing($owner);
        $draft = \App\Models\ListingEditorDraft::create([
            'user_id'=>$owner->id, 'client_key'=>(string) Str::uuid(), 'property_id'=>$listing->id,
            'revision'=>1, 'payload'=>[], 'images'=>[],
        ]);
        $video = \App\Models\ListingVideo::create([
            'draft_id'=>$draft->id, 'actor_id'=>$owner->id, 'property_id'=>$listing->id,
            'file_key'=>(string) Str::uuid(), 'bytes'=>4096, 'declared_duration_ms'=>2000,
            'duration_ms'=>2000, 'sha256'=>str_repeat('a', 64), 'mime'=>'video/mp4',
            'state'=>'ready', 'review'=>'approved', 'attempt'=>1, 'expires_at'=>now()->addDay(),
            'renditions'=>['economy'=>['bytes'=>128]],
        ]);
        $public = "/api/listing-videos/$video->id/economy";
        $this->call('HEAD', $public)->assertOk()->assertHeader('Accept-Ranges', 'bytes');
        $this->getJson("/api/properties/$listing->id")->assertJsonPath('data.video.id', $video->id);
        $body = array_replace($this->reportBody('listing_video', $listing->id), ['video_id'=>$video->id, 'reason'=>'child_safety']);
        $this->postJson('/api/reports', array_replace($body, ['video_id'=>(string) Str::uuid()]), $reporter)->assertNotFound();
        $this->postJson('/api/reports', $body, $reporter)->assertCreated();
        $case = SupportCase::query()->where('target_type', 'listing_video')->sole();
        $task = SupportTask::query()->where('source_type', 'report')->sole();
        $base = "/api/admin/workspace/tasks/$task->id";
        $evidence = "$base/reports/$case->id/listing/video";
        $this->get("$evidence/economy")->assertNotFound();
        $this->postJson("$base/claim", [], $staff)->assertOk();
        $this->getJson("$base/reports?type=listing", $staff)->assertOk()
            ->assertJsonPath('data.reports.0.video_id', $video->id)
            ->assertJsonPath('data.reports.0.can_confirm_violation', true);
        $this->postJson("$base/report-decision", $this->decision('confirm_violation', [
            'case_id' => $case->id, 'severity' => 'serious',
        ]), $staff)->assertOk();
        $this->assertDatabaseHas('moderation_violations', [
            'content_type' => 'video', 'content_id' => $video->id, 'severity' => 'serious',
        ]);
        $this->postJson("$evidence/preview-grant", [], $otherStaff)->assertConflict();
        $grant = $this->postJson("$evidence/preview-grant", [], $staff)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->json('data.cookie');
        $native = ['aqari_video_preview'=>$grant];
        $this->postJson("$base/report-decision", $this->decision('hide_video', ['case_id'=>$case->id]), $staff)->assertOk();
        $this->assertDatabaseCount('moderation_violations', 1);
        $this->call('HEAD', $public, [], $native)->assertNotFound();
        $this->getJson("/api/properties/$listing->id")->assertJsonMissingPath('data.video');
        $this->call('HEAD', "$evidence/economy", [], $native)->assertOk();
        $action = SupportModerationAction::query()->where('scope', 'video')->sole();
        $this->postJson("/api/support/moderation/$action->id/appeal", ['body'=>'طلب مراجعة الفيديو الاصطناعي المحجوب.'], $ownerHeaders)->assertOk();
        $appeal = SupportCase::query()->where('target_type', 'moderation_appeal')->sole();
        $appealTask = SupportTask::query()->where('source_type', 'support_ticket')->where('source_id', $appeal->id)->sole();
        $appealMedia = "/api/admin/workspace/tasks/$appealTask->id/reports/$case->id/listing/video";
        $appealCase = "/api/admin/support/cases/$appeal->id";
        $this->postJson("/api/admin/workspace/tasks/$appealTask->id/claim", [], $otherStaff)->assertOk();
        $this->getJson($appealCase, $otherStaff)->assertOk()->assertJsonPath('data.target_preview.video.id', $video->id);
        $this->postJson("$appealMedia/preview-grant", [], $staff)->assertNotFound();
        $secondGrant = $this->postJson("$appealMedia/preview-grant", [], $otherStaff)->assertOk()->json('data.cookie');
        $this->call('HEAD', "$appealMedia/economy", [], ['aqari_video_preview'=>$secondGrant])->assertOk();
        $this->postJson("$appealCase/moderation-appeal",
            ['decision'=>'uphold', 'reason'=>'قرار اعتراض مستقل بعد مشاهدة الدليل', 'client_key'=>(string) Str::uuid()],
            $otherStaff)->assertOk();
        $this->call('HEAD', "$appealMedia/economy", [], ['aqari_video_preview'=>$secondGrant])->assertNotFound();

        \App\Models\ApiToken::query()->where('user_id', $reviewer->id)->delete();
        $this->call('HEAD', "$evidence/economy", [], $native)->assertNotFound();
    }

    public function test_reporters_count_once_across_targets_and_contacts_only_appear_after_a_real_message(): void
    {
        Storage::fake('local');
        [$owner, $ownerHeaders] = $this->account();
        [$agent, $staff] = $this->account('support_agent');
        [, $otherStaff] = $this->account('support_agent');
        $listing = $this->listing($owner);
        [$reporter, $reporterHeaders] = $this->account();
        $this->post('/api/reports', [
            'target_type' => 'listing', 'target_id' => $listing->id, 'reason' => 'misleading',
            'details' => 'معلومات الإعلان غير صحيحة.', 'attachment' => UploadedFile::fake()->image('evidence.png'),
        ], $reporterHeaders + ['Accept' => 'application/json'])->assertCreated()->assertJsonMissingPath('data');
        $case = SupportCase::query()->where('requester_user_id', $reporter->id)->sole();
        $task = SupportTask::query()->where('source_type', 'report')->sole();
        $originalDueAt = $task->sla_due_at->toIso8601String();
        $this->assertSame('normal', $task->priority);
        $statusUrl = "/api/reports/$case->reference/status";
        $this->getJson($statusUrl, $reporterHeaders)->assertOk()->assertJsonPath('data.status', 'received')
            ->assertJsonMissingPath('data.target_id');
        $this->getJson($statusUrl, $ownerHeaders)->assertNotFound();
        $fileId = DB::table('support_case_files')->value('id');
        $this->report('advertiser', $owner->id, $reporterHeaders, 'abuse');
        $this->postJson('/api/reports', $this->reportBody('listing', $listing->id), $reporterHeaders)
            ->assertConflict()->assertJsonPath('code', 'report_already_received')->assertJsonMissingPath('data');
        $file = "/api/support/cases/{$case->id}/files/$fileId";
        $this->getJson($file, $reporterHeaders)->assertNotFound();
        $this->getJson("/api/support/cases/{$case->id}", $reporterHeaders)->assertNotFound();
        $this->getJson('/api/support/cases/mine', $reporterHeaders)->assertJsonCount(0, 'data');

        for ($i = 0; $i < 4; $i++) {
            [, $headers] = $this->account();
            $this->report('listing', $listing->id, $headers, 'abuse');
        }
        $this->getJson('/api/admin/workspace/tasks?type=report', $staff)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.priority', 'normal')->assertJsonPath('data.0.metadata.distinct_reporters', 5);
        [, $sixth] = $this->account();
        $this->report('advertiser', $owner->id, $sixth, 'abuse');
        $task->refresh();
        $this->assertSame('urgent', $task->priority);
        $this->assertSame('medium', $task->severity);
        $this->assertSame($originalDueAt, $task->sla_due_at->toIso8601String());
        $this->assertDatabaseCount('support_moderation_actions', 0);
        $base = "/api/admin/workspace/tasks/{$task->id}";
        $this->getJson("$base/reports", $staff)->assertConflict();
        $this->postJson("$base/claim", [], $staff)->assertOk();
        $this->getJson($statusUrl, $reporterHeaders)->assertOk()->assertJsonPath('data.status', 'in_review');
        $this->postJson("$base/claim", [], $otherStaff)->assertConflict();
        $this->getJson("$base/reports", $otherStaff)->assertConflict();
        $this->getJson('/api/admin/workspace/tasks?type=report&scope=received', $staff)->assertJsonCount(1, 'data');
        $listingTitle = $listing->title;
        $listing->forceFill(['title' => 'عنوان الإعلان الحالي'])->save();
        $group = $this->getJson("$base/reports", $staff)->assertOk()->assertJsonPath('data.target.id', $owner->id)
            ->assertJsonPath('data.distinct_reporters', 6)->assertJsonCount(7, 'data.reports');
        $uploadedReport = collect($group->json('data.reports'))->firstWhere('id', $case->id);
        $this->assertSame($fileId, $uploadedReport['files'][0]['id']);
        $this->getJson("$base/reports/{$case->id}/listing", $staff)->assertOk()->assertJsonPath('data.id', $listing->id)
            ->assertJsonPath('data.title', $listing->title)->assertJsonPath('data.historical_listing.title', $listingTitle);
        $this->getJson("/api/admin/support/cases/{$case->id}/files/$fileId", $staff)->assertOk();
        $this->getJson('/api/admin/workspace/support-messages', $staff)->assertJsonCount(0, 'data');
        $this->getJson('/api/support/cases/mine', $reporterHeaders)->assertJsonCount(0, 'data');
        $this->postJson("/api/admin/support/cases/{$case->id}/reply", ['body' => 'يجب مراسلة المبلّغ من المهمة.'], $staff)
            ->assertNotFound();

        $contact = ['body' => 'نحتاج توضيحًا عن الإعلان.', 'client_key' => (string) Str::uuid()];
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->postJson("$base/reports/{$case->id}/contact", $contact, $staff)
                ->assertOk()->assertJsonPath('data.case_id', $case->id);
        }
        $history = $this->getJson('/api/support/cases/mine', $reporterHeaders)->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.kind', 'support_ticket');
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D',
            $history->json('data.0.last_activity_at'),
        );
        $this->getJson("/api/support/cases/{$case->id}", $reporterHeaders)->assertOk()->assertJsonCount(2, 'data.messages');
        $this->getJson('/api/support/cases/mine', $ownerHeaders)->assertJsonCount(0, 'data');
        $this->getJson('/api/admin/workspace/support-messages', $staff)->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.customer_case_id', $case->id)->assertJsonPath('data.0.source_type', 'report_contact');
        $this->getJson('/api/admin/workspace/tasks?scope=received', $staff)->assertJsonCount(1, 'data');
        $this->assertDatabaseHas('user_notifications', ['type' => 'support_reply', 'entity_id' => $case->id, 'user_id' => $reporter->id]);
        $this->postJson("$base/report-decision", $this->decision('resolve'), $staff)->assertOk();
        $this->getJson($statusUrl, $reporterHeaders)->assertOk()->assertJsonPath('data.status', 'reviewed');
        $this->postJson("/api/support/cases/{$case->id}/messages", ['body' => 'هذا هو التوضيح المطلوب.'], $reporterHeaders)
            ->assertOk()->assertJsonPath('data.id', $case->id)->assertJsonCount(3, 'data.messages');
        $contactTask = SupportTask::query()->where('source_type', 'report_contact')->sole();
        $this->assertDatabaseHas('user_notifications', [
            'type' => 'support_requester_reply', 'entity_id' => $contactTask->id, 'user_id' => $agent->id,
        ]);
        $this->report('listing', $listing->id, $reporterHeaders);
        $this->assertSame(2, SupportTask::query()->where('source_type', 'report')->count());
        $this->assertDatabaseHas('support_tasks', ['id' => $task->id, 'status' => 'completed', 'assigned_to_user_id' => $agent->id]);
    }

    public function test_report_sla_shortens_for_serious_and_critical_evidence_and_sweep_is_repeatable(): void
    {
        $this->freezeSecond();
        [$owner] = $this->account();
        $listing = $this->listing($owner);
        [$manager] = $this->account('super_admin');
        [, $reporter] = $this->account();
        $receivedAt = now()->copy();
        $this->report('listing', $listing->id, $reporter, 'abuse');
        $task = SupportTask::query()->where('source_type', 'report')->sole();
        $this->assertTrue($receivedAt->copy()->addHours(48)->equalTo($task->sla_due_at));
        $this->travel(2)->hours();
        [, $seriousReporter] = $this->account();
        $this->postJson('/api/reports', array_replace($this->reportBody('listing', $listing->id), ['reason' => 'extortion']), $seriousReporter)
            ->assertCreated();
        $task->refresh();
        $this->assertSame('urgent', $task->priority);
        $this->assertSame('high', $task->severity);
        $this->assertTrue(now()->addHours(24)->equalTo($task->sla_due_at));
        $this->assertSame(0, app(SupportReportGroups::class)->flagOverdue());
        $this->travel(2)->hours();
        [, $criticalReporter] = $this->account();
        $this->postJson('/api/reports', array_replace($this->reportBody('listing', $listing->id), ['reason' => 'child_safety']), $criticalReporter)
            ->assertCreated();
        $task->refresh();
        $this->assertSame('critical', $task->severity);
        $this->assertTrue(now()->equalTo($task->sla_due_at));
        $this->assertSame($receivedAt->toIso8601String(), $task->metadata['first_report_at']);
        $this->assertSame(1, app(SupportReportGroups::class)->flagOverdue());
        $this->assertSame(0, app(SupportReportGroups::class)->flagOverdue());
        $this->assertSame(1, SupportTaskEvent::query()->where('event', 'report_sla_overdue')->count());
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $manager->id, 'entity_id' => $task->id, 'type' => 'critical_support_report',
        ]);
        $this->assertDatabaseCount('support_moderation_actions', 0);
    }

    public function test_backfill_requeues_open_groups_and_ungrouped_cases_without_restarting_their_clock(): void
    {
        $this->freezeSecond();
        $intakeAt = now()->subDays(4);
        [$owner] = $this->account();
        [$anotherOwner] = $this->account();
        [$reporter] = $this->account();
        $group = SupportReportGroup::query()->create(['reported_user_id' => $owner->id]);
        foreach ([$owner, $anotherOwner] as $target) {
            $case = SupportCase::query()->create([
                'reference' => 'SUP-'.Str::upper(Str::random(7)), 'kind' => 'report',
                'requester_user_id' => $reporter->id, 'target_type' => 'advertiser', 'target_id' => $target->id,
                'subject' => 'بلاغ تجريبي', 'description' => 'بلاغ قديم محفوظ للمراجعة',
                'status' => 'open', 'priority' => 'normal', 'reason_code' => 'abuse', 'last_activity_at' => $intakeAt,
                'sla_due_at' => $intakeAt->copy()->addHours(48),
            ]);
            $case->forceFill(['created_at' => $intakeAt, 'report_group_id' => $target->is($owner) ? $group->id : null])->save();
        }
        $this->artisan('support:backfill-report-queue')->assertSuccessful();
        $this->assertDatabaseCount('support_tasks', 0);
        $this->artisan('support:backfill-report-queue', ['--apply' => true])->assertSuccessful();
        $this->artisan('support:backfill-report-queue', ['--apply' => true])->assertSuccessful();
        $this->assertDatabaseCount('support_tasks', 2);
        foreach (SupportTask::query()->get() as $task) {
            $this->assertTrue($intakeAt->copy()->addHours(48)->equalTo($task->sla_due_at));
        }
        $this->assertDatabaseCount('support_moderation_actions', 0);
    }

    public function test_restrictions_hide_the_right_listings_and_expire_without_changing_prior_states(): void
    {
        [$owner, $ownerHeaders] = $this->account();
        [$agent, $staff] = $this->account('support_agent');
        [, $manager] = $this->account('super_admin');
        $one = $this->listing($owner);
        $two = $this->listing($owner);
        $sold = $this->listing($owner);
        $sold->forceFill(['availability_status' => 'sold'])->save();
        for ($i = 0; $i < 6; $i++) {
            [, $reporter] = $this->account();
            $this->report('listing', $one->id, $reporter);
        }
        $taskId = SupportTask::query()->where('source_type', 'report')->sole()->id;
        $base = "/api/admin/workspace/tasks/$taskId";
        $this->postJson("$base/claim", [], $staff)->assertOk();
        $this->getJson("$base/reports", $staff)->assertOk()->assertJsonPath('data.permissions.account', true);
        $permission = DB::table('permissions')->where('key', 'support.moderate_reported_accounts')->value('id');
        $agent->permissionOverrides()->create(['permission_id' => $permission, 'effect' => 'deny']);
        $this->postJson("$base/report-decision", $this->decision('ban_account'), $staff)->assertForbidden();
        $this->postJson("$base/escalate", ['reason' => 'بلاغات تستوجب قرار المدير العام.'], $staff)->assertOk();
        $this->getJson("$base/reports", $manager)->assertOk()->assertJsonPath('data.permissions.account', true);
        $this->postJson("$base/report-decision", $this->decision('ban_listing', ['property_id' => $two->id]), $manager)->assertNotFound();
        $listingEnd = now()->addHour();
        $this->postJson("$base/report-decision", $this->decision('suspend_listing', [
            'property_id' => $one->id, 'expires_at' => $listingEnd->toIso8601String(),
        ]), $manager)->assertOk();
        $this->getJson("/api/properties/{$one->id}")->assertNotFound();
        $this->getJson("/api/properties/{$two->id}")->assertOk();
        $this->getJson("/api/properties/{$sold->id}")->assertNotFound();
        $this->getJson('/api/properties/visible?ids[]='.$one->id.'&ids[]='.$two->id)
            ->assertOk()->assertJsonPath('data.property_ids', [$two->id]);
        $this->travel(61)->minutes();
        $this->getJson("/api/properties/{$one->id}")->assertOk();

        $ban = $this->decision('ban_listing', ['property_id' => $one->id]);
        $this->postJson("$base/report-decision", $ban, $manager)->assertOk();
        $this->postJson("$base/report-decision", $ban, $manager)->assertOk();
        $this->assertSame(2, SupportModerationAction::query()->where('property_id', $one->id)->count());
        $previous = app(UserNotificationService::class)->create($owner->id, 'listing_approved', 'إشعار قبل الإيقاف');
        $end = now()->addHour();
        $this->postJson("$base/report-decision", $this->decision('suspend_account', ['expires_at' => $end->toIso8601String()]), $manager)->assertOk();
        $this->getJson('/api/support/cases/mine', $ownerHeaders)->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_MODERATED')->assertJsonPath('reason', 'السبب التجريبي المثبت في المراجعة.');
        $this->postJson('/api/auth/login', ['login' => $owner->email, 'password' => 'Synthetic-passphrase-35'])
            ->assertForbidden()->assertJsonPath('code', 'ACCOUNT_MODERATED');
        $this->getJson("/api/properties/{$two->id}")->assertNotFound();
        $this->getJson('/api/notifications?platform_history=1', $ownerHeaders)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.active_account_suspension', true);
        $this->travel(61)->minutes();
        $this->getJson('/api/notifications?platform_history=1', $ownerHeaders)->assertOk()
            ->assertJsonFragment(['id' => $previous->id, 'title' => 'إشعار قبل الإيقاف'])
            ->assertJsonMissingPath('meta.active_account_suspension');
        $this->assertNull($previous->fresh()->read_at);
        $this->getJson("/api/properties/{$two->id}")->assertOk();
        $this->getJson("/api/properties/{$one->id}")->assertNotFound();
        $this->getJson("/api/properties/{$sold->id}")->assertNotFound();
        $this->postJson("$base/report-decision", $this->decision('ban_account'), $manager)->assertOk();
        $this->getJson('/api/support/cases/mine', $ownerHeaders)->assertForbidden()->assertJsonPath('expires_at', null);
        $this->travel(14)->days();
        $this->getJson("/api/properties/{$two->id}")->assertNotFound();
        $action = SupportModerationAction::query()->where('scope', 'account')->effective()->sole();
        $this->postJson("$base/report-decision", $this->decision('lift', ['moderation_id' => $action->id]), $manager)->assertOk();
        $this->getJson("/api/properties/{$two->id}")->assertOk();
        $this->assertDatabaseHas('properties', ['id' => $sold->id, 'status' => 'published', 'availability_status' => 'sold']);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $owner->id, 'entity_type' => 'support_moderation',
        ]);
    }

    public function test_long_moderation_reasons_are_durable_and_lifts_have_their_own_owner_only_reason(): void
    {
        [$owner, $ownerHeaders] = $this->account();
        [, $staff] = $this->account('support_agent');
        [, $outsider] = $this->account();
        $listing = $this->listing($owner);
        $reporters = array_map(fn () => $this->account()[1], range(1, 6));
        foreach ($reporters as $reporter) {
            $this->report('listing', $listing->id, $reporter);
        }
        $thread = $this->postJson("/api/properties/{$listing->id}/conversation", [], $reporters[0])
            ->assertCreated()->json('data.id');
        $this->postJson("/api/messages/threads/$thread/report", [
            'reason' => 'fraud', 'details' => 'معلومات المحادثة تحتاج إلى مراجعة.',
        ], $reporters[0])->assertCreated();
        $task = SupportTask::query()->where('source_type', 'report')->sole();
        $base = "/api/admin/workspace/tasks/{$task->id}";
        $this->postJson("$base/claim", [], $staff)->assertOk();

        $expiry = now()->addHour();
        foreach ([500, 501, 1001, 2000] as $length) {
            $reason = str_repeat('س', $length);
            $decision = array_replace($this->decision('suspend_listing', [
                'property_id' => $listing->id, 'expires_at' => $expiry->toIso8601String(),
            ]), ['reason' => $reason]);
            $this->postJson("$base/report-decision", $decision, $staff)->assertOk();
            $this->postJson("$base/report-decision", $decision, $staff)->assertOk();

            $action = SupportModerationAction::query()->where('reason', $reason)->sole();
            $notifications = DB::table('user_notifications')->where('entity_type', 'support_moderation')
                ->where('entity_id', $action->id);
            $notice = $notifications->sole();
            $this->assertSame($owner->id, (int) $notice->user_id);
            $this->assertLessThanOrEqual(500, mb_strlen($notice->body));
            $this->assertNotSame($reason, $notice->body);
            $url = "/api/support/moderation/{$action->id}";
            $this->getJson($url, $outsider)->assertNotFound();
            $this->getJson($url, $ownerHeaders)->assertOk()->assertJsonPath('data.reason', $reason)
                ->assertJsonPath('data.scope', 'listing')->assertJsonPath('data.property_id', $listing->id)
                ->assertJsonPath('data.property_title', $listing->title)
                ->assertJsonPath('data.until', $expiry->copy()->setTimezone('Asia/Aden')->format('Y-m-d H:i'));
        }

        $liftReason = str_repeat('ر', 2000);
        $lift = array_replace($this->decision('lift', ['moderation_id' => $action->id]), ['reason' => $liftReason]);
        $this->postJson("$base/report-decision", $lift, $staff)->assertOk();
        $this->postJson("$base/report-decision", $lift, $staff)->assertOk();
        $this->assertSame(2, $notifications->count());
        $this->getJson($url, $outsider)->assertNotFound();
        $originalTitle = $listing->title;
        $listing->update(['title' => 'عنوان الإعلان بعد القرار']);
        $this->getJson($url, $ownerHeaders)->assertOk()->assertJsonPath('data.reason', $liftReason)
            ->assertJsonPath('data.until', null)->assertJsonPath('data.can_request_review', false)
            ->assertJsonPath('data.property_title', $originalTitle);

        $closure = array_replace($this->decision('resolve'), ['reason' => str_repeat('غ', 2000)]);
        $this->postJson("$base/report-decision", $closure, $staff)->assertOk();
        $this->postJson("$base/report-decision", $closure, $staff)->assertOk();
        $report = ConversationReport::query()->sole();
        $this->assertSame('resolved', $report->status);
        $this->assertSame(1000, mb_strlen($report->resolution_note));
        $this->assertSame($closure['reason'], SupportTaskEvent::query()->where('support_task_id', $task->id)
            ->where('event', 'report_group_decision')->where('metadata->action', 'resolve')->sole()->metadata['reason']);
        $this->assertDatabaseHas('support_tasks', ['id' => $task->id, 'status' => 'completed']);
    }

    public function test_national_inbox_filters_by_reported_account_governorate_and_priority_before_pagination(): void
    {
        [, $staff] = $this->account('support_agent');
        $reports = array_map(fn () => $this->account()[1], range(1, 6));
        $matchingIds = [];
        foreach ([['تعز', 'fraud'], ['عدن', 'fraud'], ['عدن', 'abuse'], ['عدن', 'fraud'], [null, 'fraud']] as [$governorate, $reason]) {
            [$owner] = $this->account();
            $owner->forceFill(['marketplace_governorate' => $governorate])->save();
            $listing = $this->listing($owner);
            foreach ($reports as $reporter) {
                $this->postJson('/api/reports', array_replace($this->reportBody('listing', $listing->id), ['reason' => $reason]), $reporter)
                    ->assertCreated();
            }
            if ($governorate === 'عدن' && $reason === 'fraud') {
                $matchingIds[] = SupportTask::query()->where('source_type', 'report')->latest('id')->value('id');
            }
        }

        $base = '/api/admin/workspace/tasks?type=report&per_page=1&priority=urgent&severity=high';
        $this->getJson($base, $staff)->assertOk()->assertJsonPath('meta.total', 4);
        $filter = $base.'&governorate='.rawurlencode('عدن');
        foreach ($matchingIds as $index => $id) {
            $this->getJson($filter.'&page='.($index + 1), $staff)->assertOk()
                ->assertJsonPath('meta.total', 2)->assertJsonPath('meta.last_page', 2)
                ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.priority', 'urgent')
                ->assertJsonPath('data.0.reported_governorate', 'عدن')
                ->assertJsonPath('data.0.metadata.total_reports', 6)->assertJsonPath('data.0.metadata.distinct_reporters', 6);
        }
        $this->getJson($filter.'&page=3', $staff)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_group_report_type_filter_spans_all_pages_and_keeps_total_separate(): void
    {
        [$owner] = $this->account();
        [, $staff] = $this->account('support_agent');
        $reporters = array_map(fn () => $this->account()[1], range(1, 6));
        foreach (range(1, 5) as $number) {
            $listing = $this->listing($owner);
            foreach ($reporters as $reporter) {
                $this->report('listing', $listing->id, $reporter);
            }
        }
        $this->report('advertiser', $owner->id, $reporters[0]);
        $this->postJson('/api/reports', $this->reportBody('advertiser', $owner->id) + ['property_id' => $listing->id], $reporters[1])
            ->assertCreated();
        $comment = ListingComment::query()->create([
            'property_id' => $listing->id, 'author_user_id' => $owner->id,
            'author_name_snapshot' => $owner->name, 'status' => 'visible', 'body' => 'تعليق للاختبار',
        ]);
        $this->report('comment', $comment->id, $reporters[0]);
        $task = SupportTask::query()->where('source_type', 'report')->sole();
        $base = "/api/admin/workspace/tasks/{$task->id}";
        $this->postJson("$base/claim", [], $staff)->assertOk();
        $this->getJson("$base/reports?type=advertiser", $staff)->assertOk()
            ->assertJsonPath('data.total_reports', 33)->assertJsonPath('data.distinct_reporters', 6)
            ->assertJsonPath('data.filtered_total', 2)->assertJsonPath('data.last_page', 1)
            ->assertJsonCount(2, 'data.reports')->assertJsonPath('data.reports.0.type', 'advertiser');
        $this->getJson("$base/reports?type=feedback", $staff)->assertOk()
            ->assertJsonPath('data.total_reports', 33)->assertJsonPath('data.distinct_reporters', 6)
            ->assertJsonPath('data.report_counts.listing', 30)->assertJsonPath('data.report_counts.feedback', 2)
            ->assertJsonPath('data.filtered_total', 2)->assertJsonCount(2, 'data.reports')
            ->assertJsonPath('data.reports.0.type', 'advertiser')
            ->assertJsonPath('data.reports.0.context_property_id', $listing->id)
            ->assertJsonPath('data.reports.1.type', 'comment');

        $listing->delete();
        $this->getJson("$base/reports?type=feedback", $staff)->assertOk()
            ->assertJsonPath('data.report_counts.feedback', 2)
            ->assertJsonPath('data.reports.0.context_property_id', $listing->id)
            ->assertJsonPath('data.reports.0.property', null);
    }

    public function test_selected_message_evidence_keeps_the_original_listing_and_stops_after_review_closes(): void
    {
        [$owner, $ownerHeaders] = $this->account();
        [$buyer, $buyerHeaders] = $this->account();
        [, $staff] = $this->account('support_agent');
        [$firstReviewer, $reviewer] = $this->account('super_admin');
        config(['content_moderation.enforcement_enabled' => true, 'content_moderation.enforcement_mode' => 'isolated',
            'content_moderation.synthetic_user_ids' => [(string) $owner->id], 'ugc_policy.appeal_window_hours' => 24]);
        $policy = app(EnforcementPolicy::class);
        $rules = ['severities' => EnforcementPolicy::REFERENCE_SEVERITIES, 'actions' => EnforcementPolicy::REFERENCE_ACTIONS];
        $rules['actions']['restrict_messages'] = ['enabled' => true, 'threshold' => 3, 'duration_hours' => 1];
        $admin = Request::create('/synthetic-enforcement');
        $admin->setUserResolver(fn () => $firstReviewer);
        $policy->update($admin, $policy->current()->revision, $rules, true, 'Isolated synthetic message test');
        $original = $this->listing($owner);
        $original->forceFill(['title' => 'عنوان الإعلان وقت البلاغ'])->save();
        $originalThread = $this->postJson("/api/properties/{$original->id}/conversation", [], $buyerHeaders)
            ->assertCreated()->json('data.context_thread_id');
        $selectedText = 'طلب العربون قبل المعاينة للعرض الأول';
        $selectedId = $this->postJson("/api/messages/threads/$originalThread/messages", [
            'body' => $selectedText,
        ], $ownerHeaders)->assertCreated()->json('data.id');
        $outgoingId = $this->postJson("/api/messages/threads/$originalThread/messages", [
            'body' => 'هذه رسالة أرسلها المبلّغ نفسه.',
        ], $buyerHeaders)->assertCreated()->json('data.id');

        $newListing = $this->listing($owner);
        $newListing->forceFill(['title' => 'إعلان آخر للمعلن نفسه'])->save();
        $otherContext = $this->postJson("/api/properties/{$newListing->id}/conversation", [], $buyerHeaders)
            ->assertCreated()->json('data.context_thread_id');
        [$unrelated, $unrelatedHeaders] = $this->account();
        $unrelatedListing = $this->listing($unrelated);
        $foreignThread = $this->postJson("/api/properties/{$unrelatedListing->id}/conversation", [], $buyerHeaders)
            ->assertCreated()->json('data.context_thread_id');
        $foreignId = $this->postJson("/api/messages/threads/$foreignThread/messages", [
            'body' => 'رسالة من محادثة مختلفة تمامًا.',
        ], $unrelatedHeaders)->assertCreated()->json('data.id');

        $reportBody = ['reason' => 'fraud', 'details' => 'طلب المعلن تحويل العربون قبل المعاينة.'];
        $reportUrl = "/api/messages/threads/$otherContext/report?unified=1";
        foreach ([$outgoingId, $foreignId] as $invalidId) {
            $this->postJson($reportUrl, $reportBody + ['message_id' => $invalidId], $buyerHeaders)->assertNotFound();
        }
        $this->assertDatabaseCount('conversation_reports', 0);
        $this->postJson($reportUrl, $reportBody + ['message_id' => $selectedId], $buyerHeaders)
            ->assertCreated()->assertJsonMissingPath('data');
        $this->postJson($reportUrl, $reportBody + ['message_id' => $selectedId], $buyerHeaders)
            ->assertConflict()->assertJsonPath('code', 'report_already_received');
        $report = ConversationReport::query()->sole();
        $this->assertSame((int) $originalThread, (int) $report->thread_id);
        $this->assertDatabaseHas('support_cases', [
            'id' => $report->support_case_id, 'requester_user_id' => $buyer->id, 'context_property_id' => $original->id,
        ]);

        $original->forceFill(['title' => 'عنوان الإعلان بعد التعديل'])->save();
        $laterId = $this->postJson("/api/messages/threads/$originalThread/messages", [
            'body' => 'رسالة وصلت بعد الإبلاغ فلا تدخل في الدليل.',
        ], $ownerHeaders)->assertCreated()->json('data.id');
        $this->postJson($reportUrl, $reportBody + ['message_id' => $laterId], $buyerHeaders)->assertCreated();
        $this->postJson("/api/messages/threads/$originalThread/report", $reportBody, $buyerHeaders)->assertCreated();
        $this->assertDatabaseCount('conversation_reports', 3);
        for ($number = 0; $number < 5; $number++) {
            [, $reporter] = $this->account();
            $this->report('listing', $original->id, $reporter);
        }

        $task = SupportTask::query()->where('source_type', 'report')->sole();
        $base = "/api/admin/workspace/tasks/{$task->id}";
        $evidenceUrl = "/api/admin/messages/reports/{$report->id}/content";
        $this->postJson("$base/claim", [], $staff)->assertOk();
        $this->getJson($evidenceUrl, $staff)->assertForbidden();
        $this->getJson($evidenceUrl, $reviewer)->assertConflict();
        $this->getJson("$base/reports?type=conversation_thread", $staff)->assertOk()
            ->assertJsonPath('data.reports.0.property.id', $original->id)->assertJsonMissing(['body' => $selectedText]);
        $this->postJson("$base/escalate", ['reason' => 'مراجعة الرسالة المرتبطة بالبلاغ.'], $staff)->assertOk();
        $confirm = $this->decision('confirm_violation', ['case_id' => $report->support_case_id, 'severity' => 'moderate']);
        $this->assertDatabaseCount('moderation_violations', 0);
        $this->postJson("$base/report-decision", $confirm, $reviewer)->assertConflict();
        $evidence = $this->getJson($evidenceUrl, $reviewer)->assertOk()
            ->assertJsonPath('data.evidence.mode', 'message')->assertJsonPath('data.evidence.message_id', $selectedId)
            ->assertJsonPath('data.evidence.listing.title', 'عنوان الإعلان وقت البلاغ')
            ->assertJsonPath('data.thread.property_id', $original->id)
            ->assertJsonPath('data.messages.0.id', $selectedId)->assertJsonPath('data.messages.0.body', $selectedText);
        $this->assertNotContains($laterId, array_column($evidence->json('data.messages'), 'id'));
        $this->assertDatabaseHas('private_message_access_events', ['conversation_report_id' => $report->id]);
        $this->postJson("$base/report-decision", $confirm, $reviewer)->assertOk();
        $this->postJson("$base/report-decision", array_replace($confirm, ['client_key' => (string) Str::uuid()]), $reviewer)->assertOk();
        $violation = ModerationViolation::query()->sole();
        $this->assertSame('private_message', $violation->content_type);
        $this->assertSame((string) $selectedId, $violation->content_id);
        $this->assertNull($violation->content_fingerprint);
        $this->assertStringNotContainsString($selectedText, $violation->toJson());
        $this->postJson("$base/report-decision", $this->decision('resolve'), $reviewer)->assertOk();
        $this->getJson($evidenceUrl, $reviewer)->assertConflict();
        $this->assertDatabaseHas('conversation_reports', ['id' => $report->id, 'status' => 'resolved']);
        $this->assertSame(1, DB::table('private_message_access_events')->where('conversation_report_id', $report->id)->count());

        app(PenaltyEnforcement::class)->sweep();
        $sanction = ModerationEnforcementSanction::query()->sole();
        $this->assertSame('restrict_messages', $sanction->action);
        $this->assertNotNull($sanction->decision);
        $this->travel(2)->hours();
        app(PenaltyEnforcement::class)->sweep();
        $this->assertSame('expired', $sanction->fresh()->end_reason);
        $notice = "/api/support/moderation/{$sanction->support_moderation_action_id}";
        $this->postJson("$notice/appeal", ['body' => 'أطلب مراجعة الدليل على القرار الاصطناعي.'], $ownerHeaders)->assertOk();
        $appeal = SupportCase::query()->where('target_type', 'moderation_appeal')->sole();
        $appealTask = SupportTask::query()->where('source_type', 'support_ticket')->where('source_id', $appeal->id)->sole();
        [$independent, $appealReviewer] = $this->account('support_agent');
        $independent->permissionOverrides()->create([
            'permission_id' => Permission::query()->where('key', 'conversations.review_private')->value('id'),
            'effect' => 'allow',
        ]);
        $this->postJson("/api/admin/workspace/tasks/{$appealTask->id}/claim", [], $appealReviewer)->assertOk();
        $appealEvidence = "$evidenceUrl?purpose=report_review&appeal_case_id={$appeal->id}";
        $this->getJson($appealEvidence, $buyerHeaders)->assertForbidden();
        $this->getJson($appealEvidence, $reviewer)->assertNotFound();
        $this->getJson("/api/admin/support/cases/{$appeal->id}", $appealReviewer)->assertOk()
            ->assertJsonPath('data.target_preview.private_message.conversation_report_id', $report->id);
        $this->getJson($appealEvidence, $appealReviewer)->assertOk()
            ->assertJsonCount(1, 'data.messages')->assertJsonPath('data.messages.0.id', $selectedId);
        $other = ConversationReport::query()->where('reported_message_id', $laterId)->firstOrFail();
        $this->getJson("/api/admin/messages/reports/{$other->id}/content?purpose=report_review&appeal_case_id={$appeal->id}",
            $appealReviewer)->assertNotFound();
        $this->postJson("/api/admin/support/cases/{$appeal->id}/moderation-appeal",
            ['decision' => 'lift', 'reason' => 'رفع بعد المراجعة المستقلة', 'client_key' => (string) Str::uuid()],
            $appealReviewer)->assertOk();
        $this->assertSame('appeal_accepted', $violation->fresh()->void_reason);
        $this->assertDatabaseHas('private_message_access_events', ['conversation_report_id' => $report->id,
            'actor_user_id' => $independent->id, 'action' => 'opened_appeal_private_content']);
    }

    public function test_claimed_agent_can_restrict_an_account_but_other_staff_cannot_and_reasons_are_private(): void
    {
        [$advertiser, $owner] = $this->account();
        $notifications = app(UserNotificationService::class);
        $previous = $notifications->create($advertiser->id, 'listing_approved', 'إشعار سابق');
        [, $staff] = $this->account('support_agent');
        [, $otherStaff] = $this->account('support_agent');
        $listing = $this->listing($advertiser);
        for ($i = 0; $i < 6; $i++) {
            [, $reporter] = $this->account();
            $this->report('listing', $listing->id, $reporter);
        }
        $taskId = SupportTask::query()->where('source_type', 'report')->sole()->id;
        $url = "/api/admin/workspace/tasks/$taskId";
        $decision = $this->decision('suspend_account', ['expires_at' => now()->addDay()->toIso8601String()]);
        $this->postJson("$url/report-decision", $decision, $staff)->assertConflict();
        $this->postJson("$url/claim", [], $staff)->assertOk();
        $this->postJson("$url/report-decision", $decision, $otherStaff)->assertConflict();
        $this->postJson("$url/report-decision", $decision, $staff)->assertOk();
        $action = SupportModerationAction::query()->sole();
        $actionId = $action->id;
        $notice = UserNotification::query()->where('entity_type', 'support_moderation')->where('entity_id', $actionId)->sole();
        $this->getJson("/api/support/moderation/$actionId", $otherStaff)->assertNotFound();
        $this->getJson('/api/auth/me', $owner)->assertOk()
            ->assertJsonPath('data.user.temporary_account_suspension_id', $actionId)
            ->assertJsonMissingPath('reason');
        $this->getJson('/api/messages/threads', $owner)->assertForbidden()->assertJsonPath('code', 'ACCOUNT_MODERATED');
        $this->getJson('/api/properties/mine/list', $owner)->assertForbidden()->assertJsonPath('code', 'ACCOUNT_MODERATED');
        $this->getJson("/api/properties/{$listing->id}")->assertNotFound()->assertJsonMissingPath('reason');

        $this->getJson('/api/notifications?platform_history=1', $owner)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $notice->id)->assertJsonPath('data.0.title', 'تم إيقاف حسابك مؤقتًا')
            ->assertJsonPath('data.0.data.ends_at', $action->expires_at->toIso8601String())
            ->assertJsonPath('meta.active_account_suspension', true)->assertJsonPath('meta.unread_count', 1);
        $this->getJson('/api/notifications/unread-count', $owner)->assertOk()->assertJsonPath('data.count', 1);
        $this->assertFalse($notifications->mayDeliver($previous));
        $this->assertTrue($notifications->mayDeliver($notice));
        $this->postJson("/api/notifications/{$previous->id}/read", [], $owner)->assertNotFound();
        $this->postJson('/api/notifications/read-all', [], $owner)->assertOk()->assertJsonPath('data.updated', 1);
        $this->postJson('/api/notifications/history/read-all', [], $owner)->assertOk()->assertJsonPath('data.updated', 0);
        $this->getJson('/api/notifications?platform_history=1&unread_only=1', $owner)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.unread_count', 0);
        $this->getJson("/api/support/moderation/$actionId", $owner)->assertOk()
            ->assertJsonPath('data.active_account_suspension', true)
            ->assertJsonPath('data.started_at', $action->created_at->toIso8601String())
            ->assertJsonPath('data.ends_at', $action->expires_at->toIso8601String())
            ->assertJsonPath('data.reason', $decision['reason']);

        $this->postJson("$url/report-decision", $this->decision('lift', ['moderation_id' => $actionId]), $staff)->assertOk();
        $this->getJson('/api/auth/me', $owner)->assertOk()->assertJsonPath('data.user.temporary_account_suspension_id', null);
        $this->getJson('/api/notifications?platform_history=1', $owner)
            ->assertOk()->assertJsonFragment(['id' => $previous->id, 'title' => 'إشعار سابق'])
            ->assertJsonMissingPath('meta.active_account_suspension');
        $this->assertNull($previous->fresh()->read_at);
    }

    public function test_ai_reads_a_support_screenshot_and_keeps_it_on_handoff(): void
    {
        Storage::fake('local');
        config(['gemini.enabled' => true, 'gemini.key' => 'test-only-key', 'gemini.model' => 'gemini-fixture',
            'gemini.daily_limit' => 20, 'gemini.private_support_text' => true]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode([
                'state' => 'answer', 'body' => 'اختر المحافظة من أعلى الشاشة.', 'topic' => 'regions',
            ])]]]]],
        ])]);
        [, $unapproved] = $this->account();
        $this->post('/api/support/interactions', [
            'channel' => 'human', 'client_key' => (string) Str::uuid(),
            'attachment' => UploadedFile::fake()->image('synthetic-private-screen.png', 400, 600),
        ], $unapproved + ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.channel', 'assistant')->assertJsonCount(1, 'data.messages.0.attachments');
        Http::assertNothingSent();

        config(['gemini.private_support_images' => true]);
        [, $headers] = $this->account();
        $caseId = $this->post('/api/support/interactions', [
            'channel' => 'human',
            'client_key' => (string) Str::uuid(),
            'attachment' => UploadedFile::fake()->image('screenshot.png', 400, 600),
        ], $headers + ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.channel', 'assistant')
            ->assertJsonPath('data.messages.1.body', 'اختر المحافظة من أعلى الشاشة.')
            ->json('data.id');
        Http::assertSent(fn ($http) => data_get($http->data(), 'contents.0.parts.1.inlineData.mimeType') === 'image/jpeg');
        $this->assertDatabaseMissing('support_tasks', ['source_type' => 'support_ticket', 'source_id' => $caseId]);
        $offered = $this->postJson("/api/support/cases/$caseId/messages", ['body' => 'حسابي موقوف وما انحلت المشكلة'], $headers)
            ->assertOk()->assertJsonPath('data.channel', 'assistant')->assertJsonPath('data.assistant_handoff_state', 'offered')
            ->assertJsonCount(1, 'data.messages.0.attachments')->assertJsonCount(4, 'data.messages');
        $this->postJson("/api/support/cases/$caseId/handoff", [
            'offer_message_id' => $offered->json('data.assistant_handoff_offer_message_id'), 'accepted' => true,
        ], $headers)->assertOk()->assertJsonCount(5, 'data.messages')->assertJsonCount(1, 'data.messages.0.attachments');
        $this->assertSame(1, SupportTask::query()->where('source_type', 'support_ticket')->where('source_id', $caseId)->count());
    }

    private function account(string $role = 'registered_user'): array
    {
        $user = User::factory()->create([
            'password' => Hash::make('Synthetic-passphrase-35'), 'account_status' => 'active', 'phone_verified_at' => now(),
        ]);
        $user->roles()->attach(Role::query()->where('key', $role)->firstOrFail()->id);
        $token = app(ApiTokenService::class)->issue($user, Request::create('/'), 'test')['plain_text_token'];

        return [$user, ['Authorization' => 'Bearer '.$token]];
    }

    private function listing(User $owner): Property
    {
        return Property::query()->create([
            'user_id' => $owner->id, 'title' => 'إعلان تجريبي', 'type' => 'apartment', 'purpose' => 'sale',
            'price' => 100000, 'currency' => 'YER', 'latitude' => 15.35, 'longitude' => 44.19,
            'address' => 'صنعاء', 'status' => 'published', 'review_status' => 'approved', 'published_at' => now(),
        ]);
    }

    private function report(string $type, int $id, array $headers, string $reason = 'fraud'): void
    {
        $this->postJson('/api/reports', array_replace($this->reportBody($type, $id), ['reason' => $reason]), $headers)->assertCreated();
    }

    private function reportBody(string $type, int $id): array
    {
        return ['target_type' => $type, 'target_id' => $id, 'reason' => 'fraud', 'details' => 'معلومات الإعلان غير صحيحة.'];
    }

    private function decision(string $action, array $more = []): array
    {
        return ['action' => $action, 'reason' => 'السبب التجريبي المثبت في المراجعة.', 'client_key' => (string) Str::uuid()] + $more;
    }
}
