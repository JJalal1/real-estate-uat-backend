<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use App\Services\AiProviderAccess;
use App\Services\PropertySemanticIndex;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AiPrivacyController
{
    private const DISCLOSURES = [
        'search_text' => 'قد يُرسل وصف البحث وبعض معاييره لفهم طلبك أو اقتراح إعلانات قريبة من معناه.',
        'listing_text' => 'قد يُرسل النص والمواصفات التي أدخلتها في المسودة لاستخراج الحقول أو اقتراح وصف.',
        'property_question' => 'قد يُرسل سؤالك مع مقتطفات من بيانات الإعلان العام للإجابة عنه.',
        'voice' => 'يُرسل التسجيل الذي تختار إرساله لتحويل كلامك إلى نص يمكنك مراجعته.',
        'support_text' => 'قد تُرسل رسالتك ومقتطفات من الحوار في طلب الدعم لمساعدتك في المشكلة.',
        'support_image' => 'قد تُرسل نسخة من الصورة التي أرفقتها لفهم المشكلة. يتطلب ذلك أيضًا موافقتك على إرسال نص الدعم.',
        'duplicate_image' => 'قد تُرسل صور من إعلاناتك أثناء مراجعة التشابه، بما في ذلك مراجعة تعمل في الخلفية.',
        'listing_index' => 'قد يُرسل عنوان إعلانك المنشور ووصفه في الخلفية لإتاحته ضمن نتائج البحث حسب المعنى.',
    ];

    public function show(Request $request, AiProviderAccess $access)
    {
        $actor = $access->actor($request);
        $document = $access->document();
        $purposes = [];
        foreach (AiProviderAccess::PURPOSES as $key => $label) {
            $decision = $actor ? $access->lastDecision($actor->id, $key) : null;
            $purposes[] = ['key'=>$key, 'label'=>$label, 'disclosure'=>self::DISCLOSURES[$key],
                'accepted'=>$access->accepted($decision, $document), 'decision'=>$decision?->decision];
        }

        return response()->json(['data'=>['eligible'=>$access->eligible($actor), 'document'=>$document,
            'purposes'=>$purposes]])->header('Cache-Control', 'private, no-store');
    }

    public function decide(Request $request, string $purpose, AiProviderAccess $access)
    {
        abort_unless(isset(AiProviderAccess::PURPOSES[$purpose]), 404);
        $input = $request->validate([
            'decision'=>['required', Rule::in(['accepted', 'declined', 'revoked'])],
            'version'=>['nullable', 'string', 'max:80'],
            'sha256'=>['nullable', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);
        $actor = $request->user();
        DB::transaction(function () use ($actor, $access, $purpose, $input): void {
            $locked = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless($locked->account_status === User::STATUS_ACTIVE, 403);
            $document = $access->document();
            $previous = $access->lastDecision($locked->id, $purpose);
            if ($input['decision'] !== 'revoked') {
                abort_unless($document && $document['version'] === ($input['version'] ?? null)
                    && $document['sha256'] === ($input['sha256'] ?? null), 409, 'راجع الإصدار الحالي للموافقة.');
                if ($input['decision'] === 'accepted') abort_unless($access->eligible($locked), 403);
            }
            if ($input['decision'] === 'revoked' && $previous?->decision !== 'accepted') return;
            $version = $input['decision'] === 'revoked' ? $previous->version : $document['version'];
            $hash = $input['decision'] === 'revoked' ? $previous->document_sha256 : $document['sha256'];
            if ($previous?->decision === $input['decision'] && $previous->version === $version
                && $previous->document_sha256 === $hash) return;

            DB::table('ai_transfer_decisions')->insert([
                'user_id'=>$locked->id, 'purpose'=>$purpose, 'document_sha256'=>$hash,
                'version'=>$version, 'decision'=>$input['decision'], 'decided_at'=>now(),
            ]);
            if ($purpose === 'listing_index') {
                $index = app(PropertySemanticIndex::class);
                if ($input['decision'] === 'accepted') {
                    $index->queueOwner($locked->id);
                } else {
                    $index->forgetOwner($locked->id);
                }
            }
        });

        return $this->show($request, $access);
    }
}
