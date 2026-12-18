<?php

namespace Tests\Support;

use App\Models\CloudTaskEvent;
use App\Models\Property;
use App\Models\Role;
use App\Models\User;
use App\Services\GeminiClient;
use App\Services\PropertySemanticIndex;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class GeminiWebsiteFixture
{
    public const DOCUMENTS = ['terms', 'privacy', 'ugc', 'reports', 'intellectual-property',
        'deletion', 'support', 'financial', 'ai', 'about'];
    public const VERSION = 'isolated-gemini-web-v1';
    public const CONTACT = 'private-gemini-fixture@example.invalid';
    public const PASSWORD = 'local-gemini-fixture-only';
    private const APPROVAL = 'isolated-gemini-web-test';
    private const KEY = 'synthetic-gemini-web-key';

    public static function configure(string $origin): void
    {
        if (! app()->environment('testing')) throw new RuntimeException('Expected an isolated test environment.');

        config([
            'legal_documents.origin' => $origin,
            'legal_documents.catalog' => array_map(self::document(...), self::DOCUMENTS),
            'legal_documents.use_for_ugc' => true, 'legal_documents.registration_required' => true,
            'web_session.enabled' => true, 'web_session.origins' => [$origin],
            'gemini.enabled' => true, 'gemini.key' => self::KEY, 'gemini.model' => 'gemini-3.1-flash-lite',
            'gemini.support_model' => null, 'gemini.provider_stream' => false, 'gemini.efficient_prompts' => false,
            'gemini.repeat_cooldown_seconds' => 0, 'gemini.measure_usage' => true, 'gemini.timeout' => 5,
            'gemini.private_support_text' => true, 'gemini.private_support_images' => true,
            'ai_access.private_enabled' => true, 'ai_access.eligibility_approval' => self::APPROVAL, 'ai_access.regions' => 'YE',
            'ai_semantic.enabled' => true, 'ai_semantic.driver' => DB::getDriverName() === 'pgsql' ? 'pgvector' : 'portable',
            'cloud_events.dispatch' => false, 'cloud_events.receive' => false,
            'push.enabled' => false, 'background.reminders_via_scheduler' => true,
        ]);
    }

    public static function document(string $key): array
    {
        $text = 'نص اصطناعي محلي لاختبار الوثيقة '.$key;
        return ['key' => $key, 'locale' => 'ar', 'version' => self::VERSION, 'effective_at' => '2026-01-01T00:00:00+03:00',
            'approval_reference' => self::APPROVAL, 'text' => $text, 'sha256' => hash('sha256', $text)];
    }

    public static function account(int $suffix): User
    {
        $user = User::query()->create(['name' => 'حساب اختبار محلي '.$suffix, 'email' => 'gemini-'.$suffix.'@example.invalid',
            'phone' => '+96777000001'.$suffix, 'password' => Hash::make(self::PASSWORD),
            'account_type' => User::ACCOUNT_TYPE_REGULAR, 'account_status' => User::STATUS_ACTIVE,
            'identity_policy_version' => 2, 'email_verified_at' => now(), 'phone_verified_at' => now(), 'profile_completed_at' => now()]);
        $user->roles()->attach(Role::query()->where('key', 'registered_user')->sole()->id);
        DB::table('ai_review_eligibilities')->insert(['user_id' => $user->id, 'region_code' => 'YE',
            'approval_reference' => self::APPROVAL, 'adult_verified_at' => now()->subDay(), 'expires_at' => now()->addDay()]);
        return $user;
    }

    public static function property(User $owner, bool $published = true): Property
    {
        return Property::query()->create(['user_id' => $owner->id, 'type' => 'apartment', 'purpose' => 'sale',
            'title' => $published ? 'شقة الضياء في حدة' : 'مسودة محلية خاصة',
            'description' => 'تشمل شرفة واسعة وإطلالة على الحديقة. '.self::CONTACT, 'address' => 'حدة',
            'governorate_name' => 'صنعاء', 'latitude' => 15.3694, 'longitude' => 44.191,
            'price' => 90000, 'currency' => 'YER', 'area_m2' => 110, 'bedrooms' => 3,
            'contact_phone' => '+967770000999', 'status' => $published ? 'published' : 'draft',
            'review_status' => $published ? 'approved' : 'draft', 'published_at' => $published ? now() : null,
            'availability_status' => 'available']);
    }

    public static function index(Property $property): void
    {
        $document = self::document('ai');
        DB::table('ai_transfer_decisions')->insert(['user_id' => $property->user_id, 'purpose' => 'listing_index',
            'decision' => 'accepted', 'version' => $document['version'], 'document_sha256' => $document['sha256'], 'decided_at' => now()]);
        $index = app(PropertySemanticIndex::class);
        $index->queue($property->id);
        $revision = DB::table('property_search_embeddings')->where('property_id', $property->id)->value('revision');
        $event = CloudTaskEvent::query()->where('event_key', hash('sha256', PropertySemanticIndex::REFRESH.':'.$revision))->firstOrFail();
        $index->refresh($event);
    }

    public static function fake(?Closure $mode = null, ?Closure $observe = null): void
    {
        Http::preventStrayRequests();
        Http::fake(['generativelanguage.googleapis.com/*' => function (Request $request) use ($mode, $observe) {
            if (! $request->hasHeader('x-goog-api-key', self::KEY) || $request->method() !== 'POST') {
                throw new RuntimeException('Unexpected synthetic provider credentials or method.');
            }
            $body = $request->data();
            $embedding = str_ends_with($request->url(), ':embedContent');
            if ($embedding) {
                $text = $body['content']['parts'][0]['text'] ?? '';
                if (($body['model'] ?? null) !== 'models/'.GeminiClient::EMBEDDING_MODEL
                    || ($body['outputDimensionality'] ?? null) !== GeminiClient::EMBEDDING_DIMENSIONS || isset($body['taskType'])) {
                    throw new RuntimeException('Unexpected embedding contract.');
                }
                $task = str_starts_with($text, 'task: search result | query: ') ? 'embedding_query' : 'embedding_listing';
                $input = [$text];
                $parts = [];
            } else {
                $parts = $body['contents'][0]['parts'];
                $input = json_decode($parts[0]['text'], true, 32, JSON_THROW_ON_ERROR);
                $format = $body['generationConfig']['responseFormat']['text'];
                $schema = json_encode($format['schema'], JSON_THROW_ON_ERROR);
                if (! preg_match('~/models/gemini-3\.1-flash-lite:(?:generateContent|streamGenerateContent\?alt=sse)$~', $request->url())
                    || $format['mimeType'] !== 'APPLICATION_JSON'
                    || preg_match('/"(?:maxLength|maxItems|minItems)":/', $schema) || isset($body['tools'])) {
                    throw new RuntimeException('Unexpected or over-constrained generation contract.');
                }
                $task = match (true) {
                    isset($input['current_filters']) => 'search',
                    isset($input['current_facts']) => 'listing_extract',
                    isset($input['user_details']), isset($input['verified_facts']) => 'listing_description',
                    isset($input['available_facts']) => 'property_question',
                    isset($input['task']) => 'transcribe',
                    isset($input['conversation']) => count($parts) === 2 ? 'support_image' : 'support',
                    isset($input['submitted_property']) => 'duplicate_photo',
                    default => throw new RuntimeException('Unexpected provider input contract.'),
                };
                if ($task === 'transcribe' && ! in_array($parts[1]['inlineData']['mimeType'] ?? null, ['audio/wav', 'audio/mp4'], true)) {
                    throw new RuntimeException('Unexpected transcription MIME.');
                }
            }
            if (str_contains(json_encode($input, JSON_THROW_ON_ERROR), self::CONTACT)) {
                throw new RuntimeException('A private fixture contact reached the provider.');
            }
            $observe?->__invoke($task, $input, $parts);
            $outcome = $mode?->__invoke() ?? 'ok';
            if ($outcome === 'timeout') throw new ConnectionException('synthetic timeout, private details must stay inside Laravel');
            if ($outcome === '400' || $outcome === '503') return Http::response(['error' => ['message' => self::CONTACT]], (int) $outcome);
            if ($outcome === '429') return Http::response(['error' => ['message' => self::CONTACT]], 429, ['Retry-After' => '3']);
            if ($embedding) {
                return Http::response(['embedding' => ['values' => $outcome === 'invalid'
                    ? [0] : [1, ...array_fill(0, GeminiClient::EMBEDDING_DIMENSIONS - 1, 0)]]]);
            }
            $answer = is_array($outcome) ? $outcome : match ($task) {
                'search' => ['set' => ['min_bedrooms' => 3], 'remove' => []],
                'listing_extract' => ['fields' => ['type' => 'apartment', 'purpose' => 'sale', 'bedrooms' => 3, 'has_parking' => true]],
                'listing_description' => isset($input['user_details'])
                    ? ['detail_order' => array_reverse(array_keys($input['user_details']))]
                    : ['fact_order' => array_keys($input['verified_facts']), 'tone' => 'direct'],
                'property_question' => ['keys' => [], 'quote' => 'تشمل شرفة واسعة'],
                'transcribe' => ['transcript' => 'شقة قريبة من الحديقة'],
                'support' => $outcome === 'support-clarify'
                    ? ['state' => 'clarify', 'body' => 'في أي شاشة ظهر اللون، وماذا فعلت قبله؟', 'topic' => 'none']
                    : ['state' => 'answer', 'body' => 'راجع إعدادات التطبيق من صفحة حسابي.', 'topic' => 'none'],
                'support_image' => ['state' => 'answer', 'body' => 'راجع إعدادات التطبيق من صفحة حسابي.', 'topic' => 'none'],
                'duplicate_photo' => ['signal' => 'inconclusive'],
            };
            $result = ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [[
                'text' => $outcome === 'invalid' ? 'broken JSON' : json_encode($answer, JSON_THROW_ON_ERROR),
            ]]]]]];
            if (str_contains($request->url(), ':streamGenerateContent')) {
                return Http::response('data: '.json_encode($result, JSON_THROW_ON_ERROR)."\n\n", 200, ['Content-Type' => 'text/event-stream']);
            }
            return Http::response($result);
        }]);
    }
}
