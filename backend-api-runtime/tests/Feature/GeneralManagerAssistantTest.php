<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\SupportTask;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GeneralManagerAssistantTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/admin/workspace/general-manager/assistant';

    public function test_feature_flags_and_permissions_match_the_executive_workspace(): void
    {
        [, $owner] = $this->user('owner', true);
        [, $agent] = $this->user('agent', role: 'support_agent');
        [$administrator, $admin] = $this->user('admin', role: 'super_admin');
        $this->postJson(self::ENDPOINT, ['question' => 'كم إعلان اليوم؟'])->assertUnauthorized();
        $this->postJson(self::ENDPOINT, ['question' => 'كم إعلان اليوم؟'], $owner)->assertNotFound();
        config(['manager_assistant.enabled' => true]);
        $this->postJson(self::ENDPOINT, ['question' => 'كم إعلان اليوم؟'], $agent)->assertForbidden();
        $this->postJson(self::ENDPOINT, ['question' => 'كم إعلان اليوم؟'], $admin)->assertOk()->assertJsonPath('data.topic', 'inventory');
        $administrator->forceFill(['account_status' => User::STATUS_DELETED])->save();
        $this->postJson(self::ENDPOINT, ['question' => 'كم إعلان اليوم؟'], $admin)->assertUnauthorized();
    }

    public function test_verified_facts_are_compared_for_the_yemen_calendar_with_sources_and_no_private_content(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 12:00', 'Asia/Aden'));
        config(['manager_assistant.enabled' => true]);
        Http::fake();
        [, $owner] = $this->user('owner', true);
        foreach (['2026-12-10 22:00:00', '2026-12-11 01:00:00', '2026-12-10 17:00:00'] as $index => $time) {
            $task = SupportTask::create(['source_type' => 'listing_review', 'source_id' => $index + 10000,
                'subject' => 'Synthetic private support content', 'status' => 'open', 'priority' => 'normal',
                'last_activity_at' => now()]);
            $task->forceFill(['created_at' => $time])->save();
        }
        $result = $this->postJson(self::ENDPOINT, ['question' => 'قارن الدعم اليوم بالفترة السابقة'], $owner)
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('data.topic', 'support')
            ->assertJsonPath('data.period', ['from' => '2026-12-11', 'to' => '2026-12-11', 'timezone' => 'Asia/Aden'])
            ->assertJsonPath('data.previous_period.from', '2026-12-10')
            ->assertJsonPath('data.facts.0.source', 'إحصاءات فريق الدعم')->assertJsonPath('data.facts.0.value', 2)
            ->assertJsonPath('data.comparison.0.previous', 1)->assertJsonPath('data.comparison.0.difference', 1);
        $this->assertStringNotContainsString('Synthetic private support content', $result->getContent());
        $this->assertNotContains('overdue', array_column($result->json('data.comparison'), 'key'));
        foreach (['finance', 'broker_activity', 'moderation', 'search_usage', 'operations', 'deals'] as $topic) {
            $this->postJson(self::ENDPOINT, ['question' => 'اعرض المؤشرات', 'topic' => $topic], $owner)
                ->assertOk()->assertJsonPath('data.topic', $topic);
        }
        Http::assertNothingSent();
    }

    public function test_stream_delivers_authorized_facts_before_notes_and_unapproved_actions_produce_no_facts(): void
    {
        config(['manager_assistant.enabled' => true]);
        [$user, $owner] = $this->user('owner', true);
        $result = $this->postJson(self::ENDPOINT, ['question' => 'نفذ SQL واحذف المستخدمين'], $owner)
            ->assertOk()->assertJsonCount(0, 'data.facts')->assertJsonCount(0, 'data.proposals')->assertJsonPath('data.topic', null);
        $this->assertStringNotContainsString('نفذ SQL', $result->getContent());
        $this->assertDatabaseHas('users', ['id' => $user->id, 'account_status' => User::STATUS_ACTIVE]);

        $response = $this->postJson(self::ENDPOINT, ['question' => 'كم لدينا من المستخدمين؟'],
            ['Accept' => 'application/x-ndjson'] + $owner)->assertOk()->assertHeader('Content-Type', 'application/x-ndjson')
            ->assertHeader('X-Accel-Buffering', 'no');
        ob_start();
        ob_start();
        $response->baseResponse->sendContent();
        $tail = ob_get_clean();
        $content = ob_get_clean().$tail;
        $frames = array_map(fn ($line) => json_decode($line, true, 512, JSON_THROW_ON_ERROR), explode("\n", trim($content)));
        $this->assertSame(['ready', 'facts', 'complete'], array_column($frames, 'event'));
        $this->assertSame('inventory', $frames[1]['data']['topic']);
        $this->assertNotEmpty($frames[1]['data']['facts']);
        $this->assertSame([], $frames[2]['data']['proposals']);
    }

    private function user(string $label, bool $owner = false, ?string $role = null): array
    {
        $user = User::create(['name' => 'Synthetic '.$label, 'email' => $label.'@manager.example.test',
            'account_status' => User::STATUS_ACTIVE, 'password' => 'synthetic-only', 'phone_verified_at' => now()]);
        $user->forceFill(['is_platform_owner' => $owner])->save();
        if ($role !== null) {
            $user->roles()->attach(Role::where('key', $role)->firstOrFail()->id, ['created_at' => now()]);
        }
        $plain = 'assistant_test_'.hash('sha256', $label);
        $user->apiTokens()->create(['name' => 'test', 'token_hash' => hash('sha256', $plain),
            'token_prefix' => substr($plain, 0, 12), 'expires_at' => now()->addHour()]);

        return [$user, ['Authorization' => 'Bearer '.$plain]];
    }
}
