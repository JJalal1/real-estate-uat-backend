<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use App\Services\ApiTokenService;
use App\Services\GeneralManagerAssistant;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class GeneralManagerAssistantController
{
    public function __invoke(Request $request, GeneralManagerAssistant $assistant, ApiTokenService $tokens): Response
    {
        $actor = $request->user();
        $this->authorizeManager($actor);
        abort_unless(config('manager_assistant.enabled'), 404);
        $input = $request->validate([
            'question' => ['required','string','max:480'],
            'topic' => ['nullable', Rule::in(GeneralManagerAssistant::TOPICS)],
            'period' => ['nullable','in:day,7d,30d'],
            'compare' => ['sometimes','boolean'],
        ]);
        $answer = fn () => $assistant->answer($actor, $input['question'], $input['topic'] ?? null,
            $input['period'] ?? null, (bool) ($input['compare'] ?? false));
        if (! str_contains((string) $request->header('Accept'), 'application/x-ndjson')) {
            return response()->json(['data' => $answer()])->header('Cache-Control', 'private, no-store');
        }

        return response()->stream(function () use ($request, $tokens, $answer): void {
            $emit = static function (string $type, array $data = []): void {
                echo json_encode(['event' => $type, 'data' => (object) $data], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
                if (ob_get_level() > 0) ob_flush();
                flush();
            };
            $emit('ready');
            if (connection_aborted()) return;
            try {
                $this->authorizeManager($tokens->authenticate($request));
                $data = $answer();
                $this->authorizeManager($tokens->authenticate($request));
                if (connection_aborted()) return;
                [$facts, $notes] = [
                    array_intersect_key($data, array_flip(['topic','period','previous_period','facts','comparison'])),
                    array_intersect_key($data, array_flip(['observations','proposals'])),
                ];
                $emit('facts', $facts);
                if (! connection_aborted()) $emit('complete', $notes);
            } catch (\Throwable) {
                if (! connection_aborted()) $emit('error', ['message' => 'تعذر إعداد الإجابة. حدّث الجلسة أو راجع التقرير المعتمد.']);
            }
        }, 200, ['Content-Type' => 'application/x-ndjson', 'Cache-Control' => 'private, no-store, no-transform', 'X-Accel-Buffering' => 'no']);
    }

    private function authorizeManager(?User $actor): void
    {
        abort_unless($actor?->isActive() && ($actor->is_platform_owner || $actor->hasRole('super_admin')), 403);
    }
}
