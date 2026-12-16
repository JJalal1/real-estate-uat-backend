<?php

namespace App\Services;

use Closure;
use Illuminate\Support\Str;

class AiFeatureQuota
{
    private const LIMIT = 5;
    private const TIMEZONE = 'Asia/Aden';
    private const LEASE_SECONDS = 120;
    private const REPLAY_SECONDS = 30;
    private const FEATURE_ATTRIBUTE = 'aqari_ai_feature';
    private const RESERVATION_ATTRIBUTE = 'aqari_ai_feature_reservation';
    private const TASKS = [
        'search' => 'smart_search',
        'embedding_query' => 'semantic_search',
        'transcribe' => 'voice_transcription',
        'listing_extract' => 'listing_assistant',
        'listing_description' => 'listing_description',
        'property_question' => 'property_question',
    ];
    private const MESSAGES = [
        'smart_search' => ['من البحث الذكي', 'يمكنك متابعة البحث العادي واستخدام الفلاتر.'],
        'semantic_search' => ['من البحث حسب المعنى', 'يمكنك متابعة البحث العادي واستخدام الفلاتر.'],
        'voice_transcription' => ['من تفريغ الصوت', 'يمكنك كتابة النص يدويًا.'],
        'listing_assistant' => ['من تجهيز الإعلان', 'يمكنك تعبئة بيانات إعلانك يدويًا.'],
        'listing_description' => ['من إنشاء الوصف وتحسينه', 'يمكنك كتابة الوصف وتعديله يدويًا.'],
        'property_question' => ['من سؤال العقار', 'يمكنك مراجعة تفاصيل العقار أو التواصل مع المعلن.'],
    ];

    public function __construct(private readonly AiFeatureUsageStore $usage) {}

    /** A controller owns the complete user operation, including validation and fallbacks. */
    public function run(string $feature, Closure $action, ?Closure $usable = null, ?Closure $respond = null): mixed
    {
        $attributes = request()->attributes;
        $attributes->set(self::FEATURE_ATTRIBUTE, $feature);
        $completed = false;
        try {
            $result = $action();
            $response = $respond === null ? $result : $respond($result);
            $completed = $usable === null || $usable($result);
            return $response;
        } finally {
            $reservation = $attributes->get(self::RESERVATION_ATTRIBUTE);
            $attributes->remove(self::RESERVATION_ATTRIBUTE);
            $attributes->remove(self::FEATURE_ATTRIBUTE);
            if ($reservation !== null) $this->settle($reservation, $completed);
        }
    }

