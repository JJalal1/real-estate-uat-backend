<?php

namespace App\Services\ContentModeration;

use App\Models\ContentModerationEvent;
use App\Models\User;
use App\Services\UgcPolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Explicit opt-in write gates; this is never an all-request-field scanner. */
final class ContentModerationWriteService
{
    private const RECEIPTS = 'aqer.content_moderation.receipts';

    public function __construct(
        private readonly ContentModerationService $moderation,
        private readonly ContentModerationTargetService $targets,
    ) {}

    public function guard(
        Request $request, string $surface, array $values, ?Model $target = null,
        ?User $actor = null, array $fieldMap = [], ?string $newType = null,
    ): array {
        $actor ??= $request->user();
        $input = [];
        foreach (ContentModerationService::SURFACES[$surface] ?? [] as $field) {
            $source = $fieldMap[$field] ?? $field;
            if (array_key_exists($source, $values)) $input[$field] = $values[$source];
        }
        $rentalConditions = null;
        if ($surface === 'listing' && array_key_exists('rental_conditions', $values)) {
            $rentalConditions = $values['rental_conditions'];
            if (is_string($rentalConditions)) {
                try { $rentalConditions = json_decode($rentalConditions, true, 8, JSON_THROW_ON_ERROR); }
                catch (\JsonException) { $rentalConditions = null; }
            }
            // The financial validator owns kinds, durations and amounts. Only
            // the explicitly public free text of a special condition is scanned.
            unset($input['rental_conditions']);
            if (is_array($rentalConditions) && array_is_list($rentalConditions)) {
                foreach (array_slice($rentalConditions, 0, 8) as $index => $condition) {
                    if (is_array($condition) && ($condition['kind'] ?? null) === 'special' && is_string($condition['text'] ?? null)) {
                        $input['rental_conditions.'.$index.'.text'] = $condition['text'];
                    }
                }
            }
        }
        if ($input === []) return $values;
        $inspection = $this->moderation->inspect($surface, $input);
        if ($inspection->decision->reason === 'disabled' || $inspection->decision->reason === 'surface_disabled') return $values;
        if ($inspection->decision->reason === 'catalog_unavailable') {
            throw new HttpResponseException(response()->json([
                'message' => 'خدمة التحقق من النص غير جاهزة مؤقتًا. احتفظ بمدخلاتك وحاول لاحقًا.',
                'code' => 'content_moderation_unavailable',
            ], 503)->header('Retry-After', '30'));
        }
        $private = $surface === 'private_message';
        $subjectType = $private ? null : $this->targets->type($target, $newType);
        $expectedHash = $private ? null : $this->targets->fingerprint($target, $request->path());
        $context = $private ? [] : ['subject_type' => $subjectType, 'subject_id' => $target?->getKey(),
            'expected_subject_hash' => $expectedHash];
        $approved = null;
        if (!$private && $actor && $inspection->decision->action === 'review') {
            foreach ($request->attributes->get(self::RECEIPTS, []) as $prior) {
                if ($prior['approved'] && $prior['actor']?->id === $actor->id
                    && $prior['inspection']->surface === $surface
                    && $prior['inspection']->catalogRevision === $inspection->catalogRevision
                    && ($prior['context']['subject_type'] ?? null) === $subjectType
                    && $prior['target']?->getKey() === $target?->getKey()
                    && hash_equals($this->moderation->fingerprint($prior['inspection']->pendingFields()), $this->moderation->fingerprint($inspection->pendingFields()))) {
                    $approved = $prior['approved'];
                    break;
                }
            }
            $approved ??= ContentModerationEvent::query()
                ->where('actor_user_id', $actor->id)->where('surface', $surface)
                ->where('subject_type', $subjectType)->where('subject_id', $target?->getKey())
                ->where('expected_subject_hash', $expectedHash)
                ->where('catalog_revision', $inspection->catalogRevision)
                ->where('input_hash', $this->moderation->fingerprint($inspection->pendingFields()))
                ->whereIn('status', ['approved', 'applied'])->where('human_decision', 'approve')
                ->latest('id')->first();
            if ($approved) $inspection = $inspection->approved();
        }
        $action = $inspection->decision->action;
        if ($action === 'review' && !$private && $actor && $request->header(UgcPolicy::CLIENT_HEADER) !== '1') {
            $message = 'يتطلب النص مراجعة. استخدم الموقع أو الإصدار المحدّث لإرساله ومتابعة القرار.';
            throw new HttpResponseException(response()->json([
                'message' => $message,
                'code' => 'content_moderation_client_upgrade_required',
                'errors' => $this->errors($inspection, $fieldMap, $message),
            ], 422));
        }
        $receipt = compact('inspection', 'actor', 'target', 'context', 'fieldMap', 'approved');
        $receipts = $request->attributes->get(self::RECEIPTS, []);
        $receipts[] = $receipt;
        $request->attributes->set(self::RECEIPTS, $receipts);
        if ($action === 'block' || ($private && $action === 'review')) {
            $message = $action === 'block'
                ? 'تعذر إرسال النص لأنه يخالف سياسة المحتوى. عدّل الحقول المحددة وحاول مجددًا.'
                : 'تحتاج الرسالة إلى مراجعة منك قبل الإرسال. عدّل النص، أو استخدم البلاغ الصريح عند الحاجة؛ لن يُعرض نصها في لوحة الرقابة.';
            throw new HttpResponseException(response()->json([
                'message' => $message,
                'code' => $action === 'block' ? 'content_moderation_blocked' : 'content_moderation_private_review_required',
                'errors' => $this->errors($inspection, $fieldMap, $message),
                'moderation' => $inspection->toArray(),
            ], 422));
        }
        if ($action === 'review') {
            if (!$actor) {
                // No anonymous moderation queue or unverified account identity.
                throw new HttpResponseException(response()->json([
                    'message' => 'اختر اسمًا واضحًا وآمنًا لإكمال التحقق. يمكنك طلب مراجعة الاسم من حسابك بعد الدخول.',
                    'code' => 'content_moderation_review_requires_identity',
                    'errors' => $this->errors($inspection, $fieldMap, 'يرجى تعديل هذا النص قبل إكمال التحقق.'),
                    'moderation' => $inspection->toArray(),
                ], 422));
            }
            // Called before business transactions. The event is durable even
            // though no listing/comment/rating/profile write is accepted yet.
            $event = DB::transaction(function () use ($actor, $surface, $subjectType, $target, $expectedHash, $inspection, $context) {
                // Concurrent retries share the account lock, so only one pending
                // public request is created for the same scope/text/revision.
                User::query()->lockForUpdate()->findOrFail($actor->id);
                $existing = ContentModerationEvent::query()->where('actor_user_id', $actor->id)
                    ->where('surface', $surface)->where('status', 'pending')
                    ->where('subject_type', $subjectType)->where('subject_id', $target?->getKey())
                    ->where('expected_subject_hash', $expectedHash)->where('catalog_revision', $inspection->catalogRevision)
                    ->where('input_hash', $this->moderation->fingerprint($inspection->pendingFields()))->latest('id')->first();
                return $existing ?? $this->moderation->record($actor, $inspection, $context + ['status' => 'pending']);
            });
            $receipts[array_key_last($receipts)]['event'] = $event;
            $request->attributes->set(self::RECEIPTS, $receipts);
            throw new HttpResponseException(response()->json([
                'message' => 'أُرسل النص للمراجعة ولم تُحفظ هذه التغييرات بعد. احتفظ بمدخلاتك وأعد الإرسال بعد الموافقة.',
                'code' => 'content_moderation_review_required',
                'errors' => $this->errors($inspection, $fieldMap, 'هذا النص قيد المراجعة.'),
                'moderation' => $inspection->toArray($event?->id),
            ], 202));
        }
        foreach ($inspection->sanitizedFields() as $field => $value) {
            if ($surface === 'listing' && preg_match('/^rental_conditions\.([0-7])\.text$/D', $field, $match) === 1 && is_array($rentalConditions)) {
                $rentalConditions[(int)$match[1]]['text'] = $value;
                $values['rental_conditions'] = $rentalConditions;
            } else $values[$fieldMap[$field] ?? $field] = $value;
        }
        return $values;
    }

