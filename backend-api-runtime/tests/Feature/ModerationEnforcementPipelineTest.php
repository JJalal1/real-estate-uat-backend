<?php

namespace Tests\Feature;

use App\Models\ListingComment;
use App\Models\CloudTaskEvent;
use App\Models\MessageThread;
use App\Models\ModerationEnforcementSanction;
use App\Models\ModerationViolation;
use App\Models\Property;
use App\Models\SupportModerationAction;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\ApiTokenService;
use App\Services\CloudTaskTransport;
use App\Services\ContentModeration\ContentModerationService;
use App\Services\ContentModeration\EnforcementPolicy;
use App\Services\ContentModeration\PenaltyEnforcement;
use App\Services\ContentModeration\ViolationLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ModerationEnforcementPipelineTest extends TestCase
{
    use RefreshDatabase;

    public function test_real_scoped_actions_hide_one_item_block_writes_and_expire_independently(): void
    {
        $author = $this->account();
        $viewer = $this->account();
        $reviewer = $this->account();
        $headers = $this->headers($author);
        $property = $this->publishedListing($viewer);
        $comment = $this->comment($property, $author, 'محتوى اصطناعي تحقق منه الموظف');
        $valid = $this->comment($property, $author, 'الدلال لم يلتزم بالاتفاق');
        $thread = $this->thread($author, $viewer);
        $message = ['body' => 'رسالة اصطناعية سليمة', 'client_message_id' => 'reliable-retry-1'];
        $this->postJson("/api/messages/threads/{$thread->id}/messages", $message, $headers)->assertCreated();

        $revision = $this->rules($reviewer, $author, [
            'warning' => [3, 0], 'hide_content' => [3, 3], 'restrict_comments' => [3, 2],
            'restrict_messages' => [3, 2], 'restrict_publication' => [3, 3],
        ]);
        $enforcement = app(PenaltyEnforcement::class);
        $verified = $this->verification($author, $reviewer, $revision, $comment);
        $enforcement->reconcile($author->id, $verified->id);
        $enforcement->reconcile($author->id, $verified->id);
        $this->artisan('moderation:reconcile-enforcement')->assertSuccessful();
        $this->assertDatabaseCount('moderation_enforcement_sanctions', 5);
        $this->assertSame(5, UserNotification::query()->where('type', 'support_moderation')->count());
        $this->assertSame('visible', $comment->fresh()->status);

        $this->getJson("/api/properties/{$property->id}/comments")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $valid->id);
        $this->postJson("/api/properties/{$property->id}/comments", ['body' => 'طلب كتابة جديد'], $headers)
            ->assertForbidden()->assertJsonPath('scope', 'comments');
        $this->postJson("/api/messages/threads/{$thread->id}/messages", $message, $headers)->assertOk();
        $this->postJson("/api/messages/threads/{$thread->id}/messages", ['body' => 'رسالة جديدة'], $headers)
            ->assertForbidden()->assertJsonPath('scope', 'messaging');
        $this->postJson('/api/properties', [], $headers)->assertForbidden()->assertJsonPath('scope', 'publication');

        $this->travel(2)->hours();
        $enforcement->sweep();
        $this->assertSame(2, ModerationEnforcementSanction::query()->where('end_reason', 'expired')->count());
        $this->postJson("/api/properties/{$property->id}/comments", ['body' => 'عاد التعليق بعد نهاية تقييده'], $headers)->assertCreated();
        $this->postJson('/api/properties', [], $headers)->assertForbidden()->assertJsonPath('scope', 'publication');
        $this->getJson("/api/properties/{$property->id}/comments")->assertOk()->assertJsonCount(2, 'data');

        $this->travel(2)->hours();
        $enforcement->sweep();
        $this->getJson("/api/properties/{$property->id}/comments")->assertOk()->assertJsonCount(3, 'data');
        $this->assertFalse($author->fresh()->hasPublicationRestriction());
        $this->assertSame(4, ModerationEnforcementSanction::query()->where('end_reason', 'expired')->count());
        $enforcement->sweep();
        $this->assertSame(4, UserNotification::query()->where('title', SupportModerationAction::LIFT_NOTICE_TITLE)->count());
    }

    public function test_suspension_preserves_own_support_finance_and_erasure_when_and_only_when_automatic(): void
    {
        $user = $this->account();
        $reviewer = $this->account();
        $other = $this->account();
        $revision = $this->rules($reviewer, $user, ['suspend_account' => [3, 2], 'warning' => [3, 0]]);
        $verified = $this->verification($user, $reviewer, $revision);
        $enforcement = app(PenaltyEnforcement::class);
        $enforcement->reconcile($user->id, $verified->id);
        $sanction = ModerationEnforcementSanction::query()->where('action', 'suspend_account')->sole();
        $noticeId = $sanction->support_moderation_action_id;
        $headers = $this->headers($user);
        $this->getJson('/api/auth/me', $headers)->assertOk()
            ->assertJsonPath('data.user.automatic_account_suspension', true)
            ->assertJsonPath('data.user.temporary_account_suspension_id', $noticeId);
        $this->getJson("/api/support/moderation/$noticeId", $headers)->assertOk()
            ->assertJsonPath('data.automatic', true)->assertJsonPath('data.can_request_review', true);
        $this->getJson("/api/support/moderation/$noticeId", $this->headers($other))->assertNotFound();
        $this->getJson('/api/support/help', $headers)->assertOk();
        $this->getJson('/api/finance/account', $headers)->assertOk();
        $this->getJson('/api/account/deletion-overview', $headers)->assertOk();
        $this->getJson('/api/messages/threads', $headers)->assertForbidden()->assertJsonPath('notice_id', $noticeId);
        $warning = UserNotification::query()->where('title', 'تنبيه بشأن قواعد المحتوى')->sole();
        $this->postJson('/api/notifications/'.$warning->id.'/open', [], $headers)->assertOk()
            ->assertJsonPath('data.title', $warning->title)->assertJsonMissingPath('data.data.active_account_suspension');
        $suspensionNotice = UserNotification::query()->where('entity_id', $noticeId)->where('type', 'support_moderation')->sole();
        $this->postJson('/api/notifications/'.$suspensionNotice->id.'/open', [], $headers)->assertOk()
            ->assertJsonPath('data.data.active_account_suspension', true)->assertJsonPath('data.data.ends_at', $sanction->expires_at->toIso8601String());

        $manual = SupportModerationAction::query()->create([
            'user_id' => $user->id, 'actor_user_id' => $reviewer->id, 'scope' => 'account',
            'reason' => 'قرار بشري مستقل للاختبار', 'expires_at' => now()->addHours(8),
        ]);
        $this->getJson('/api/support/help', $headers)->assertForbidden();
        $this->travel(3)->hours();
        $enforcement->sweep();
        $this->assertNotNull($sanction->fresh()->ended_at);
        $this->assertNull($manual->fresh()->lifted_at);
        $this->getJson('/api/messages/threads', $headers)->assertForbidden()->assertJsonPath('notice_id', $manual->id);
    }

    public function test_reconciles_confirmed_but_undelivered_decision_and_reverses_only_its_affected_basis(): void
    {
        $user = $this->account();
        $reviewer = $this->account();
        $other = $this->account();
        $revision = $this->rules($reviewer, $user, ['restrict_comments' => [4, 24], 'restrict_messages' => [3, 24]]);
        $basis = $this->verification($user, $reviewer, $revision, points: 1);
        $trigger = $this->verification($user, $reviewer, $revision);
        $this->artisan('moderation:reconcile-enforcement')->assertSuccessful();
        $this->assertDatabaseCount('moderation_enforcement_sanctions', 2);

        // A corrected prior occurrence is not the trigger but changes the active threshold basis.
        DB::transaction(fn () => app(ViolationLedger::class)->void($basis, $other));
        $this->artisan('moderation:reconcile-enforcement')->assertSuccessful();
        $this->assertDatabaseHas('moderation_enforcement_sanctions', ['violation_id' => $trigger->id,
            'action' => 'restrict_comments', 'end_reason' => 'basis_ended']);
        $this->assertDatabaseHas('moderation_enforcement_sanctions', ['violation_id' => $trigger->id,
            'action' => 'restrict_messages', 'ended_at' => null]);

        DB::transaction(fn () => app(ViolationLedger::class)->void($trigger, $other));
        $this->artisan('moderation:reconcile-enforcement')->assertSuccessful();
        $this->assertDatabaseHas('moderation_enforcement_sanctions', ['violation_id' => $trigger->id,
            'action' => 'restrict_messages', 'end_reason' => 'appeal_reversed']);
        $this->assertSame(0, ModerationViolation::query()->countable()->count());
    }

    public function test_hard_switch_isolation_and_emergency_stop_prevent_real_or_replayed_enforcement(): void
    {
        $user = $this->account();
        $nonSynthetic = $this->account();
        $reviewer = $this->account();
        $revision = $this->rules($reviewer, $user, ['suspend_account' => [1, 2]]);
        $engine = app(PenaltyEnforcement::class);
        $verified = $this->verification($user, $reviewer, $revision);
        config(['content_moderation.enforcement_enabled' => false]);
        $engine->reconcile($user->id, $verified->id);
        config(['content_moderation.enforcement_enabled' => true]);
        $engine->reconcile($user->id, $verified->id);
        $outside = $this->verification($nonSynthetic, $reviewer, $revision);
        $engine->reconcile($nonSynthetic->id, $outside->id);

        $pending = $this->verification($user, $reviewer, $revision);
        $stopped = app(EnforcementPolicy::class)->emergency($this->request($reviewer), $revision, true, 'إيقاف اصطناعي أثناء الفحص المعزول');
        $engine->reconcile($user->id, $pending->id);
        $recent = $this->verification($user, $reviewer, $stopped->revision);
        $engine->reconcile($user->id, $recent->id);
        $this->assertDatabaseCount('moderation_enforcement_sanctions', 0);
        $this->assertDatabaseCount('moderation_violations', 4);
    }

    public function test_signed_deadline_event_is_replay_safe(): void
    {
        $user = $this->account();
        $reviewer = $this->account();
        $revision = $this->rules($reviewer, $user, ['restrict_messages' => [3, 1]]);
        config(['cloud_events.dispatch' => true, 'cloud_events.moderation' => true,
            'cloud_events.signing_key' => str_repeat('isolated-fixture-', 3)]);
        $verified = $this->verification($user, $reviewer, $revision);
        app(PenaltyEnforcement::class)->reconcile($user->id, $verified->id);
        $event = CloudTaskEvent::query()->where('kind', PenaltyEnforcement::DEADLINE_EVENT)->sole();
        $this->assertSame(['sanction_id' => ModerationEnforcementSanction::query()->sole()->id], $event->payload);

        $this->travel(2)->hours();
        config(['cloud_events.worker_only' => true, 'cloud_events.receive' => true]);
        $payload = ['id' => $event->id, 'delivery' => $event->delivery];
        $signature = app(CloudTaskTransport::class)->signature($event->id, $event->delivery);
        $this->postJson('/api/internal/cloud-events', $payload)->assertForbidden();
        $this->postJson('/api/internal/cloud-events', $payload, ['X-Aqer-Event-Signature' => $signature])->assertNoContent();
        $this->postJson('/api/internal/cloud-events', $payload, ['X-Aqer-Event-Signature' => $signature])->assertNoContent();
        $this->assertSame('expired', ModerationEnforcementSanction::query()->sole()->end_reason);
        $this->assertSame(1, UserNotification::query()->where('title', SupportModerationAction::LIFT_NOTICE_TITLE)->count());
    }

    public function test_pausing_and_resuming_preserves_the_existing_rule_version_and_verified_points(): void
    {
        $user = $this->account();
        $reviewer = $this->account();
        $revision = $this->rules($reviewer, $user, ['restrict_comments' => [2, 1]]);
        $engine = app(PenaltyEnforcement::class);
        $first = $this->verification($user, $reviewer, $revision, points: 1);
        $engine->reconcile($user->id, $first->id);
        $this->assertDatabaseCount('moderation_enforcement_sanctions', 0);

        $policy = app(EnforcementPolicy::class);
        $stopped = $policy->emergency($this->request($reviewer), $revision, true, 'إيقاف معزول في الاختبار');
        $resumed = $policy->emergency($this->request($reviewer), $stopped->revision, false, 'استئناف معزول في الاختبار');
        $this->assertSame($revision, $resumed->rules_revision);
        $new = $this->verification($user, $reviewer, $resumed->rules_revision, points: 1);
        $engine->reconcile($user->id, $new->id);

        $sanction = ModerationEnforcementSanction::query()->sole();
        $this->assertSame($resumed->revision, (int) $sanction->policy_revision);
        $this->assertSame([$first->id, $new->id], $sanction->basis_violation_ids);
    }

    private function rules(User $reviewer, User $synthetic, array $actions): int
    {
        config(['content_moderation.enforcement_enabled' => true, 'content_moderation.enforcement_mode' => 'isolated',
            'content_moderation.synthetic_user_ids' => '0, '.$synthetic->id, 'push.enabled' => false]);
        $rules = EnforcementPolicy::REFERENCE_ACTIONS;
        foreach ($actions as $action => [$threshold, $hours]) {
            $rules[$action] = ['enabled' => true, 'threshold' => $threshold, 'duration_hours' => $hours];
        }

        return app(EnforcementPolicy::class)->update($this->request($reviewer), 1,
            ['severities' => EnforcementPolicy::REFERENCE_SEVERITIES, 'actions' => $rules], true,
            'إعداد اصطناعي معزول لاختبار الإنفاذ')->revision;
    }

    private function verification(User $user, User $reviewer, int $revision, ?ListingComment $comment = null, int $points = 3): ModerationViolation
    {
        return ModerationViolation::query()->create([
            'user_id' => $user->id, 'confirmed_by_user_id' => $reviewer->id,
            'source_type' => $comment ? 'support_report' : 'public_review',
            'source_id' => ModerationViolation::query()->count() + 1,
            'content_type' => $comment ? 'comment' : 'public_text', 'content_id' => $comment?->id,
            'fingerprint' => hash('sha256', (string) Str::uuid()), 'published_evidence' => $comment !== null,
            'content_fingerprint' => $comment ? app(ContentModerationService::class)->fingerprint(['body' => $comment->body]) : null,
            'severity' => 'moderate', 'points' => $points, 'rules_version' => $revision,
            'confirmed_at' => now(), 'expires_at' => now()->addDays(10),
        ]);
    }

    private function account(): User
    {
        return User::factory()->create(['account_status' => 'active', 'phone_verified_at' => now()]);
    }

    private function request(User $user): Request
    {
        return Request::create('/')->setUserResolver(fn () => $user);
    }

    private function headers(User $user): array
    {
        $token = app(ApiTokenService::class)->issue($user, $this->request($user), 'test')['plain_text_token'];
        return ['Authorization' => 'Bearer '.$token];
    }

    private function publishedListing(User $owner): Property
    {
        return Property::query()->create([
            'user_id' => $owner->id, 'title' => 'عقار اصطناعي', 'description' => 'عقار اصطناعي لاختبار الإنفاذ',
            'type' => 'apartment', 'purpose' => 'sale', 'price' => 1000000, 'currency' => 'YER',
            'latitude' => 15.35, 'longitude' => 44.2, 'status' => 'published', 'review_status' => 'approved',
        ]);
    }

    private function comment(Property $property, User $user, string $body): ListingComment
    {
        return ListingComment::query()->create([
            'property_id' => $property->id, 'author_user_id' => $user->id, 'author_name_snapshot' => $user->name,
            'body' => $body, 'status' => 'visible',
        ]);
    }

    private function thread(User $first, User $second): MessageThread
    {
        $thread = MessageThread::query()->create(['conversation_key' => 'moderation-isolation-fixture']);
        foreach ([$first, $second] as $actor) {
            $thread->participants()->create(['user_id' => $actor->id, 'user_name_snapshot' => $actor->name]);
        }
        return $thread;
    }
}
