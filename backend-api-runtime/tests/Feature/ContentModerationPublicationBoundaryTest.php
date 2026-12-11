<?php

namespace Tests\Feature;

use App\Models\AdvertiserRating;
use App\Models\BrokerDealOutcome;
use App\Models\ContentModerationCatalog;
use App\Models\ContentModerationEvent;
use App\Models\ContentModerationRule;
use App\Models\Developer;
use App\Models\Development;
use App\Models\DevelopmentUnit;
use App\Models\ListingComment;
use App\Models\MessageThread;
use App\Models\Permission;
use App\Models\Property;
use App\Models\PropertyAsset;
use App\Models\Role;
use App\Models\User;
use App\Services\ContentModeration\CatalogDefaults;
use App\Services\ContentModeration\ModerationCatalog;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ContentModerationPublicationBoundaryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        Http::preventStrayRequests();
        Cache::flush();
        config(['content_moderation.enabled' => true, 'gemini.enabled' => false]);
        ContentModerationRule::query()->delete();
        foreach ([['mask', 'insults'], ['block', 'sexual'], ['review', 'harassment']] as [$word, $category]) {
            ContentModerationRule::query()->create([
                'key' => 'publication-fixture-'.$word, 'kind' => 'literal', 'category' => $category,
                'language' => 'en', 'pattern' => $word.'token', 'surfaces' => [], 'enabled' => true, 'evasion' => false,
            ]);
        }
        ContentModerationCatalog::query()->whereKey(1)->update([
            'revision' => 2, 'surfaces' => array_fill_keys(array_keys(CatalogDefaults::LABELS), true),
            'policies' => CatalogDefaults::policies(),
        ]);
        app(ModerationCatalog::class)->invalidate();
    }

    public function test_unhide_comment_requires_review_and_human_approval_does_not_publish_or_grant_permissions(): void
    {
        [$owner, $ownerHeaders] = $this->actor('comment-owner');
        [, $moderator] = $this->actor('comment-moderator', ['content.moderate']);
        $property = $this->listing($owner);
        $comment = $this->comment($property, $owner, 'reviewtoken سياق قديم');
        $before = $comment->fresh()->getAttributes();
        $url = '/api/admin/community/comments/'.$comment->id.'/unhide';

        $eventId = $this->withHeaders($moderator)->postJson($url)->assertStatus(202)
            ->assertJsonPath('code', 'content_moderation_review_required')->json('moderation.event_id');
        $this->assertSame($before, $comment->fresh()->getAttributes());
        $event = ContentModerationEvent::findOrFail($eventId);
        $this->assertSame($owner->id, $event->actor_user_id);
        $this->assertSame('comment', $event->subject_type);
        $this->assertSame($comment->id, $event->subject_id);
        $this->getJson('/api/properties/'.$property->id.'/comments')->assertOk()->assertJsonCount(0, 'data');

        $this->approve($moderator, $eventId);
        $this->assertSame('hidden', $comment->fresh()->status);
        $this->assertSame('قرار مراجعة سابق', $comment->fresh()->moderation_reason);
        $this->withHeaders($ownerHeaders)->postJson($url)->assertForbidden();
        $this->assertSame('hidden', $comment->fresh()->status);
        $this->withHeaders($moderator)->postJson($url)->assertOk()->assertJsonPath('data.status', 'visible');
        $this->assertSame('reviewtoken سياق قديم', $comment->fresh()->body);
        $this->assertSame('applied', $event->fresh()->status);
        $this->assertNull($event->fresh()->pending_fields);
    }

    public function test_unhide_rating_requires_review_and_keeps_score_confirmed_deal_and_author(): void
    {
        [$advertiser] = $this->actor('rating-advertiser');
        [$rater, $raterHeaders] = $this->actor('rating-rater');
        [, $moderator] = $this->actor('rating-moderator', ['content.moderate']);
        $rating = $this->rating($advertiser, $rater, 'reviewtoken تقييم قديم');
        $before = $rating->fresh()->getAttributes();
        $url = '/api/admin/community/ratings/'.$rating->id.'/unhide';

        $eventId = $this->withHeaders($moderator)->postJson($url)->assertStatus(202)->json('moderation.event_id');
        $this->assertSame($before, $rating->fresh()->getAttributes());
        $event = ContentModerationEvent::findOrFail($eventId);
        $this->assertSame($rater->id, $event->actor_user_id);
        $this->assertSame('rating', $event->subject_type);
        $this->approve($moderator, $eventId);
        $this->assertSame('hidden', $rating->fresh()->status);
        $this->withHeaders($raterHeaders)->postJson($url)->assertForbidden();
        $this->withHeaders($moderator)->postJson($url)->assertOk();

        $current = $rating->fresh();
        $this->assertSame('visible', $current->status);
        $this->assertSame('reviewtoken تقييم قديم', $current->comment);
        foreach (['rating', 'broker_deal_outcome_id', 'source_property_id', 'rater_user_id', 'advertiser_user_id'] as $field) {
            $this->assertSame($rating->$field, $current->$field, $field);
        }
        $this->assertSame('applied', $event->fresh()->status);
    }

    public function test_unhide_masks_comment_and_rating_before_visibility_without_changing_rating_value(): void
    {
        [$owner] = $this->actor('mask-owner');
        [$rater] = $this->actor('mask-rater');
        [, $moderator] = $this->actor('mask-moderator', ['content.moderate']);
        $comment = $this->comment($this->listing($owner), $owner, 'نص masktoken قديم');
        $rating = $this->rating($owner, $rater, 'تقييم masktoken قديم');

        $this->withHeaders($moderator)->postJson('/api/admin/community/comments/'.$comment->id.'/unhide')
            ->assertOk()->assertJsonPath('data.body', 'نص ********* قديم')->assertJsonPath('moderation.action', 'hide');
        $this->postJson('/api/admin/community/ratings/'.$rating->id.'/unhide')->assertOk()
            ->assertJsonPath('moderation.action', 'hide');

        $this->assertSame('visible', $comment->fresh()->status);
        $this->assertSame('تقييم ********* قديم', $rating->fresh()->comment);
        $this->assertSame('visible', $rating->fresh()->status);
        $this->assertSame(4, $rating->fresh()->rating);
        $this->assertSame($rating->broker_deal_outcome_id, $rating->fresh()->broker_deal_outcome_id);
        $this->assertNull($comment->fresh()->moderation_reason);
        $this->assertNull($rating->fresh()->moderation_reason);
    }

    public function test_comment_deleted_during_guard_is_not_restored(): void
    {
        [$owner] = $this->actor('deleted-owner');
        [, $moderator] = $this->actor('deleted-moderator', ['content.moderate']);
        $comment = $this->comment($this->listing($owner), $owner, 'نص صالح سابق');
        $changed = false;
        DB::listen(function (QueryExecuted $query) use (&$changed, $comment): void {
            if (!$changed && str_contains($query->sql, 'content_moderation_catalogs')) {
                $changed = true;
                DB::table('listing_comments')->where('id', $comment->id)->update(['status' => 'deleted']);
            }
        });

        $this->withHeaders($moderator)->postJson('/api/admin/community/comments/'.$comment->id.'/unhide')->assertConflict();

        $this->assertTrue($changed);
        $this->assertSame('deleted', $comment->fresh()->status);
        $this->assertSame('نص صالح سابق', $comment->fresh()->body);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'community.comment_unhidden']);
    }

    public function test_comment_changed_during_guard_is_not_overwritten_by_the_scanned_copy(): void
    {
        [$owner] = $this->actor('changed-owner');
        [, $moderator] = $this->actor('changed-moderator', ['content.moderate']);
        $comment = $this->comment($this->listing($owner), $owner, 'نص صالح سابق');
        $changed = false;
        DB::listen(function (QueryExecuted $query) use (&$changed, $comment): void {
            if (!$changed && str_contains($query->sql, 'content_moderation_catalogs')) {
                $changed = true;
                DB::table('listing_comments')->where('id', $comment->id)->update(['body' => 'blocktoken نسخة أحدث']);
            }
        });

        $this->withHeaders($moderator)->postJson('/api/admin/community/comments/'.$comment->id.'/unhide')->assertConflict();

        $this->assertTrue($changed);
        $this->assertSame('hidden', $comment->fresh()->status);
        $this->assertSame('blocktoken نسخة أحدث', $comment->fresh()->body);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'community.comment_unhidden']);
    }

    public function test_legacy_developer_block_stops_publication_without_partial_project_masks(): void
    {
        [$owner] = $this->actor('developer-block-owner');
        [, $publisher] = $this->actor('developer-block-publisher', ['developments.publish']);
        [$developer, $project] = $this->project($owner, ['description' => 'blocktoken وصف المطور'], ['name' => 'مشروع masktoken']);
        $unit = $this->unit($project, '1', ['description' => 'وحدة masktoken']);
        $before = $this->snapshot($developer, $project, $unit);

        $this->withHeaders($publisher)->postJson($this->publishPath($project))->assertUnprocessable()
            ->assertJsonPath('code', 'content_moderation_blocked')->assertJsonValidationErrors('description');

        $this->assertSame($before, $this->snapshot($developer, $project, $unit));
        $this->assertDatabaseMissing('audit_logs', ['action' => 'developments.project_published']);
        $this->getJson('/api/developments/'.$project->id)->assertNotFound();
    }

    public function test_legacy_unit_block_stops_publication_without_partial_developer_or_project_masks(): void
    {
        [$owner] = $this->actor('unit-block-owner');
        [, $publisher] = $this->actor('unit-block-publisher', ['developments.publish']);
        [$developer, $project] = $this->project($owner, ['description' => 'مطور masktoken'], ['name' => 'مشروع masktoken']);
        $first = $this->unit($project, '1', ['title' => 'وحدة masktoken']);
        $last = $this->unit($project, '2', ['description' => 'blocktoken وصف قديم']);
        $before = $this->snapshot($developer, $project, $first, $last);

        $this->withHeaders($publisher)->postJson($this->publishPath($project))->assertUnprocessable()
            ->assertJsonPath('code', 'content_moderation_blocked')->assertJsonValidationErrors('description');

        $this->assertSame($before, $this->snapshot($developer, $project, $first, $last));
        $this->assertDatabaseMissing('audit_logs', ['action' => 'developments.project_published']);
    }

    public function test_legacy_unit_review_preserves_all_records_and_requires_authorized_publication_retry(): void
    {
        [$owner, $ownerHeaders] = $this->actor('unit-review-owner');
        [, $publisher] = $this->actor('unit-review-publisher', ['developments.publish']);
        [, $moderator] = $this->actor('unit-review-moderator', ['content.moderate']);
        [$developer, $project] = $this->project($owner, ['name' => 'مطور masktoken'], ['name' => 'مشروع masktoken']);
        $unit = $this->unit($project, '1', ['description' => 'reviewtoken وصف قديم']);
        $before = $this->snapshot($developer, $project, $unit);

        $eventId = $this->withHeaders($publisher)->postJson($this->publishPath($project))->assertStatus(202)->json('moderation.event_id');
        $event = ContentModerationEvent::findOrFail($eventId);
        $this->assertSame($before, $this->snapshot($developer, $project, $unit));
        $this->assertSame('development_unit', $event->subject_type);
        $this->assertSame($unit->id, $event->subject_id);
        $this->assertSame($owner->id, $event->actor_user_id);
        $this->approve($moderator, $eventId);
        $this->assertSame($before, $this->snapshot($developer, $project, $unit));
        $this->withHeaders($ownerHeaders)->postJson($this->publishPath($project))->assertForbidden();
        $this->withHeaders($moderator)->postJson($this->publishPath($project))->assertForbidden();
        $this->withHeaders($publisher)->postJson($this->publishPath($project))->assertOk();
        $this->assertSame('published', $project->fresh()->status);
        $this->assertSame('مشروع *********', $project->fresh()->name);
        $this->assertSame('مطور *********', $developer->fresh()->name);
        $this->assertSame('reviewtoken وصف قديم', $unit->fresh()->description);
        $this->assertSame('applied', $event->fresh()->status);
    }

    public function test_publication_masks_all_public_text_atomically_without_changing_unit_prices_or_statuses(): void
    {
        [$owner] = $this->actor('atomic-owner');
        [$publisher, $headers] = $this->actor('atomic-publisher', ['developments.publish']);
        [$developer, $project] = $this->project($owner,
            ['name' => 'مطور masktoken', 'description' => 'مطور وصف masktoken', 'slug' => 'blocktoken-identifier'],
            ['name' => 'مشروع masktoken', 'description' => 'مشروع وصف masktoken', 'address' => 'عنوان masktoken']);
        $units = [];
        foreach (['available', 'reserved', 'sold'] as $index => $status) {
            $units[] = $this->unit($project, (string) ($index + 1), [
                'title' => 'وحدة masktoken', 'description' => 'وحدة وصف masktoken', 'status' => $status,
                'price' => 300001.25 + $index, 'floor_label' => 'blocktoken technical floor',
            ]);
        }
        $hidden = $this->unit($project, 'hidden', ['title' => 'blocktoken وحدة مخفية', 'status' => 'hidden']);
        $hiddenBefore = $hidden->fresh()->getAttributes();
        $keptFields = ['price', 'currency', 'status', 'code', 'unit_type', 'area_m2', 'floor_label', 'bedrooms', 'bathrooms'];
        $kept = array_map(fn (DevelopmentUnit $unit): array => $unit->only($keptFields), $units);

        $this->withHeaders($headers)->postJson($this->publishPath($project))->assertOk();

        $this->assertSame('published', $project->fresh()->status);
        $this->assertSame($publisher->id, $project->fresh()->published_by_user_id);
        $this->assertNotNull($project->fresh()->published_at);
        $this->assertSame('مطور *********', $developer->fresh()->name);
        $this->assertSame('مطور وصف *********', $developer->fresh()->description);
        $this->assertSame('blocktoken-identifier', $developer->fresh()->slug);
        $this->assertSame('مشروع *********', $project->fresh()->name);
        $this->assertSame('مشروع وصف *********', $project->fresh()->description);
        $this->assertSame('عنوان *********', $project->fresh()->address);
        foreach ($units as $index => $unit) {
            $this->assertSame('وحدة *********', $unit->fresh()->title);
            $this->assertSame('وحدة وصف *********', $unit->fresh()->description);
            $this->assertSame($kept[$index], $unit->fresh()->only($keptFields));
        }
        $this->assertSame($hiddenBefore, $hidden->fresh()->getAttributes());
        $this->getJson('/api/developments/'.$project->id)->assertOk()->assertJsonCount(3, 'data.units')
            ->assertJsonPath('data.units.0.title', 'وحدة *********');
    }

    public function test_changed_unit_during_guard_rolls_back_every_publication_mask(): void
    {
        [$owner] = $this->actor('race-owner');
        [, $publisher] = $this->actor('race-publisher', ['developments.publish']);
        [$developer, $project] = $this->project($owner, ['name' => 'مطور masktoken'], ['name' => 'مشروع masktoken']);
        $unit = $this->unit($project, '1', ['description' => 'وحدة masktoken']);
        $before = $this->snapshot($developer, $project);
        $changed = false;
        DB::listen(function (QueryExecuted $query) use (&$changed, $unit): void {
            if (!$changed && str_contains($query->sql, 'content_moderation_catalogs')) {
                $changed = true;
                DB::table('development_units')->where('id', $unit->id)->update(['description' => 'blocktoken نسخة أحدث']);
            }
        });

        $this->withHeaders($publisher)->postJson($this->publishPath($project))->assertConflict();

        $this->assertTrue($changed);
        $this->assertSame($before, $this->snapshot($developer, $project));
        $this->assertSame('blocktoken نسخة أحدث', $unit->fresh()->description);
        $this->assertSame($unit->price, $unit->fresh()->price);
        $this->assertSame($unit->status, $unit->fresh()->status);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'developments.project_published']);
    }

    public function test_reactivating_legacy_developer_checks_stored_description_when_omitted_from_input(): void
    {
        [$owner] = $this->actor('reactivate-owner');
        [, $manager] = $this->actor('reactivate-manager', ['developments.manage']);
        [$developer, $project] = $this->project($owner, ['status' => 'inactive', 'description' => 'blocktoken وصف قديم']);
        $before = $this->snapshot($developer, $project);

        $this->withHeaders($manager)->patchJson('/api/admin/developments/developers/'.$developer->id, [
            'name' => $developer->name, 'slug' => $developer->slug, 'status' => 'active',
        ])->assertUnprocessable()->assertJsonPath('code', 'content_moderation_blocked')->assertJsonValidationErrors('description');

        $this->assertSame($before, $this->snapshot($developer, $project));
        $this->assertDatabaseMissing('audit_logs', ['action' => 'developments.developer_updated']);
    }

    private function approve(array $headers, int $eventId): void
    {
        $this->withHeaders($headers)->postJson('/api/admin/content-moderation/events/'.$eventId.'/decision', [
            'expected_revision' => 1, 'decision' => 'approve', 'reason' => 'context_allowed',
        ])->assertOk()->assertJsonPath('data.status', 'approved');
    }

    private function actor(string $key, array $permissions = []): array
    {
        $user = User::create([
            'name' => 'حساب قبول اصطناعي', 'email' => $key.'@publication-boundary.test',
            'phone' => '+9677'.str_pad((string) (User::query()->count() + 1000), 8, '0', STR_PAD_LEFT),
            'phone_verified_at' => now(), 'profile_completed_at' => now(), 'account_status' => User::STATUS_ACTIVE,
            'password' => Hash::make('SyntheticPassword123!'),
        ]);
        $user->roles()->attach(Role::where('key', 'registered_user')->value('id'));
        foreach ($permissions as $permission) {
            $user->permissionOverrides()->create([
                'permission_id' => Permission::where('key', $permission)->value('id'), 'effect' => 'allow',
            ]);
        }
        $token = 'publication-boundary-'.hash('sha256', $key);
        $user->apiTokens()->create(['name' => 'synthetic-local', 'token_hash' => hash('sha256', $token),
            'token_prefix' => substr($token, 0, 12), 'expires_at' => now()->addHour()]);
        return [$user, ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json', 'X-Aqari-UGC' => '1']];
    }

    private function listing(User $owner): Property
    {
        $asset = PropertyAsset::create(['created_by_user_id' => $owner->id,
            'identity_hash' => hash('sha256', $owner->email.'-'.PropertyAsset::query()->count()), 'identity_version' => 1,
            'property_type' => 'house', 'canonical_address' => 'صنعاء', 'canonical_latitude' => 15.3694,
            'canonical_longitude' => 44.191, 'area_m2' => 220, 'bedrooms' => 4, 'bathrooms' => 3, 'status' => 'active']);
        return Property::create(['user_id' => $owner->id, 'property_asset_id' => $asset->id,
            'title' => 'عقار اختبار محلي', 'description' => 'عقار اصطناعي', 'purpose' => 'sale', 'type' => 'house',
            'price' => 100000, 'currency' => 'YER', 'area_m2' => 220, 'bedrooms' => 4, 'bathrooms' => 3,
            'address' => 'صنعاء', 'latitude' => 15.3694, 'longitude' => 44.191, 'status' => 'published',
            'review_status' => 'approved', 'published_at' => now(), 'contact_phone' => '+967770000000',
            'contact_whatsapp' => '+967770000000']);
    }

    private function comment(Property $property, User $author, string $body): ListingComment
    {
        return ListingComment::create(['property_id' => $property->id, 'author_user_id' => $author->id,
            'author_name_snapshot' => $author->name, 'body' => $body, 'status' => 'hidden',
            'moderation_reason' => 'قرار مراجعة سابق']);
    }

    private function rating(User $advertiser, User $rater, string $comment): AdvertiserRating
    {
        $property = $this->listing($advertiser);
        $thread = MessageThread::create(['property_id' => $property->id, 'started_by_user_id' => $rater->id,
            'conversation_key' => 'publication-rating-'.$property->id]);
        $deal = BrokerDealOutcome::create(['reference' => 'PUB-RATING-'.$property->id, 'property_id' => $property->id,
            'message_thread_id' => $thread->id, 'advertiser_user_id' => $advertiser->id, 'customer_user_id' => $rater->id,
            'status' => 'confirmed', 'transaction_type' => 'sale', 'basis_amount' => $property->price, 'currency' => 'YER',
            'snapshot' => [], 'confirmed_at' => now(), 'advertiser_confirmed_at' => now(), 'customer_confirmed_at' => now()]);
        return AdvertiserRating::create(['advertiser_user_id' => $advertiser->id, 'advertiser_name_snapshot' => $advertiser->name,
            'rater_user_id' => $rater->id, 'rater_name_snapshot' => $rater->name, 'source_property_id' => $property->id,
            'broker_deal_outcome_id' => $deal->id, 'rating' => 4, 'comment' => $comment, 'status' => 'hidden',
            'moderation_reason' => 'قرار مراجعة سابق']);
    }

    private function project(User $owner, array $developerChanges = [], array $projectChanges = []): array
    {
        $developer = Developer::create(array_replace([
            'name' => 'مطور اصطناعي', 'slug' => 'synthetic-developer', 'description' => 'وصف المطور', 'status' => 'active',
            'created_by_user_id' => $owner->id, 'created_by_name_snapshot' => $owner->name,
        ], $developerChanges));
        $project = Development::create(array_replace([
            'developer_id' => $developer->id, 'name' => 'مشروع اصطناعي', 'slug' => 'synthetic-project',
            'description' => 'وصف المشروع', 'address' => 'عنوان المشروع', 'status' => 'draft', 'completion_status' => 'planned',
            'created_by_user_id' => $owner->id, 'created_by_name_snapshot' => $owner->name,
        ], $projectChanges));
        return [$developer, $project];
    }

    private function unit(Development $project, string $code, array $changes = []): DevelopmentUnit
    {
        return $project->units()->create(array_replace([
            'code' => $code, 'title' => 'وحدة اصطناعية', 'description' => 'وصف الوحدة', 'unit_type' => 'apartment',
            'floor_label' => 'الطابق الأول', 'bedrooms' => 3, 'bathrooms' => 2, 'area_m2' => 150,
            'price' => 300001.25, 'currency' => 'YER', 'status' => 'available',
        ], $changes));
    }

    private function snapshot(\Illuminate\Database\Eloquent\Model ...$models): array
    {
        return array_map(fn ($model): array => $model->fresh()->getAttributes(), $models);
    }

    private function publishPath(Development $project): string
    {
        return '/api/admin/developments/projects/'.$project->id.'/publish';
    }
}
