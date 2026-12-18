<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ContentModerationEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ContentModerationSubmissionController extends Controller
{
    public function show(Request $request, int $event): JsonResponse
    {
        $row = ContentModerationEvent::query()->whereKey($event)
            ->where('actor_user_id', $request->user()->id)->where('surface', '<>', 'private_message')->firstOrFail();
        return response()->json(['data' => [
            'id' => $row->id, 'surface' => $row->surface, 'status' => $row->status,
            'can_retry' => $row->status === 'approved',
            'message' => match ($row->status) {
                'approved' => 'اعتُمد النص. أعد الإرسال من النموذج الأصلي؛ جميع قواعد العملية ما زالت مطبقة.',
                'rejected' => 'لم يُعتمد هذا النص. عدّله وأعد الإرسال.',
                'applied' => 'اكتمل إرسال النص المعتمد.',
                default => 'النص قيد المراجعة. احتفظ بالمدخلات إلى حين صدور القرار.',
            },
        ]])->header('Cache-Control', 'private, no-store');
    }
}
