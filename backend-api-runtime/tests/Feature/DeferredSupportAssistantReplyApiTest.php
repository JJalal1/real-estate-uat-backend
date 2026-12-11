<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\SupportTask;
use App\Models\User;
use App\Services\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\SyntheticGeminiAccess;
use Tests\TestCase;

class DeferredSupportAssistantReplyApiTest extends TestCase
{
    use SyntheticGeminiAccess;
    use RefreshDatabase;

    public function test_message_is_persisted_without_waiting_for_the_provider_and_can_resume_after_reopening(): void
    {
        if (DB::getDriverName() === 'pgsql' && config('cache.default') === 'database') {
            // RefreshDatabase wraps this test in a transaction. The request normally
            // acquires the cache lock after the message transaction has committed.
            config([
                'database.connections.test_cache_lock' => DB::connection()->getConfig(),
                'cache.stores.database.lock_connection' => 'test_cache_lock',
            ]);
        }
        $this->mockRegionReply();
        $headers = $this->account();
        $first = [
            'channel' => 'assistant', 'client_key' => (string) Str::uuid(),
            'body' => 'ظهرت لي رسالة غير مفهومة بعد الضغط على المربع أعلى الصفحة.', 'defer_assistant' => true,
        ];
        $response = $this->postJson('/api/support/interactions', $first, $headers)
            ->assertCreated()->assertJsonCount(1, 'data.messages')
            ->assertJsonPath('data.messages.0.body', $first['body']);
        $caseId = $response->json('data.id');
        $messageId = $response->json('data.messages.0.id');
        $this->assertIsInt($response->json('data.assistant_pending_message_id'));
        $this->assertSame($messageId, $response->json('data.assistant_pending_message_id'));
        $this->postJson('/api/support/interactions', $first, $headers)->assertCreated()
            ->assertJsonPath('data.id', $caseId)->assertJsonCount(1, 'data.messages');
        $this->getJson("/api/support/cases/$caseId", $headers)->assertOk()
            ->assertJsonPath('data.assistant_pending_message_id', $messageId)
            ->assertJsonPath('data.messages.0.client_key', $first['client_key']);
        $reply = "/api/support/cases/$caseId/assistant-reply";
        $this->postJson($reply, ['message_id' => $messageId], $this->account())->assertNotFound();
        $this->postJson($reply, ['message_id' => $messageId + 1], $headers)->assertOk()
            ->assertJsonPath('data.assistant_pending_message_id', $messageId);
        Http::assertNothingSent();

        // A second requester cannot invoke the provider while the case is held.
        $lock = Cache::lock("support:assistant:case:$caseId", 60);
        $this->assertTrue($lock->get());
        try {
            $this->postJson($reply, ['message_id' => $messageId], $headers)->assertOk()
                ->assertJsonPath('data.assistant_pending_message_id', $messageId);
            Http::assertNothingSent();
        } finally {
            $lock->release();
        }

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->postJson($reply, ['message_id' => $messageId], $headers)->assertOk()
                ->assertJsonPath('data.assistant_pending_message_id', null)->assertJsonCount(2, 'data.messages')
                ->assertJsonPath('data.messages.1.actor_role', 'assistant');
        }
        Http::assertSentCount(1);
        $request = Http::recorded()->first()[0];
        $this->assertStringEndsWith('/gemini-fixture:generateContent', $request->url());
        $this->assertNull(data_get($request->data(), 'generationConfig.thinkingConfig'));
        $this->assertDatabaseMissing('support_tasks', ['source_type' => 'support_ticket', 'source_id' => $caseId]);
    }

    public function test_multipart_screenshot_is_saved_before_analysis_starts(): void
    {
        Storage::fake('local');
        $this->mockRegionReply();
        config(['gemini.support_model' => 'gemini-3.8-flash', 'gemini.support_thinking_level' => 'MEDIUM']);
        $headers = $this->account() + ['Accept' => 'application/json'];
        $response = $this->post('/api/support/interactions', [
            'channel' => 'assistant',
            'client_key' => (string) Str::uuid(),
            'defer_assistant' => '1',
            'attachment' => UploadedFile::fake()->image('screen.png', 400, 600),
        ], $headers)->assertCreated()
            ->assertJsonCount(1, 'data.messages')
            ->assertJsonPath('data.messages.0.attachments.0.name', 'screen.png');
        $caseId = $response->json('data.id');
        Http::assertNothingSent();

        $this->postJson("/api/support/cases/$caseId/assistant-reply", [
            'message_id' => $response->json('data.assistant_pending_message_id'),
        ], $headers)->assertOk()->assertJsonPath('data.assistant_pending_message_id', null)
            ->assertJsonCount(2, 'data.messages')->assertJsonCount(1, 'data.messages.0.attachments');
        Http::assertSent(fn ($http) => str_ends_with($http->url(), '/gemini-3.8-flash:generateContent')
            && data_get($http->data(), 'contents.0.parts.1.inlineData.mimeType') === 'image/jpeg'
            && data_get($http->data(), 'generationConfig.thinkingConfig.thinkingLevel') === 'MEDIUM');
    }

    public function test_handoff_requires_a_persisted_offer_and_disables_old_assistant_jobs_after_consent(): void
    {
        config(['gemini.enabled' => false]);
        Http::fake();
        $headers = $this->account();
        $case = $this->postJson('/api/support/interactions', [
            'channel' => 'assistant', 'client_key' => (string) Str::uuid(),
            'body' => 'كيف أبلغ عن إعلان فيه احتيال؟',
        ], $headers)->assertCreated()->assertJsonCount(2, 'data.messages');
        $caseId = $case->json('data.id');

        $message = [
            'body' => 'أرسلت البلاغ ولكن الإعلان ما زال منشورًا.', 'client_key' => (string) Str::uuid(), 'defer_assistant' => true,
        ];
        $pending = $this->postJson("/api/support/cases/$caseId/messages", $message, $headers)->assertOk()
            ->assertJsonCount(3, 'data.messages')->json('data.assistant_pending_message_id');
        $this->assertIsInt($pending);
        $this->postJson("/api/support/cases/$caseId/messages", $message, $headers)->assertOk()
            ->assertJsonPath('data.assistant_pending_message_id', $pending)->assertJsonCount(3, 'data.messages');
        $this->postJson("/api/support/cases/$caseId/handoff", [
            'offer_message_id' => $pending, 'accepted' => true,
        ], $headers)->assertConflict();
        $offer = $this->postJson("/api/support/cases/$caseId/assistant-reply", ['message_id' => $pending], $headers)
            ->assertOk()->assertJsonPath('data.assistant_handoff_state', 'offered')
            ->assertJsonCount(4, 'data.messages')->json('data.assistant_handoff_offer_message_id');
        $this->assertIsInt($offer);
        $this->assertDatabaseMissing('support_tasks', ['source_type' => 'support_ticket', 'source_id' => $caseId]);
        $this->postJson("/api/support/cases/$caseId/handoff", [
            'offer_message_id' => $offer, 'accepted' => true,
        ], $headers)->assertOk()->assertJsonPath('data.channel', 'human')->assertJsonCount(5, 'data.messages');

        $this->postJson("/api/support/cases/$caseId/assistant-reply", ['message_id' => $pending], $headers)->assertOk()
            ->assertJsonPath('data.assistant_pending_message_id', null)
            ->assertJsonPath('data.channel', 'human')->assertJsonCount(5, 'data.messages');
        $this->assertSame(1, SupportTask::query()->where('source_type', 'support_ticket')->where('source_id', $caseId)->count());
        Http::assertNothingSent();
    }

    private function account(): array
    {
        $user = User::factory()->create(['account_status' => 'active', 'phone_verified_at' => now()]);
        $user->roles()->attach(Role::query()->where('key', 'registered_user')->firstOrFail()->id);
        $token = app(ApiTokenService::class)->issue($user, Request::create('/'), 'test')['plain_text_token'];

        return ['Authorization' => 'Bearer '.$token];
    }

    private function mockRegionReply(): void
    {
        config([
            'gemini.enabled' => true,
            'gemini.private_support_text' => true,
            'gemini.private_support_images' => true,
            'gemini.key' => 'test-only-key',
            'gemini.model' => 'gemini-fixture',
            'gemini.daily_limit' => 20,
        ]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode([
                'state' => 'answer',
                'body' => 'افتح القائمة أعلى الرئيسية واختر المحافظة.',
                'topic' => 'regions',
            ])]]]]],
        ])]);
    }
}
