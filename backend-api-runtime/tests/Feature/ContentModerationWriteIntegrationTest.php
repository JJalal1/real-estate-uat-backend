<?php

namespace Tests\Feature;

use App\Models\AccountVerificationProfile;
use App\Models\AdvertiserRating;
use App\Models\BrokerDealOutcome;
use App\Models\ContentModerationCatalog;
use App\Models\ContentModerationEvent;
use App\Models\ContentModerationRule;
use App\Models\ListingComment;
use App\Models\MessageThread;
use App\Models\PrivateMessage;
use App\Models\Property;
use App\Models\PropertyAsset;
use App\Models\Role;
use App\Models\User;
use App\Services\ContentModeration\CatalogDefaults;
use App\Services\ContentModeration\ContentModerationService;
use App\Services\ContentModeration\ModerationCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ContentModerationWriteIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public'); Storage::fake('local');
        config(['content_moderation.enabled' => true, 'gemini.enabled' => false]);
        Cache::flush();
        ContentModerationRule::query()->delete();
        foreach ([['mask', 'insults'], ['block', 'sexual'], ['review', 'harassment']] as [$word, $category]) {
            ContentModerationRule::query()->create(['key' => 'fixture-'.$word, 'kind' => 'literal',
                'category' => $category, 'language' => 'en', 'pattern' => $word.'token',
                'surfaces' => [], 'enabled' => true, 'evasion' => true]);
        }
        ContentModerationCatalog::query()->whereKey(1)->update([
            'revision' => 2, 'surfaces' => array_fill_keys(array_keys(CatalogDefaults::LABELS), true),
            'policies' => CatalogDefaults::policies(),
        ]);
        app(ModerationCatalog::class)->invalidate();
    }

    public function test_comment_mask_is_authoritative_and_block_preserves_original_record(): void
    {
        [$owner] = $this->actor('listing-owner'); [, $headers] = $this->actor('commenter');
        $property = $this->listing($owner);
        $url = "/api/properties/{$property->id}/comments";
        $id = $this->withHeaders($headers)->postJson($url, ['body' => 'نص masktoken آمن'])
            ->assertCreated()->assertJsonPath('data.body', 'نص ********* آمن')
            ->assertJsonPath('moderation.action', 'hide')->json('data.id');
        $before = ListingComment::findOrFail($id)->toArray();
        $this->patchJson("/api/comments/$id", ['body' => 'blocktoken'])
            ->assertUnprocessable()->assertJsonPath('code', 'content_moderation_blocked')->assertJsonValidationErrors('body');
        $this->assertSame($before, ListingComment::findOrFail($id)->toArray());
        $this->assertDatabaseCount('listing_comments', 1);
        $this->assertDatabaseHas('content_moderation_events', ['action' => 'block', 'status' => 'blocked']);
        $this->assertStringNotContainsString('blocktoken', DB::table('audit_logs')->get()->toJson());
        $this->assertStringNotContainsString('blocktoken', DB::table('content_moderation_events')->get()->toJson());
    }

    public function test_review_is_deduplicated_owner_bound_and_applied_only_by_original_route(): void
    {
        [$owner] = $this->actor('review-listing'); [$author, $headers] = $this->actor('review-author');
        [, $other] = $this->actor('review-other'); [, $admin] = $this->actor('review-admin', true);
        $property = $this->listing($owner); $url = "/api/properties/{$property->id}/comments";
        $legacy = array_diff_key($headers, ['X-Aqari-UGC' => true]);
        $this->postJson($url, ['body' => 'reviewtoken في سياق صحيح'], $legacy)->assertUnprocessable()
            ->assertJsonPath('code', 'content_moderation_client_upgrade_required')->assertJsonMissingPath('moderation');
        $this->assertDatabaseCount('content_moderation_events', 0);
        $this->assertDatabaseCount('listing_comments', 0);
        $eventId = $this->withHeaders($headers)->postJson($url, ['body' => 'reviewtoken في سياق صحيح'])
            ->assertStatus(202)->assertJsonPath('code', 'content_moderation_review_required')->json('moderation.event_id');
        $this->postJson($url, ['body' => 'reviewtoken في سياق صحيح'])->assertStatus(202)->assertJsonPath('moderation.event_id', $eventId);
        $this->assertDatabaseCount('content_moderation_events', 1); $this->assertDatabaseCount('listing_comments', 0);
        $this->withHeaders($other)->getJson("/api/content-moderation/submissions/$eventId")->assertNotFound();
        $this->withHeaders($headers)->getJson("/api/content-moderation/submissions/$eventId")->assertOk()->assertJsonPath('data.status', 'pending');
        $stored = DB::table('content_moderation_events')->where('id', $eventId)->value('pending_fields');
        $this->assertStringNotContainsString('reviewtoken', $stored);
        $this->approve($admin, $eventId);
        $this->assertDatabaseCount('listing_comments', 0);
        $this->withHeaders($headers)->getJson("/api/content-moderation/submissions/$eventId")->assertOk()->assertJsonPath('data.can_retry', true);
        $id = $this->postJson($url, ['body' => 'reviewtoken في سياق صحيح'])->assertCreated()
            ->assertJsonPath('moderation.reason', 'human_approved')->json('data.id');
        $event = ContentModerationEvent::findOrFail($eventId);
        $this->assertSame('applied', $event->status); $this->assertNull($event->pending_fields);
        $this->assertSame($id, $event->subject_id); $this->assertSame($author->id, $event->actor_user_id);
        // A new create cannot reuse the approval consumed by an existing target.
        $this->postJson($url, ['body' => 'reviewtoken في سياق صحيح'])->assertStatus(202);
    }

    public function test_review_approval_never_restores_a_manually_hidden_comment(): void
    {
        [$owner] = $this->actor('hidden-owner'); [$author, $headers] = $this->actor('hidden-author');
        [, $admin] = $this->actor('hidden-admin', true); $property = $this->listing($owner);
        $comment = ListingComment::create(['property_id' => $property->id, 'author_user_id' => $author->id,
            'author_name_snapshot' => $author->name, 'body' => 'النص السابق', 'status' => 'hidden', 'moderation_reason' => 'قرار مراجعة سابق']);
        $url = "/api/comments/{$comment->id}";
        $event = $this->withHeaders($headers)->patchJson($url, ['body' => 'reviewtoken جديد'])
            ->assertStatus(202)->json('moderation.event_id');
        $this->assertSame('النص السابق', $comment->fresh()->body);
        $this->approve($admin, $event);
        $this->withHeaders($headers)->patchJson($url, ['body' => 'reviewtoken جديد'])->assertOk();
        $this->assertSame('hidden', $comment->fresh()->status);
        $this->assertSame('قرار مراجعة سابق', $comment->fresh()->moderation_reason);
    }

    public function test_target_change_before_human_decision_is_a_conflict(): void
    {
        [$author, $headers] = $this->actor('stale-author'); [, $admin] = $this->actor('stale-admin', true);
        $event = $this->withHeaders($headers)->patchJson('/api/auth/profile', ['name' => 'reviewtoken الاسم الكامل'])
            ->assertStatus(202)->json('moderation.event_id');
        $author->forceFill(['name' => 'اسم جديد موثق'])->save();
        $this->withHeaders($admin)->postJson("/api/admin/content-moderation/events/$event/decision", [
            'expected_revision' => 1, 'decision' => 'approve', 'reason' => 'context_allowed',
        ])->assertConflict();
        $this->assertDatabaseHas('content_moderation_events', ['id' => $event, 'status' => 'pending']);
    }

    public function test_private_mask_retry_is_idempotent_and_events_cannot_reveal_conversations(): void
    {
        [$owner, $ownerHeaders] = $this->actor('message-owner'); [, $headers] = $this->actor('message-buyer');
        [, $admin] = $this->actor('message-admin', true); $property = $this->listing($owner);
        $thread = $this->withHeaders($headers)->postJson("/api/properties/{$property->id}/conversation")->assertCreated()->json('data.id');
        $url = "/api/messages/threads/$thread/messages";
        $payload = ['body' => 'سياق خاص masktoken', 'client_message_id' => 'moderation-retry-0001'];
        $id = $this->postJson($url, $payload)->assertCreated()->assertJsonPath('data.body', 'سياق خاص *********')->json('data.id');
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson($url, $payload + ['property_id' => null])->assertConflict();
        $this->postJson($url, array_replace($payload, ['body' => 'نص آخر']))->assertConflict();
        $this->postJson($url, ['body' => 'reviewtoken سياق خاص حساس'])->assertUnprocessable()
            ->assertJsonPath('code', 'content_moderation_private_review_required');
        $this->postJson($url, ['body' => 'blocktoken رسالة خاصة'])->assertUnprocessable();
        $this->assertDatabaseCount('private_messages', 1); $this->assertDatabaseCount('conversation_reports', 0);
        $this->assertSame(1, DB::table('user_notifications')->where('user_id', $owner->id)->where('type', 'message_received')->count());
        foreach (ContentModerationEvent::where('is_private', true)->get() as $event) {
            foreach (['actor_user_id', 'subject_type', 'subject_id', 'pending_fields', 'input_hash', 'expected_subject_hash'] as $field) $this->assertNull($event->$field);
            $this->withHeaders($admin)->getJson("/api/admin/content-moderation/events/{$event->id}")->assertNotFound();
        }
        $raw = DB::table('content_moderation_events')->get()->toJson().DB::table('audit_logs')->get()->toJson();
        foreach (['سياق خاص', 'reviewtoken', 'blocktoken', 'masktoken'] as $secret) $this->assertStringNotContainsString($secret, $raw);
        $this->withHeaders($ownerHeaders)->getJson("/api/messages/threads/$thread")->assertOk()->assertJsonPath('data.messages.0.body', 'سياق خاص *********');
        $this->assertStringNotContainsString('moderation_input_hash', PrivateMessage::findOrFail($id)->toJson());
    }

    public function test_ratings_still_require_confirmed_deal_and_never_lose_previous_rating_on_review(): void
    {
        [$owner] = $this->actor('rating-owner'); [$rater, $headers] = $this->actor('rating-rater');
        $property = $this->listing($owner); $url = "/api/advertisers/{$owner->id}/rating";
        $this->withHeaders($headers)->putJson($url, ['rating' => 5, 'comment' => 'masktoken'])->assertUnprocessable()->assertJsonValidationErrors('advertiser');
        $this->assertDatabaseCount('content_moderation_events', 0);
        $thread = MessageThread::create(['property_id' => $property->id, 'started_by_user_id' => $rater->id, 'conversation_key' => 'cm-rating-fixture']);
        BrokerDealOutcome::create(['reference' => 'CM-RATING-1', 'property_id' => $property->id, 'message_thread_id' => $thread->id,
            'advertiser_user_id' => $owner->id, 'customer_user_id' => $rater->id, 'status' => 'confirmed', 'transaction_type' => 'sale',
            'basis_amount' => $property->price, 'currency' => 'YER', 'snapshot' => [], 'confirmed_at' => now(),
            'advertiser_confirmed_at' => now(), 'customer_confirmed_at' => now()]);
        $this->putJson($url, ['rating' => 4, 'comment' => 'masktoken'])->assertCreated()->assertJsonPath('data.my_rating.comment', '*********');
        $this->putJson($url, ['rating' => 1, 'comment' => 'reviewtoken'])->assertStatus(202);
        $rating = AdvertiserRating::sole(); $this->assertSame(4, $rating->rating); $this->assertSame('*********', $rating->comment);
    }

    public function test_profile_names_biographies_and_development_text_use_explicit_fields(): void
    {
        [$user, $headers] = $this->actor('public-profile');
        $this->withHeaders($headers)->patchJson('/api/auth/profile', ['name' => 'blocktoken اسم كامل'])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertSame('Synthetic public profile', $user->fresh()->name);
        $this->patchJson('/api/broker/profile', ['bio' => 'سيرة masktoken'])
            ->assertOk()->assertJsonPath('data.bio', 'سيرة *********');
        [, $admin] = $this->actor('development-admin', true);
        $this->withHeaders($admin)->postJson('/api/admin/developments/developers', [
            'name' => 'blocktoken شركة', 'slug' => 'safe-developer', 'status' => 'active',
        ])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson('/api/admin/developments/developers', [
            'name' => 'شركة عقارية', 'description' => 'وصف masktoken', 'slug' => 'blocktoken-slug', 'status' => 'active',
        ])->assertCreated()->assertJsonPath('data.description', 'وصف *********')->assertJsonPath('data.slug', 'blocktoken-slug');
    }

    public function test_authentication_secrets_are_never_scanned_or_saved_to_moderation(): void
    {
        $this->flushHeaders()->postJson('/api/auth/register', [
            'name' => 'اسم اختبار صالح', 'email' => 'blocktoken@example.test', 'phone' => '+967770123456',
            'password' => 'blocktoken-Strong-123', 'password_confirmation' => 'blocktoken-Strong-123',
        ])->assertCreated();
        $raw = DB::table('content_moderation_events')->get()->toJson();
        $this->assertStringNotContainsString('blocktoken', $raw);
        $this->assertStringNotContainsString('770123456', $raw);
        $this->assertDatabaseMissing('content_moderation_events', ['action' => 'block']);
        $this->postJson('/api/auth/login', ['login' => 'blocktoken@example.test', 'password' => 'blocktoken-Strong-123'])->assertOk();
    }

    public function test_anonymous_name_review_cannot_create_an_account_or_an_unowned_review_queue(): void
    {
        $users = User::query()->count();
        $this->flushHeaders()->postJson('/api/auth/register', [
            'name' => 'اسم reviewtoken اصطناعي صالح', 'email' => 'anonymous-review@example.test',
            'phone' => '+967770234567', 'password' => 'Synthetic-Secret-123!',
            'password_confirmation' => 'Synthetic-Secret-123!',
        ])->assertUnprocessable()->assertJsonValidationErrors('name')
            ->assertJsonPath('code', 'content_moderation_review_requires_identity')
            ->assertJsonPath('moderation.event_id', null);
        $this->assertSame($users, User::query()->count());
        $this->assertDatabaseCount('content_moderation_events', 0);
    }

    public function test_listing_block_keeps_images_draft_and_financial_terms_unchanged(): void
    {
        [$owner, $headers] = $this->actor('editor-owner', professional: true);
        $property = $this->listing($owner); $property->forceFill(['status' => 'draft', 'review_status' => 'draft'])->save();
        $property->images()->create(['path' => 'properties/kept.png', 'sort_order' => 0]);
        $before = $property->fresh()->toArray();
        $this->withHeaders($headers)->postJson("/api/properties/{$property->id}", ['title' => 'blocktoken عنوان'])
            ->assertUnprocessable()->assertJsonValidationErrors('title');
        $this->assertSame($before, $property->fresh()->toArray());
        $this->assertSame(1, $property->images()->count());
        $this->assertDatabaseCount('property_platform_receivables', 0);
        $this->assertDatabaseCount('property_financial_ledger_lines', 0);
    }

    public function test_nested_rental_special_text_is_moderated_without_scanning_or_changing_months(): void
    {
        [$owner, $headers] = $this->actor('rent-owner', professional: true); $property = $this->listing($owner);
        $property->forceFill(['purpose' => 'rent', 'monthly_rent' => 100000, 'status' => 'draft', 'review_status' => 'draft'])->save();
        $conditions = [['kind' => 'advance', 'months' => 2], ['kind' => 'special', 'text' => 'blocktoken شرط']];
        $this->withHeaders($headers)->postJson("/api/properties/{$property->id}", ['rental_conditions' => $conditions])
            ->assertUnprocessable()->assertJsonValidationErrors('rental_conditions.1.text');
        $this->assertNull($property->fresh()->rental_conditions);
        $conditions[1]['text'] = 'masktoken شرط';
        $this->postJson("/api/properties/{$property->id}", ['rental_conditions' => $conditions])->assertOk();
        $expected = $conditions; $expected[1]['text'] = '********* شرط';
        $this->assertSame($expected, $property->fresh()->rental_conditions);
        $this->assertSame(100000.0, $property->fresh()->monthly_rent);
        $this->assertSame(100000.0, $property->fresh()->price);
        $this->assertNull($property->fresh()->rental_term_months);
        $this->assertNull($property->fresh()->advance_months);
    }

    public function test_disabled_flag_and_missing_catalog_fail_safely(): void
    {
        [$owner] = $this->actor('flag-owner'); [, $headers] = $this->actor('flag-author'); $property = $this->listing($owner);
        config(['content_moderation.enabled' => false]);
        $this->withHeaders($headers)->postJson("/api/properties/{$property->id}/comments", ['body' => 'blocktoken'])
            ->assertCreated()->assertJsonPath('data.body', 'blocktoken')->assertJsonMissingPath('moderation');
        $this->assertDatabaseCount('content_moderation_events', 0);
        ContentModerationCatalog::query()->delete(); config(['content_moderation.enabled' => true]);
        $this->postJson("/api/properties/{$property->id}/comments", ['body' => 'نص جديد'])
            ->assertStatus(503)->assertJsonPath('code', 'content_moderation_unavailable');
        $this->assertDatabaseCount('listing_comments', 1);
    }

    public function test_submission_hold_precedes_financial_normalization_and_does_not_break_committed_retry(): void
    {
        [$owner, $headers] = $this->actor('submit-owner', professional: true);
        [, $other] = $this->actor('submit-other', professional: true);
        $property = $this->listing($owner);
        $property->forceFill(['title' => 'blocktoken عنوان', 'status' => 'draft', 'review_status' => 'draft',
            'listing_input_version' => 6, 'price_display_mode' => 'includes_sai'])->save();
        $before = $property->fresh()->toArray();
        $url = "/api/properties/{$property->id}/submit";
        $this->withHeaders($other)->postJson($url, ['publish_now' => true])->assertForbidden();
        $this->assertSame($before, $property->fresh()->toArray());
        $this->withHeaders($headers)->postJson($url, ['publish_now' => true])
            ->assertUnprocessable()->assertJsonPath('code', 'content_moderation_blocked');
        $this->assertSame($before, $property->fresh()->toArray());
        // A historical committed listing still needs valid existing Sai terms.
        // Use the real financial endpoint rather than bypassing its model guard.
        $this->putJson("/api/properties/{$property->id}/sai", [
            'broker_sai_rate_percent' => 2, 'payer' => 'seller', 'platform_terms_decision' => 'accept',
        ])->assertOk();
        $property = $property->fresh();
        $termBefore = $property->currentSaiTerm()->firstOrFail()->getAttributes();
        $property->forceFill(['status' => 'published', 'review_status' => 'approved', 'listing_input_version' => 1])->save();
        // A retry of a previously committed publication acknowledges that state;
        // it neither scans/punishes historical content nor silently republishes it.
        $this->postJson($url, ['publish_now' => true])->assertOk()->assertJsonPath('data.status', 'published');
        $this->assertSame($termBefore, $property->currentSaiTerm()->firstOrFail()->getAttributes());
    }

    private function approve(array $admin, int $event): void
    {
        $this->withHeaders($admin)->postJson("/api/admin/content-moderation/events/$event/decision", [
            'expected_revision' => 1, 'decision' => 'approve', 'reason' => 'context_allowed',
        ])->assertOk()->assertJsonPath('data.status', 'approved');
    }

    private function actor(string $key, bool $admin = false, bool $professional = false): array
    {
        $user = User::create(['name' => 'Synthetic '.str_replace('-', ' ', $key), 'email' => $key.'@cm-write.test',
            'phone' => '+9677'.sprintf('%08d', abs(crc32($key)) % 100000000), 'phone_verified_at' => now(),
            'profile_completed_at' => now(), 'account_status' => User::STATUS_ACTIVE, 'password' => Hash::make('SyntheticPassword123!')]);
        foreach (array_filter(['registered_user', $admin ? 'super_admin' : null]) as $role) $user->roles()->attach(Role::where('key', $role)->value('id'));
        if ($professional) AccountVerificationProfile::create(['user_id' => $user->id, 'type' => 'broker', 'status' => 'approved',
            'details' => ['governorate' => 'صنعاء', 'work_areas' => ['صنعاء']], 'reviewed_at' => now()]);
        $plain = 'cm-write-'.hash('sha256', $key);
        $user->apiTokens()->create(['name' => 'local-cm', 'token_hash' => hash('sha256', $plain), 'token_prefix' => substr($plain, 0, 12), 'expires_at' => now()->addDay()]);
        return [$user, ['Authorization' => 'Bearer '.$plain, 'Accept' => 'application/json', 'X-Aqari-UGC' => '1']];
    }

    private function listing(User $owner): Property
    {
        $asset = PropertyAsset::create(['created_by_user_id' => $owner->id, 'identity_hash' => hash('sha256', $owner->email),
            'identity_version' => 1, 'property_type' => 'house', 'canonical_address' => 'صنعاء', 'canonical_latitude' => 15.3694,
            'canonical_longitude' => 44.191, 'area_m2' => 220, 'bedrooms' => 4, 'bathrooms' => 3, 'status' => 'active']);
        return Property::create(['user_id' => $owner->id, 'property_asset_id' => $asset->id, 'title' => 'عقار اختبار محلي',
            'description' => 'عقار اصطناعي لا يخص مستخدمًا حقيقيًا', 'purpose' => 'sale', 'type' => 'house', 'price' => 100000,
            'currency' => 'YER', 'area_m2' => 220, 'bedrooms' => 4, 'bathrooms' => 3, 'address' => 'صنعاء',
            'latitude' => 15.3694, 'longitude' => 44.191, 'status' => 'published', 'review_status' => 'approved', 'published_at' => now(),
            'contact_phone' => '+967770000000', 'contact_whatsapp' => '+967770000000']);
    }
}
