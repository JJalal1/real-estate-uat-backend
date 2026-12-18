<?php
namespace Tests\Feature;

use App\Models\AdvertiserRating;
use App\Models\ListingComment;
use App\Models\Property;
use App\Models\PropertyAsset;
use App\Models\Role;
use App\Models\SupportCase;
use App\Models\SupportTask;
use App\Models\User;
use App\Services\SupportCaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\OpensConsentedSupportConversation;
use Tests\TestCase;

class Stage10CommunitySupportApiTest extends TestCase
{
    use OpensConsentedSupportConversation, RefreshDatabase;

    public function test_assistant_handoff_retains_the_thread_and_existing_clients_still_start_with_the_assistant(): void
    {
        [$requesterUser, $requester] = $this->user('help-requester@example.test', '+967720000031');
        [$agentUser, $agent] = $this->user('help-agent@example.test', '+967720000032', ['support_agent']);
        [, $outsider] = $this->user('help-outsider@example.test', '+967720000033');
        [, $manager] = $this->user('help-manager@example.test', '+967720000030', ['super_admin']);
        $intake = ['channel' => 'assistant', 'body' => 'كيف أبلغ عن إعلان فيه احتيال؟', 'client_key' => (string) Str::uuid()];
        $caseId = $this->withHeaders($requester)->postJson('/api/support/interactions', $intake)->assertCreated()
            ->assertJsonPath('data.channel', 'assistant')
            ->assertJsonPath('data.messages.1.actor_role', 'assistant')->json('data.id');
        $this->assertDatabaseMissing('support_tasks', ['source_type' => 'support_ticket', 'source_id' => $caseId]);
        $this->withHeaders($outsider)->postJson("/api/support/cases/$caseId/handoff")->assertNotFound();
        $offer = $this->withHeaders($requester)->postJson("/api/support/cases/$caseId/messages", ['body' => 'ما انحلت المشكلة'])
            ->assertOk()->assertJsonPath('data.id', $caseId)->assertJsonPath('data.channel', 'assistant')
            ->assertJsonPath('data.assistant_handoff_state', 'offered')->json('data.assistant_handoff_offer_message_id');
        $this->assertIsInt($offer);
        $this->assertDatabaseMissing('support_tasks', ['source_type' => 'support_ticket', 'source_id' => $caseId]);
        $handoff = ['offer_message_id' => $offer, 'accepted' => true];
        $this->withHeaders($requester)->postJson("/api/support/cases/$caseId/handoff", $handoff)
            ->assertOk()->assertJsonPath('data.assistant_handoff_state', 'waiting')->assertJsonPath('data.channel', 'human');
        $this->withHeaders($requester)->postJson("/api/support/cases/$caseId/handoff", $handoff)
            ->assertOk()->assertJsonCount(5, 'data.messages');
        $this->withHeaders($requester)->postJson('/api/support/interactions', $intake)
            ->assertCreated()->assertJsonPath('data.id', $caseId)->assertJsonCount(5, 'data.messages');
        $this->assertSame(1, SupportTask::query()->where('source_type', 'support_ticket')->where('source_id', $caseId)->count());
        $task = SupportTask::query()->where('source_type', 'support_ticket')->where('source_id', $caseId)->sole();
        $this->assertSame('urgent', $task->priority);
        $this->assertTrue($task->metadata['assistant_handoff']);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $agentUser->id, 'type' => 'support_handoff_waiting', 'entity_id' => $task->id, 'read_at' => null,
        ]);
        $this->withHeaders($manager)->postJson("/api/admin/support/cases/$caseId/reply", [
            'body' => 'محاولة الرد قبل استلام المحادثة.',
        ])->assertConflict();
        $this->claimSupportTask($agent, 'support_ticket', $caseId);
        $this->assertDatabaseMissing('user_notifications', [
            'user_id' => $agentUser->id, 'type' => 'support_handoff_waiting', 'entity_id' => $task->id, 'read_at' => null,
        ]);
        $this->withHeaders($requester)->getJson("/api/support/cases/$caseId")
            ->assertOk()->assertJsonPath('data.assistant_handoff_state', 'assigned')
            ->assertJsonPath('data.assigned_to_user_id', $agentUser->id);
        $this->withHeaders($requester)->getJson('/api/support/cases/mine?view=assistant&per_page=1')
            ->assertOk()->assertJsonPath('data.0.id', $caseId);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $requesterUser->id, 'type' => 'support_handoff_claimed', 'entity_type' => 'support_case', 'entity_id' => $caseId,
        ]);
        $this->withHeaders($agent)->postJson("/api/admin/support/cases/$caseId/reply", ['body' => 'هذا رد الموظف.'])
            ->assertOk()->assertJsonPath('data.messages.5.body', 'هذا رد الموظف.');
        $this->assertDatabaseHas('user_notifications', ['type' => 'support_reply', 'entity_type' => 'support_case', 'entity_id' => $caseId]);

        $this->withHeaders($requester)->postJson('/api/support/interactions', [
            'channel' => 'human', 'body' => 'أريد أكلم موظف.', 'client_key' => (string) Str::uuid(),
        ])->assertCreated()->assertJsonPath('data.channel', 'assistant')->assertJsonCount(2, 'data.messages');
    }

    public function test_assistant_clarifies_a_fee_calculation_before_handoff(): void
    {
        [, $requester] = $this->user('help-calc@example.test', '+967720000034');
        $caseId = $this->withHeaders($requester)->postJson('/api/support/interactions', [
            'channel' => 'assistant', 'body' => 'كم السعي على ٦ ملايين؟', 'client_key' => (string) Str::uuid(),
        ])->assertCreated()->assertJsonPath('data.channel', 'assistant')
            ->assertJsonPath('data.messages.1.body', 'كم النسبة المئوية التي تريد حسابها؟ اكتبها مثل 4%.')
            ->json('data.id');

        $calculated = $this->withHeaders($requester)->postJson("/api/support/cases/$caseId/messages", ['body' => '٤٪'])
            ->assertOk()->assertJsonPath('data.channel', 'assistant')->assertJsonCount(4, 'data.messages');
        $this->assertStringContainsString('6,000,000 × 4% = 240,000', $calculated->json('data.messages.3.body'));
        $this->assertDatabaseMissing('support_tasks', ['source_type' => 'support_ticket', 'source_id' => $caseId]);

        $this->withHeaders($requester)->postJson("/api/support/cases/$caseId/handoff")->assertUnprocessable();
        $this->withHeaders($requester)->postJson("/api/support/cases/$caseId/handoff", [
            'offer_message_id' => $calculated->json('data.messages.3.id'), 'accepted' => true,
        ])->assertConflict();
        foreach (range(1, 2) as $_attempt) {
            $this->withHeaders($requester)->postJson("/api/support/cases/$caseId/messages", ['body' => 'ما انحلت المشكلة'])
                ->assertOk()->assertJsonPath('data.channel', 'assistant')->assertJsonPath('data.assistant_handoff_state', null);
        }
        $this->assertDatabaseMissing('support_tasks', ['source_type' => 'support_ticket', 'source_id' => $caseId]);
    }

    public function test_assistant_requests_details_when_an_initial_question_has_no_grounded_answer(): void
    {
        config(['gemini.enabled' => false]);
        [, $requester] = $this->user('help-clarify@example.test', '+967720000035');
        $result = $this->withHeaders($requester)->postJson('/api/support/interactions', [
            'channel' => 'assistant', 'body' => 'ظهرت لي مشكلة في التطبيق', 'client_key' => (string) Str::uuid(),
        ])->assertCreated()->assertJsonPath('data.channel', 'assistant')->assertJsonCount(2, 'data.messages');

        $this->assertStringContainsString('وضّح لي', $result->json('data.messages.1.body'));
        $caseId = $result->json('data.id');
        $this->assertDatabaseMissing('support_tasks', ['source_type' => 'support_ticket', 'source_id' => $caseId]);

        $offer = $this->withHeaders($requester)->postJson("/api/support/cases/$caseId/messages", [
            'body' => 'حسابي موقوف وتظهر شاشة فارغة بعد رفع مستند هويتي.',
        ])->assertOk()->assertJsonPath('data.id', $caseId)->assertJsonPath('data.assistant_handoff_state', 'offered')
            ->json('data.assistant_handoff_offer_message_id');
        $decline = ['offer_message_id' => $offer, 'accepted' => false];
        $this->withHeaders($requester)->postJson("/api/support/cases/$caseId/handoff", $decline)
            ->assertOk()->assertJsonPath('data.channel', 'assistant')->assertJsonPath('data.assistant_handoff_state', null);
        $this->withHeaders($requester)->postJson("/api/support/cases/$caseId/handoff", $decline)
            ->assertOk()->assertJsonCount(5, 'data.messages');
        $this->withHeaders($requester)->postJson("/api/support/cases/$caseId/handoff", [
            'offer_message_id' => $offer, 'accepted' => true,
        ])->assertConflict();
        $this->assertDatabaseMissing('support_tasks', ['source_type' => 'support_ticket', 'source_id' => $caseId]);
    }

    public function test_a_followup_calculation_remains_private_until_staff_handoff(): void
    {
        [, $requester] = $this->user('help-follow-up@example.test', '+967720000084');
        $caseId = $this->withHeaders($requester)->postJson('/api/support/interactions', [
            'channel' => 'assistant', 'body' => 'كيف أنشر إعلان؟', 'client_key' => (string) Str::uuid(),
        ])->assertCreated()->assertJsonPath('data.channel', 'assistant')->json('data.id');
        $answer = $this->withHeaders($requester)->postJson("/api/support/cases/$caseId/messages", [
            'body' => 'طيب طيف احسب نسبة السعي حقي اذا كان المبلغ سته مليون ريال وانا اريد نسبة 4%',
        ])->assertOk()->assertJsonPath('data.channel', 'assistant')->assertJsonCount(4, 'data.messages');
        $this->assertStringContainsString('6,000,000 × 4% = 240,000', $answer->json('data.messages.3.body'));
        $this->assertDatabaseMissing('support_tasks', ['source_type' => 'support_ticket', 'source_id' => $caseId]);
        $this->withHeaders($requester)->getJson('/api/support/cases/mine?view=conversations')
            ->assertOk()->assertJsonPath('meta.total', 1);

        $this->withHeaders($requester)->postJson("/api/support/cases/$caseId/handoff")->assertUnprocessable();
        $this->withHeaders($requester)->getJson('/api/support/cases/mine?view=conversations')
            ->assertOk()->assertJsonPath('data.0.id', $caseId)->assertJsonPath('meta.total', 1);
    }

    public function test_standalone_support_ticket_intake_is_retired(): void
    {
        [, $requester] = $this->user('help-no-ticket@example.test', '+967720000036');
        $this->withHeaders($requester)->postJson('/api/support/cases', [
            'subject' => 'Legacy ticket', 'description' => 'This obsolete intake must not create a case.',
        ])->assertStatus(410);
        $this->withHeaders($requester)->postJson('/api/support/interactions', [
            'channel' => 'ticket', 'body' => 'This obsolete channel must not create a case.', 'client_key' => (string) Str::uuid(),
        ])->assertUnprocessable()->assertJsonValidationErrors('channel');
        $this->assertDatabaseCount('support_cases', 0);
    }

    public function test_new_intake_keeps_the_previous_chat_and_handoff_projects_a_single_task(): void
    {
        [, $requester] = $this->user('support-new-chat@example.test', '+967720000081');
        $this->getJson('/api/support/cases/mine', $requester)->assertOk()->assertJsonCount(0, 'data');
        $first = ['channel' => 'human', 'client_key' => (string) Str::uuid()];
        $this->postJson('/api/support/interactions', $first, $requester)
            ->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->assertDatabaseCount('support_cases', 0);
        $this->assertDatabaseCount('support_tasks', 0);

        $first['body'] = 'هذه بداية المحادثة الأولى.';
        $firstId = $this->postJson('/api/support/interactions', $first, $requester)
            ->assertCreated()->assertJsonCount(2, 'data.messages')->json('data.id');
        $this->postJson('/api/support/interactions', $first, $requester)
            ->assertCreated()->assertJsonPath('data.id', $firstId)->assertJsonCount(2, 'data.messages');
        $secondId = $this->postJson('/api/support/interactions', [
            'channel' => 'human', 'client_key' => (string) Str::uuid(), 'body' => 'هذه محادثة منفصلة.',
        ], $requester)->assertCreated()->assertJsonCount(2, 'data.messages')->json('data.id');
        $this->assertNotSame($firstId, $secondId);
        foreach ([$firstId, $secondId] as $id) {
            $offer = $this->postJson("/api/support/cases/$id/messages", [
                'body' => 'حسابي مخترق ولم تحل المشكلة.',
            ], $requester)->assertOk()->assertJsonPath('data.assistant_handoff_state', 'offered');
            $this->postJson("/api/support/cases/$id/handoff", [
                'offer_message_id' => $offer->json('data.assistant_handoff_offer_message_id'), 'accepted' => true,
            ], $requester)->assertOk();
            $this->assertSame(1, SupportTask::query()->where('source_type', 'support_ticket')->where('source_id', $id)->count());
        }
        $this->postJson("/api/support/cases/$firstId/messages", ['body' => 'أكمل المحادثة الأولى هنا.'], $requester)
            ->assertOk()->assertJsonPath('data.id', $firstId)->assertJsonCount(6, 'data.messages');
        $this->getJson("/api/support/cases/$secondId", $requester)->assertOk()->assertJsonCount(5, 'data.messages');
        $this->assertDatabaseCount('message_threads', 0);
    }

    public function test_staff_conditional_read_audits_private_content_and_rechecks_access(): void
    {
        [, $requester] = $this->user('support-live-user@example.test', '+967720000082');
        [$agent, $staff] = $this->user('support-live-agent@example.test', '+967720000083', ['support_agent']);
        [, $outsider] = $this->user('support-live-outsider@example.test', '+967720000084');
        $caseId = $this->openConsentedSupportConversation($requester, 'بداية محادثة الدعم.')->json('data.id');
        $this->claimSupportTask($staff, 'support_ticket', $caseId);
        $url = "/api/admin/support/cases/$caseId";
        $auditCount = fn () => DB::table('audit_logs')->where('actor_user_id', $agent->id)
            ->where('action', 'support.private_case_opened')->count();
        $initial = $this->getJson($url, $staff)->assertOk()->assertJsonCount(5, 'data.messages');
        $etag = $initial->headers->get('ETag');
        $this->assertNotEmpty($etag);
        $this->assertTrue($initial->headers->hasCacheControlDirective('private'));
        $this->assertTrue($initial->headers->hasCacheControlDirective('no-store'));
        $this->assertSame(1, $auditCount());

        $this->getJson($url, $staff + ['If-None-Match' => $etag])->assertNoContent(304)->assertHeader('ETag', $etag);
        $this->getJson($url, $outsider + ['If-None-Match' => $etag])->assertForbidden();
        $this->assertSame(1, $auditCount());

        $this->postJson("/api/support/cases/$caseId/messages", ['body' => 'وصلت رسالة جديدة.'], $requester)->assertOk();
        $updated = $this->getJson($url, $staff + ['If-None-Match' => $etag])->assertOk()
            ->assertJsonPath('data.messages.5.body', 'وصلت رسالة جديدة.');
        $next = $updated->headers->get('ETag');
        $this->assertNotSame($etag, $next);
        $this->assertSame(2, $auditCount());
        $this->getJson($url, $staff + ['If-None-Match' => $next])->assertNoContent(304);
        $this->assertSame(2, $auditCount());
        $this->getJson($url, $staff)->assertOk()->assertJsonCount(6, 'data.messages');
        $this->assertSame(3, $auditCount());

        [, $unassignedStaff] = $this->user('support-live-other-agent@example.test', '+967720000085', ['support_agent']);
        $this->getJson($url, $unassignedStaff + ['If-None-Match' => $next])->assertConflict();
        $this->postJson("$url/start", [], $unassignedStaff)->assertConflict();
        $this->postJson("$url/note", ['body' => 'ملاحظة غير مسموح بها.'], $unassignedStaff)->assertConflict();
        $this->patchJson("$url/status", ['status' => 'resolved'], $unassignedStaff)->assertConflict();

        // Conversations retained from the older intake still refresh after claim.
        SupportCase::query()->findOrFail($caseId)->forceFill(['channel' => 'ticket'])->save();
        $retained = $this->getJson($url, $staff)->assertOk()->assertJsonCount(6, 'data.messages');
        $retainedEtag = $retained->headers->get('ETag');
        $this->assertNotEmpty($retainedEtag);
        $this->getJson($url, $staff + ['If-None-Match' => $retainedEtag])->assertNoContent(304);
    }

    public function test_comments_require_published_listing_and_owner_controls_edits(): void
    {
        [$advertiser,$advertiserHeaders]=$this->user('s10-ad@example.test','+967720000001');
        [, $authorHeaders]=$this->user('s10-comment@example.test','+967720000002');
        [, $otherHeaders]=$this->user('s10-other@example.test','+967720000003');
        $listing=$this->publishedListing($advertiser,'Comment listing');

        $this->getJson("/api/properties/{$listing->id}/comments")->assertOk()->assertJsonCount(0,'data');
        $created=$this->withHeaders($authorHeaders)->postJson("/api/properties/{$listing->id}/comments",['body'=>'A useful public comment.']);
        $created->assertCreated()->assertJsonPath('data.status','visible')->assertJsonPath('data.is_owner',true);
        $commentId=(int)$created->json('data.id');
        $this->getJson("/api/properties/{$listing->id}/comments")->assertJsonCount(1,'data');
        $this->withHeaders($otherHeaders)->patchJson("/api/comments/$commentId",['body'=>'Not allowed'])->assertForbidden();
        $this->withHeaders($authorHeaders)->patchJson("/api/comments/$commentId",['body'=>'Edited useful comment.'])->assertOk()->assertJsonPath('data.body','Edited useful comment.');
        $this->withHeaders($authorHeaders)->deleteJson("/api/comments/$commentId")->assertOk();
        $this->getJson("/api/properties/{$listing->id}/comments")->assertJsonCount(0,'data');

        $draft=Property::query()->create(array_merge($listing->only(['user_id','property_asset_id','title','purpose','type','price','currency','latitude','longitude']),['title'=>'Draft','status'=>'draft','review_status'=>'draft']));
        $this->withHeaders($advertiserHeaders)->postJson("/api/properties/{$draft->id}/comments",['body'=>'No comment'])->assertNotFound();
    }

    public function test_content_moderator_can_hide_and_restore_comment_with_audit(): void
    {
        [$advertiser]=$this->user('s10-mod-ad@example.test','+967720000004');
        [, $authorHeaders]=$this->user('s10-mod-author@example.test','+967720000005');
        [, $moderatorHeaders]=$this->user('s10-content-mod@example.test','+967720000006',['content_moderator']);
        $listing=$this->publishedListing($advertiser,'Moderated listing');
        $commentId=(int)$this->withHeaders($authorHeaders)->postJson("/api/properties/{$listing->id}/comments",['body'=>'Potentially abusive comment.'])->json('data.id');
        $this->withHeaders($moderatorHeaders)->postJson("/api/admin/community/comments/$commentId/hide",['reason'=>'Confirmed abusive wording.'])->assertOk();
        $this->getJson("/api/properties/{$listing->id}/comments")->assertJsonCount(0,'data');
        $this->assertDatabaseHas('audit_logs',['action'=>'community.comment_hidden','subject_id'=>$commentId]);
        $this->withHeaders($moderatorHeaders)->postJson("/api/admin/community/comments/$commentId/unhide")->assertOk();
        $this->getJson("/api/properties/{$listing->id}/comments")->assertJsonCount(1,'data');
    }

    public function test_advertiser_rating_is_one_per_rater_and_excludes_hidden_ratings(): void
    {
        [$advertiser,$advertiserHeaders]=$this->user('s10-rate-ad@example.test','+967720000007');
        [, $raterA]=$this->user('s10-rater-a@example.test','+967720000008');
        [, $raterB]=$this->user('s10-rater-b@example.test','+967720000009');
        [, $moderator]=$this->user('s10-rate-mod@example.test','+967720000010',['content_moderator']);
        $listing=$this->publishedListing($advertiser,'Rating listing');
        $this->confirmedRatingFixture($advertiser,$listing,$raterA);
        $this->confirmedRatingFixture($advertiser,$listing,$raterB);

        $this->withHeaders($advertiserHeaders)->putJson("/api/advertisers/{$advertiser->id}/rating",['rating'=>5,'property_id'=>$listing->id])->assertUnprocessable();
        $this->withHeaders($raterA)->putJson("/api/advertisers/{$advertiser->id}/rating",['rating'=>5,'comment'=>'Excellent response.','property_id'=>$listing->id])->assertCreated();
        $this->withHeaders($raterA)->putJson("/api/advertisers/{$advertiser->id}/rating",['rating'=>3,'comment'=>'Updated view.','property_id'=>$listing->id])->assertOk();
        $this->withHeaders($raterB)->putJson("/api/advertisers/{$advertiser->id}/rating",['rating'=>5,'property_id'=>$listing->id])->assertCreated();
        $this->getJson("/api/advertisers/{$advertiser->id}/ratings/summary")->assertJsonPath('data.count',2)->assertJsonPath('data.average',4);
        $ratingId=(int)AdvertiserRating::query()->where('advertiser_user_id',$advertiser->id)->where('rating',3)->value('id');
        $this->withHeaders($moderator)->postJson("/api/admin/community/ratings/$ratingId/hide",['reason'=>'Rating violated content rules.'])->assertOk();
        $this->getJson("/api/advertisers/{$advertiser->id}/ratings/summary")->assertJsonPath('data.count',1)->assertJsonPath('data.average',5);
    }

    public function test_48_hour_sla_escalates_open_cases_but_pauses_while_waiting_for_requester(): void
    {
        [, $requesterHeaders]=$this->user('s10-sla-requester@example.test','+967720000015');
        [, $agentHeaders]=$this->user('s10-sla-agent@example.test','+967720000016',['support_agent']);
        [, $managerHeaders]=$this->user('s10-sla-manager@example.test','+967720000017',['platform_admin']);
        $caseId=(int)$this->openConsentedSupportConversation($requesterHeaders, 'This case will be made overdue for the automated test.')->json('data.id');
        SupportCase::query()->whereKey($caseId)->update(['sla_due_at'=>now()->subMinute()]);
        $this->withHeaders($managerHeaders)->postJson('/api/admin/support/escalate-overdue')->assertOk()->assertJsonPath('data.escalated_count',1);
        $this->assertDatabaseHas('support_cases',['id'=>$caseId,'escalation_level'=>1,'priority'=>'urgent']);
        $this->assertDatabaseHas('support_case_events',['support_case_id'=>$caseId,'event'=>'sla_escalated']);
        $this->assertDatabaseHas('audit_logs',['action'=>'support.sla_escalated','subject_id'=>$caseId]);

        $waitingId=(int)$this->openConsentedSupportConversation($requesterHeaders, 'Support will ask the requester for more information.')->json('data.id');
        $this->claimSupportTask($agentHeaders, 'support_ticket', $waitingId);
        $this->withHeaders($agentHeaders)->patchJson("/api/admin/support/cases/$waitingId/status",['status'=>'waiting_requester'])->assertOk();
        SupportCase::query()->whereKey($waitingId)->update(['sla_due_at'=>now()->subMinute()]);
        $this->withHeaders($managerHeaders)->postJson('/api/admin/support/escalate-overdue')->assertOk()->assertJsonPath('data.escalated_count',0);
        $this->assertNull(SupportCase::query()->findOrFail($waitingId)->escalated_at);
    }

    public function test_support_history_is_immutable_and_actor_snapshot_survives_account_deletion(): void
    {
        [, $requesterHeaders]=$this->user('s10-history-requester@example.test','+967720000018');
        [$agent,$agentHeaders]=$this->user('s10-history-agent@example.test','+967720000019',['support_agent']);
        $caseId=(int)$this->openConsentedSupportConversation($requesterHeaders, 'Immutable support history test case.')->json('data.id');
        $this->claimSupportTask($agentHeaders, 'support_ticket', $caseId);
        $this->withHeaders($agentHeaders)->postJson("/api/admin/support/cases/$caseId/reply",['body'=>'Snapshot reply from support.'])->assertOk();
        $message=DB::table('support_case_messages')->where('support_case_id',$caseId)->where('actor_user_id',$agent->id)->first();
        $event=DB::table('support_case_events')->where('support_case_id',$caseId)->where('event','staff_replied')->first();
        $this->assertNotNull($message);$this->assertNotNull($event);$this->assertSame($agent->name,$message->actor_name_snapshot);$this->assertSame($agent->name,$event->actor_name_snapshot);
        User::query()->whereKey($agent->id)->delete();
        $this->assertSame($agent->id,(int)DB::table('support_case_messages')->where('id',$message->id)->value('actor_user_id'));
        $this->assertSame($agent->id,(int)DB::table('support_case_events')->where('id',$event->id)->value('actor_user_id'));
        $messageFailed=false;try{DB::table('support_case_messages')->where('id',$message->id)->update(['body'=>'tampered']);}catch(\Throwable){$messageFailed=true;}
        $eventFailed=false;try{DB::table('support_case_events')->where('id',$event->id)->delete();}catch(\Throwable){$eventFailed=true;}
        $this->assertTrue($messageFailed);$this->assertTrue($eventFailed);
    }

    public function test_property_detail_exposes_advertiser_rating_and_public_comment_count(): void
    {
        [$advertiser]=$this->user('s10-detail-ad@example.test','+967720000020');
        [, $viewerHeaders]=$this->user('s10-detail-viewer@example.test','+967720000021');
        $listing=$this->publishedListing($advertiser,'Community detail');
        $this->confirmedRatingFixture($advertiser,$listing,$viewerHeaders);
        $this->withHeaders($viewerHeaders)->postJson("/api/properties/{$listing->id}/comments",['body'=>'Visible comment.'])->assertCreated();
        $this->withHeaders($viewerHeaders)->putJson("/api/advertisers/{$advertiser->id}/rating",['rating'=>4,'property_id'=>$listing->id])->assertCreated();
        $this->getJson("/api/properties/{$listing->id}")->assertOk()
            ->assertJsonPath('data.advertiser.id',$advertiser->id)
            ->assertJsonPath('data.advertiser.rating_average',4)
            ->assertJsonPath('data.advertiser.rating_count',1)
            ->assertJsonPath('data.community.comments_count',1);
    }

    private function confirmedRatingFixture(User $advertiser, Property $property, array $headers): void
    {
        $plain=substr($headers['Authorization'],7);
        $customer=\App\Models\ApiToken::query()->where('token_hash',hash('sha256',$plain))->value('user_id');
        $thread=\App\Models\MessageThread::query()->create(['property_id'=>$property->id,'started_by_user_id'=>$customer,'conversation_key'=>'rating-fixture:'.$property->id.':'.$customer,'last_message_at'=>now()]);
        \App\Models\BrokerDealOutcome::query()->create(['reference'=>'TEST-RATING-'.$thread->id,'property_id'=>$property->id,'message_thread_id'=>$thread->id,
            'advertiser_user_id'=>$advertiser->id,'customer_user_id'=>$customer,'status'=>'confirmed','transaction_type'=>$property->purpose,
            'basis_amount'=>$property->price,'currency'=>$property->currency,'snapshot'=>['property_title'=>$property->title,'advertiser_name'=>$advertiser->name,'customer_name'=>'Test customer'],
            'advertiser_confirmed_at'=>now(),'customer_confirmed_at'=>now(),'confirmed_at'=>now()]);
    }

    private function user(string $email,string $phone,array $roles=[]): array
    {
        $user=User::query()->create(['name'=>'Stage 10 User','email'=>$email,'phone'=>$phone,'phone_verified_at'=>now(),'account_status'=>User::STATUS_ACTIVE,'password'=>Hash::make('StrongPass123!')]);
        $sync=[];foreach(array_unique(array_merge(['registered_user'],$roles)) as $key){$role=Role::query()->where('key',$key)->firstOrFail();$sync[$role->id]=['assigned_by_user_id'=>null,'created_at'=>now()];}$user->roles()->sync($sync);
        $plain='re10_'.substr(hash('sha512',$email),0,78);$user->apiTokens()->create(['name'=>'stage10-test','token_hash'=>hash('sha256',$plain),'token_prefix'=>substr($plain,0,12),'expires_at'=>now()->addHour()]);
        return [$user,['Authorization'=>'Bearer '.$plain,'Accept'=>'application/json']];
    }

    private function publishedListing(User $advertiser,string $title): Property
    {
        $asset=PropertyAsset::query()->create([
            'created_by_user_id'=>$advertiser->id,'identity_hash'=>hash('sha256',$advertiser->email.'|'.$title),'identity_version'=>1,
            'property_type'=>'house','canonical_address'=>'Stage 10 Address','canonical_latitude'=>15.3694,'canonical_longitude'=>44.1910,
            'area_m2'=>220,'bedrooms'=>4,'bathrooms'=>3,'status'=>'active',
        ]);
        return Property::query()->create([
            'user_id'=>$advertiser->id,'property_asset_id'=>$asset->id,'owner_key'=>null,'title'=>$title,'description'=>'Stage 10 published listing',
            'purpose'=>'sale','type'=>'house','price'=>55000000,'currency'=>'YER','area_m2'=>220,'bedrooms'=>4,'bathrooms'=>3,
            'address'=>'Stage 10 Address','latitude'=>15.3694,'longitude'=>44.1910,'status'=>'published','review_status'=>'approved','published_at'=>now(),
            'contact_phone'=>'+967700000000','contact_whatsapp'=>'+967700000000',
        ]);
    }

    private function claimSupportTask(array $headers, string $type, int $sourceId): void
    {
        $queue=$this->withHeaders($headers)->getJson("/api/admin/workspace/tasks?scope=inbox&type=$type")->assertOk();
        $task=collect($queue->json('data'))->first(fn(array $item):bool=>(int)$item['source_id']===$sourceId);
        $this->assertNotNull($task);
        $this->withHeaders($headers)->postJson('/api/admin/workspace/tasks/'.(int)$task['id'].'/claim')->assertOk();
    }
}
