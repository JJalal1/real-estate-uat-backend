<?php

namespace Tests\Feature;

use App\Models\CloudTaskEvent;
use App\Models\Property;
use App\Models\SupportModerationAction;
use App\Models\User;
use App\Services\ApiTokenService;
use App\Services\CloudEventOutbox;
use App\Services\PropertySemanticIndex;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\SyntheticGeminiAccess;
use Tests\TestCase;

class PropertySemanticSearchTest extends TestCase
{
    use SyntheticGeminiAccess;
    use RefreshDatabase;

    private const ENDPOINT = '/api/ai/property-matches';

    public function test_hybrid_keeps_exact_first_and_only_suggests_eligible_matches_inside_hard_filters(): void
    {
        $this->enableExperiment();
        $owner = $this->owner();
        $exact = $this->property($owner, 'دكان', 'دكان للأغراض التجارية في حدة.');
        $similar = $this->property($owner, 'محل تجاري', 'واجهة مناسبة للبقالة في حدة. تواصل على 771234567.');
        $this->property($owner, 'محل بأبواب', 'قريب من شارع حدة.', ['price' => 150000]);
        $this->property($owner, 'محل خارج المنطقة', 'محل في منطقة أخرى.', ['latitude' => 14.8]);
        $this->property($owner, 'محل للتأجير', 'دكان جاهز للإيجار.', ['purpose' => 'rent']);
        $this->property($owner, 'محل بالدولار', 'دكان جاهز للبيع.', ['currency' => 'USD']);
        $this->property($owner, 'محل قيد التحرير', 'نص خاص بمحاولة اختبار.', ['status' => 'draft']);
        $hidden = $this->property($owner, 'محل عليه حجب', 'نص الإعلان التجريبي المحجوب.');
        $unrelated = $this->property($owner, 'محل تدقيق اصطناعي', 'دون صلة حسب متجه الاختبار.');
        $this->runRecordedTasks();
        SupportModerationAction::create(['actor_user_id' => $owner->id, 'user_id' => $owner->id,
            'property_id' => $hidden->id, 'scope' => 'listing', 'reason' => 'Synthetic restriction', 'expires_at' => now()->addDay()]);
        $this->assertDatabaseMissing('property_search_embeddings', ['property_id' => $hidden->id]);

        $filters = ['type' => 'shop', 'purpose' => 'sale', 'max_price' => 100000, 'currency' => 'YER',
            'south' => 15.30, 'north' => 15.40, 'west' => 44.10, 'east' => 44.30];
        $input = ['query' => 'دكان', 'filters' => $filters];
        $this->postJson(self::ENDPOINT, $input + ['mode' => 'lexical'])->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $exact->id)->assertJsonPath('meta.vector_status', 'not_requested');
        $this->postJson(self::ENDPOINT, $input + ['mode' => 'hybrid'])->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $exact->id)->assertJsonPath('data.0.match', 'lexical')
            ->assertJsonPath('data.1.id', $similar->id)->assertJsonPath('data.1.match', 'semantic')->assertJsonPath('meta.vector_status', 'ready');
        $this->postJson(self::ENDPOINT, $input + ['mode' => 'semantic', 'exclude' => [$exact->id]])->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $similar->id);
        $this->assertDatabaseHas('property_search_embeddings', ['property_id' => $unrelated->id]);
        Http::assertNotSent(fn ($request) => str_contains($request->body(), '771234567') || str_contains($request->body(), 'نص خاص'));
    }

    public function test_outbox_retries_once_and_stale_or_hidden_revisions_cannot_resurface(): void
    {
        $attempts = 0;
        $this->enableExperiment($attempts);
        $owner = $this->owner();
        $this->postJson(self::ENDPOINT, ['query' => 'دكان', 'filters' => ['visibility' => 'all']])->assertUnprocessable();
        $property = $this->property($owner, 'محل قابل للتعديل', 'إعادة المحاولة الاصطناعية.');
        $event = CloudTaskEvent::query()->where('kind', PropertySemanticIndex::REFRESH)->sole();
        $this->assertFalse($this->deliver($event));
        $this->assertDatabaseHas('cloud_task_events', ['id' => $event->id, 'state' => 'pending', 'attempts' => 1]);
        $this->assertTrue($this->deliver($event));
        $this->assertTrue($this->deliver($event));
        $this->assertSame(2, $attempts);

        // Bulk changes may bypass model observers. A stale vector stays invisible until repaired.
        Property::whereKey($property->id)->update(['description' => 'وصف عام أعيد تحريره.']);
        $input = ['query' => 'دكان', 'filters' => [], 'mode' => 'semantic'];
        $this->postJson(self::ENDPOINT, $input)->assertOk()->assertJsonCount(0, 'data');
        $this->assertTrue(app(PropertySemanticIndex::class)->queue($property->id));
        $this->runRecordedTasks();
        $this->postJson(self::ENDPOINT, $input)->assertOk()->assertJsonPath('data.0.id', $property->id);

        $property->forceFill(['status' => 'archived'])->save();
        $this->assertDatabaseMissing('property_search_embeddings', ['property_id' => $property->id]);
        $this->postJson(self::ENDPOINT, $input)->assertOk()->assertJsonPath('meta.vector_status', 'empty')->assertJsonCount(0, 'data');
    }

    public function test_feature_gate_and_provider_failure_leave_lexical_results_available(): void
    {
        $input = ['query' => 'دكان', 'filters' => []];
        $this->postJson(self::ENDPOINT, $input)->assertNotFound();
        $this->enableExperiment();
        $owner = $this->owner();
        $exact = $this->property($owner, 'دكان', 'دكان للبيع في تعز.');
        $similar = $this->property($owner, 'محل', 'محل للبيع في تعز.');
        $this->runRecordedTasks();

        config(['gemini.enabled' => false]);
        $this->postJson(self::ENDPOINT, $input)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $exact->id)->assertJsonPath('meta.vector_status', 'unavailable');

        if (DB::getDriverName() === 'pgsql') {
            config(['gemini.enabled' => true, 'ai_semantic.driver' => 'pgvector']);
            $result = $this->postJson(self::ENDPOINT, $input)->assertOk()->assertJsonPath('data.0.id', $exact->id);
            if (DB::table('pg_extension')->where('extname', 'vector')->exists()) {
                $result->assertJsonPath('meta.vector_status', 'ready')->assertJsonPath('data.1.id', $similar->id);
            } else {
                $result->assertJsonPath('meta.vector_status', 'unavailable')->assertJsonCount(1, 'data');
            }
        }
    }

    public function test_current_grant_fences_queued_edits_revocations_and_reacceptance(): void
    {
        $this->enableExperiment();
        $owner = $this->owner();
        $token = app(ApiTokenService::class)->issue($owner, request())['plain_text_token'];
        DB::table('ai_transfer_decisions')->where('user_id', $owner->id)->delete();
        $property = $this->property($owner, 'محل', 'وصف منشور اصطناعي.');
        $this->assertDatabaseMissing('property_search_embeddings', ['property_id' => $property->id]);
        $this->assertDatabaseMissing('cloud_task_events', ['kind' => PropertySemanticIndex::REFRESH]);

        $path = '/api/ai/privacy/listing_index';
        $this->withToken($token)->putJson($path, $this->approval())->assertOk();
        $index = app(PropertySemanticIndex::class);
        $this->assertTrue($index->queue($property->id));
        $this->assertFalse($index->queue($property->id, retry: true));
        $old = CloudTaskEvent::query()->where('kind', PropertySemanticIndex::REFRESH)->sole();
        $this->runRecordedTasks();
        $entry = DB::table('property_search_embeddings')->where('property_id', $property->id)->first();

        $this->putJson($path, ['decision' => 'revoked'])->assertOk();
        $this->assertDatabaseMissing('property_search_embeddings', ['property_id' => $property->id]);
        $this->assertTrue($this->deliver($old));
        Http::assertSentCount(1);
        $this->putJson($path, $this->approval())->assertOk();
        $this->assertTrue($index->queue($property->id));
        $next = DB::table('property_search_embeddings')->where('property_id', $property->id)->first();
        $this->assertNotSame($entry->fingerprint, $next->fingerprint);
        $this->assertNotSame($entry->consent_decision_id, $next->consent_decision_id);
        $this->assertNull($next->embedding);
        $this->runRecordedTasks();

        // A rollout-era unbound vector cannot trigger a provider query or appear as a match.
        DB::table('property_search_embeddings')->where('property_id', $property->id)->update(['consent_decision_id' => null]);
        $this->postJson(self::ENDPOINT, ['query' => 'محل', 'filters' => [], 'mode' => 'semantic'])
            ->assertOk()->assertJsonPath('meta.vector_status', 'empty')->assertJsonCount(0, 'data');
        Http::assertSentCount(2);
        DB::table('property_search_embeddings')->where('property_id', $property->id)
            ->update(['consent_decision_id' => $next->consent_decision_id]);

        DB::table('ai_review_eligibilities')->where('user_id', $owner->id)->update(['expires_at' => now()->subSecond()]);
        $this->postJson(self::ENDPOINT, ['query' => 'محل', 'filters' => [], 'mode' => 'semantic'])
            ->assertOk()->assertJsonPath('meta.vector_status', 'empty')->assertJsonCount(0, 'data');
        Http::assertSentCount(2);
        $property->delete();
        $this->assertDatabaseMissing('property_search_embeddings', ['property_id' => $property->id]);
    }

    private function enableExperiment(?int &$transientAttempts = null): void
    {
        config(['ai_semantic.enabled' => true, 'gemini.enabled' => true, 'gemini.key' => 'synthetic-key',
            'cloud_events.dispatch' => false, 'ai_access.private_enabled' => true, 'ai_access.regions' => 'YE',
            'ai_access.eligibility_approval' => 'semantic-fixture', 'legal_documents.origin' => 'https://example.test',
            'legal_documents.catalog' => [[
                'key' => 'ai', 'version' => 'synthetic-v1', 'locale' => 'ar', 'effective_at' => '2026-01-01T00:00:00+03:00',
                'approval_reference' => 'synthetic-approval', 'text' => 'إفصاح اصطناعي',
                'sha256' => hash('sha256', 'إفصاح اصطناعي'),
            ]]]);
        Http::fake(['generativelanguage.googleapis.com/*' => function ($request) use (&$transientAttempts) {
            $text = $request['content']['parts'][0]['text'];
            if (str_contains($text, 'إعادة المحاولة الاصطناعية') && $transientAttempts++ === 0) return Http::response([], 503);
            $vector = array_fill(0, 768, 0);
            $vector[str_contains($text, 'دون صلة') ? 1 : 0] = 2;
            return Http::response(['embedding' => ['values' => $vector], 'usageMetadata' => ['promptTokenCount' => 36]]);
        }]);
    }

    private function owner(): User
    {
        $owner = User::create(['name' => 'Synthetic semantic owner', 'email' => 'semantic-owner@example.test',
            'password' => 'fixture-only', 'account_status' => 'active', 'phone_verified_at' => now()]);
        DB::table('ai_review_eligibilities')->insert(['user_id' => $owner->id, 'approval_reference' => 'semantic-fixture',
            'region_code' => 'YE', 'adult_verified_at' => now()->subDay(), 'expires_at' => now()->addDay()]);
        $approval = $this->approval();
        DB::table('ai_transfer_decisions')->insert(['user_id' => $owner->id, 'purpose' => 'listing_index',
            'decision' => 'accepted', 'version' => $approval['version'], 'document_sha256' => $approval['sha256'], 'decided_at' => now()]);

        return $owner;
    }

    private function approval(): array
    {
        return ['decision' => 'accepted', 'version' => 'synthetic-v1', 'sha256' => hash('sha256', 'إفصاح اصطناعي')];
    }

    private function property(User $owner, string $title, string $description, array $override = []): Property
    {
        return Property::create($override + ['user_id' => $owner->id, 'title' => $title,
            'description' => $description, 'type' => 'shop', 'purpose' => 'sale', 'status' => 'published',
            'review_status' => 'approved', 'published_at' => now(), 'latitude' => 15.35, 'longitude' => 44.2,
            'currency' => 'YER', 'price' => 90000]);
    }

    private function runRecordedTasks(): void
    {
        foreach (CloudTaskEvent::query()->where('kind', PropertySemanticIndex::REFRESH)->where('state', 'pending')->get() as $event) {
            $this->assertTrue($this->deliver($event));
        }
    }

    private function deliver(CloudTaskEvent $event): bool
    {
        return app(CloudEventOutbox::class)->run($event->id, (int) $event->delivery, app(PropertySemanticIndex::class)->refresh(...));
    }
}
