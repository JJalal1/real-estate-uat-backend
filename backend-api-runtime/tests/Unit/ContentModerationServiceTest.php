<?php

namespace Tests\Unit;

use App\Services\ContentModeration\ContentModerationService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class ContentModerationServiceTest extends TestCase
{
    private function enable(): void
    {
        config(['content_moderation.enabled' => true, 'content_moderation.rules' => [
            ['id' => 'synthetic', 'pattern' => 'testmatch', 'kind' => 'literal', 'language' => 'en', 'action' => 'block'],
        ]]);
    }

    public function test_default_configuration_is_off_and_has_no_production_vocabulary(): void
    {
        $this->assertFalse(config('content_moderation.enabled'));
        $this->assertSame([], config('content_moderation.rules'));
        $this->assertFalse(config('web_session.enabled'));
        $this->assertSame('disabled', app(ContentModerationService::class)->evaluate('comment', ['body' => 'testmatch'])->reason);
    }

    public function test_only_explicit_human_text_fields_are_scanned(): void
    {
        $this->enable();
        $service = app(ContentModerationService::class);
        $payload = ['title' => 'عقار سليم', 'description' => 'للبيع في إب', 'password' => 'testmatch',
            'token' => 'testmatch', 'otp' => 'testmatch', 'code' => 'testmatch',
            'url' => 'https://testmatch.example', 'metadata' => ['body' => 'testmatch'],
            'image_path' => 'testmatch', 'monthly_rent' => 'testmatch', 'confirm_phrase' => 'testmatch'];
        $this->assertSame('allow', $service->evaluate('listing', $payload)->action);
        $this->assertSame(['description'], $service->evaluate('listing', ['description' => 'testmatch'])->fields);
        $this->assertSame(['comment'], $service->evaluate('rating', ['comment' => 'testmatch'])->fields);
    }

    public function test_private_message_evaluation_does_not_emit_text_events_logs_or_external_calls(): void
    {
        $this->enable();
        Http::preventStrayRequests();
        Log::spy();
        $original = ['body' => 'private-marker testmatch', 'token' => 'sensitive-marker'];
        $result = app(ContentModerationService::class)->evaluate('private_message', $original);
        $this->assertSame('block', $result->action);
        $this->assertSame('private-marker testmatch', $original['body']);
        $this->assertStringNotContainsString('private-marker', json_encode($result->toArray()));
        $this->assertStringNotContainsString('sensitive-marker', json_encode($result->toArray()));
        foreach (['debug', 'info', 'warning', 'error', 'critical', 'log'] as $method) Log::shouldNotHaveReceived($method);
        Http::assertNothingSent();
    }

    public function test_configuration_change_does_not_reuse_stale_compiled_rules(): void
    {
        $this->enable(); $service = app(ContentModerationService::class);
        $this->assertSame('block', $service->evaluate('comment', ['body' => 'testmatch'])->action);
        config(['content_moderation.rules' => []]);
        $this->assertSame('allow', $service->evaluate('comment', ['body' => 'testmatch'])->action);
        config(['content_moderation.enabled' => false]);
        $this->assertSame('disabled', $service->evaluate('comment', ['body' => 'testmatch'])->reason);
    }

    public function test_malformed_configuration_returns_review_without_logging_inputs(): void
    {
        $this->enable(); config(['content_moderation.rules' => [['password' => 'secret-marker']]]);
        $result = app(ContentModerationService::class)->evaluate('comment', ['body' => 'private-marker']);
        $this->assertTrue($result->needsReview);
        $this->assertSame('invalid_configuration', $result->reason);
        $this->assertStringNotContainsString('marker', json_encode($result->toArray()));
    }

    public function test_unknown_surface_never_falls_back_to_all_fields(): void
    {
        $this->enable();
        $this->expectException(\InvalidArgumentException::class);
        app(ContentModerationService::class)->evaluate('login', ['password' => 'testmatch']);
    }

    public function test_non_array_rule_is_a_configuration_review_result_not_an_uncaught_server_error(): void
    {
        $this->enable(); config(['content_moderation.rules' => [new \stdClass()]]);
        $result = app(ContentModerationService::class)->evaluate('comment', ['body' => 'private-marker']);
        $this->assertSame('review', $result->action);
        $this->assertSame('invalid_configuration', $result->reason);
    }
}