    /** Bind newly created records without storing request/financial/file data. */
    public function bind(Request $request, Model $target, ?string $surface = null): void
    {
        $receipts = $request->attributes->get(self::RECEIPTS, []);
        foreach ($receipts as &$receipt) {
            if ($receipt['inspection']->surface === 'private_message') continue;
            if ($surface !== null && $receipt['inspection']->surface !== $surface) continue;
            if ($receipt['target'] === null || ($receipt['target']::class === $target::class && $receipt['target']->getKey() === $target->getKey())) {
                $receipt['target'] = $target;
                $receipt['context']['subject_type'] = $this->targets->type($target);
                $receipt['context']['subject_id'] = $target->getKey();
            }
        }
        $request->attributes->set(self::RECEIPTS, $receipts);
    }

    public function finish(Request $request, JsonResponse $response): void
    {
        $receipts = $request->attributes->get(self::RECEIPTS, []);
        $request->attributes->remove(self::RECEIPTS);
        $metadata = [];
        foreach ($receipts as $receipt) {
            $inspection = $receipt['inspection'];
            $success = $response->isSuccessful() && $response->getStatusCode() !== 202;
            $rejected = in_array($inspection->decision->action, ['block', 'review'], true);
            if (!$success && !$rejected) continue;
            if ($receipt['approved'] && $success) {
                $event = $receipt['approved'];
                $this->moderation->markApplied($event, array_replace($receipt['context'],
                    ['expected_subject_hash' => $this->targets->fingerprint($receipt['target']?->fresh())]));
            } elseif (!isset($receipt['event']) && !($inspection->decision->action === 'review' && $inspection->surface !== 'private_message' && !$receipt['actor'])) {
                $event = $this->moderation->record($receipt['actor'], $inspection, $receipt['context']);
            } else $event = $receipt['event'] ?? null;
            if ($success && ($inspection->decision->action === 'hide' || $receipt['approved'])) $metadata[] = $inspection->toArray($event?->id);
        }
        if ($metadata !== []) {
            $body = $response->getData(true);
            $body['moderation'] = count($metadata) === 1 ? $metadata[0] : ['action' => 'hide', 'receipts' => $metadata];
            $response->setData($body);
        }
    }

    private function errors(ModerationInspection $inspection, array $map, string $message): array
    {
        $errors = [];
        foreach ($inspection->decision->fields as $field) $errors[$map[$field] ?? $field] = [$message];
        return $errors ?: ['content' => [$message]];
    }
}
