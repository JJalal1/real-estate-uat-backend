<?php

namespace App\Services;

use App\Models\SupportCase;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AiAnswerFeedback
{
    public function decorate(Request $request, string $surface, array $data): array
    {
        if (! $request->attributes->get('aqari_ai_answer_generated')) return $data;
        $actor = app(AiProviderAccess::class)->actor($request);
        if (! $actor) return $data;

        $reference = $this->issue($actor, $surface);

        return $reference === null ? $data : $data + ['ai_receipt'=>$reference];
    }

    public function issue(User $actor, string $surface, ?int $messageId = null): ?string
    {
        return DB::transaction(function () use ($actor, $surface, $messageId): ?string {
            $locked = User::query()->lockForUpdate()->find($actor->id);
            if ($locked?->account_status !== User::STATUS_ACTIVE) return null;
            $reference = (string) Str::uuid();
            DB::table('ai_answer_receipts')->insert([
                'user_id'=>$actor->id, 'reference'=>$reference, 'surface'=>$surface,
                'support_case_message_id'=>$messageId, 'created_at'=>now(),
            ]);

            return $reference;
        });
    }

    public function report(Request $request, string $receipt, SupportCaseService $support)
    {
        $reasons = [
            'incorrect'=>'معلومة غير صحيحة',
            'unsafe'=>'محتوى غير آمن',
            'privacy'=>'خصوصية البيانات',
            'other'=>'سبب آخر',
        ];
        $input = $request->validate(['reason'=>['required', Rule::in(array_keys($reasons))]]);
        $actor = $request->user();
        $reference = DB::transaction(function () use ($receipt, $actor, $support, $input, $reasons, $request): string {
            $locked = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless($locked->account_status === User::STATUS_ACTIVE, 403);
            $answer = DB::table('ai_answer_receipts')->where('reference', $receipt)->where('user_id', $locked->id)
                ->lockForUpdate()->first();
            abort_unless($answer, 404);
            if ($answer->support_case_id !== null) {
                return SupportCase::query()->findOrFail($answer->support_case_id)->reference;
            }
            $priority = $input['reason'] === 'unsafe' ? 'high' : 'normal';
            $case = $support->create($locked, 'support_ticket', 'بلاغ عن إجابة المساعد',
                $reasons[$input['reason']], 'ai_answer', (int) $answer->id, 'ai_answer', $priority, $request, channel:'human');
            DB::table('ai_answer_receipts')->where('id', $answer->id)->update(['support_case_id'=>$case->id]);

            return $case->reference;
        });

        return response()->json(['data'=>['reference'=>$reference]])->header('Cache-Control', 'private, no-store');
    }
}