    /** Called only after the existing provider authorization. Retries reuse the request's lease. */
    public function reserve(string $task, ?int $accountId, string $fingerprint): void
    {
        $request = request();
        $attributes = $request->attributes;
        $feature = $attributes->get(self::FEATURE_ATTRIBUTE);
        if ($feature === null || (self::TASKS[$task] ?? null) !== $feature
            || $attributes->has(self::RESERVATION_ATTRIBUTE)) return;

        $secret = (string) config('app.key');
        if ($accountId === null || $accountId < 1 || $secret === '') {
            app(GeminiClient::class)->unavailable();
        }
        $scope = hash_hmac('sha256', "ai-feature-v1:{$feature}:{$accountId}", $secret);
        $reference = $request->header('X-Aqari-AI-Operation');
        if (! is_string($reference) || preg_match('/\A[0-9a-f]{32}\z/i', $reference) !== 1) {
            $reference = Str::random(32); // Older clients still use the short payload replay fence.
        }
        $operation = hash_hmac('sha256', strtolower($reference), $scope);
        // Provider inputs omit boundaries, draft IDs and the subject of a property question.
        // Include those choices in the replay check without retaining them in the ledger.
        $context = match ($feature) {
            'smart_search' => $request->only('filters'),
            'semantic_search' => $request->only('filters', 'mode', 'exclude'),
            'listing_assistant', 'listing_description' => $request->only('property_id', 'editor_draft_key'),
            'property_question' => [$request->path()],
            default => [],
        };
        $fingerprint = hash_hmac('sha256', json_encode([$fingerprint, $context], JSON_THROW_ON_ERROR), $scope);
        $lease = Str::random(32);

        try {
            $expires = now('UTC')->addHours(48);
            $saved = $this->usage->change($scope, function (array $entries) use ($operation, $lease, $feature, $fingerprint): array {
                $entries = $this->currentEntries($entries);
                $completed = $reserved = 0;
                $day = now(self::TIMEZONE);
                foreach ($entries as $key => $entry) {
                    $finished = $entry['completed_at'] ?? null;
                    if ($key === $operation || (
                        $entry['fingerprint'] === $fingerprint
                        && ($finished === null || $finished > $day->timestamp - self::REPLAY_SECONDS)
                    )) {
                        if ($finished === null) $this->pending();
                        $this->refuse('ai_operation_completed', 'اكتمل هذا الطلب من قبل. يمكنك متابعة العمل أو بدء طلب جديد.', 409);
                    }
                    if ($entry['day'] !== $day->toDateString()) continue;
                    $reserved++;
                    if ($finished !== null) $completed++;
                }
                if ($completed >= self::LIMIT) {
                    $reset = $day->copy()->addDay()->startOfDay();
                    [$label, $alternative] = self::MESSAGES[$feature];
                    $this->refuse('ai_feature_quota_exceeded',
                        "استخدمت محاولاتك الخمس اليوم {$label}. تتجدد الحصة عند منتصف الليل بتوقيت اليمن. {$alternative}",
                        429, [
                            'feature' => $feature, 'limit' => self::LIMIT, 'used' => $completed,
                            'resets_at' => $reset->toIso8601String(),
                            'retry_after_seconds' => $reset->timestamp - $day->timestamp,
                        ]);
                }
                if ($reserved >= self::LIMIT) $this->pending();

                $entries[$operation] = [
                    'day' => $day->toDateString(), 'fingerprint' => $fingerprint,
                    'lease' => $lease, 'until' => $day->timestamp + self::LEASE_SECONDS,
                ];
                return $entries;
            }, $expires);
        } catch (AiFeatureQuotaException $error) {
            throw $error;
        } catch (\Throwable) {
            app(GeminiClient::class)->unavailable();
        }
        if (! $saved) app(GeminiClient::class)->unavailable();

        $attributes->set(self::RESERVATION_ATTRIBUTE, [$scope, $operation, $lease]);
    }

    private function settle(array $reservation, bool $completed): void
    {
        [$scope, $operation, $lease] = $reservation;
        try {
            $saved = $this->usage->change($scope, function (array $entries) use ($operation, $lease, $completed): ?array {
                $entries = $this->currentEntries($entries);
                if (($entries[$operation]['lease'] ?? null) !== $lease) return null;
                if ($completed) {
                    $entries[$operation]['completed_at'] = now()->timestamp;
                    unset($entries[$operation]['lease'], $entries[$operation]['until']);
                } else {
                    unset($entries[$operation]);
                }
                return $entries;
            });
        } catch (\Throwable) {
            $saved = false; // A lost pending lease expires without becoming a completed use.
        }
        if ($completed && ! $saved) app(GeminiClient::class)->unavailable();
    }

    private function currentEntries(array $entries): array
    {
        $now = now(self::TIMEZONE);
        $first = $now->copy()->subDay()->toDateString();
        return array_filter($entries, static fn (array $entry): bool =>
            $entry['day'] >= $first && (isset($entry['completed_at']) || $entry['until'] > $now->timestamp));
    }

    private function pending(): never
    {
        $this->refuse('ai_operation_pending',
            'هناك طلبات قيد المعالجة لهذه الميزة. انتظر اكتمالها ثم حاول مجددًا.', 409, ['retry_after_seconds' => 2]);
    }

    private function refuse(string $code, string $message, int $status, array $details = []): never
    {
        $response = response()->json(['code' => $code, 'message' => $message] + $details, $status)
            ->header('Cache-Control', 'private, no-store');
        if (isset($details['retry_after_seconds'])) $response->header('Retry-After', (string) $details['retry_after_seconds']);
        throw new AiFeatureQuotaException($response);
    }
}
