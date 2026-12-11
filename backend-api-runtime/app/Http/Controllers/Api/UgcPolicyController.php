<?php

namespace App\Http\Controllers\Api;

use App\Services\UgcPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class UgcPolicyController
{
    public function __construct(private readonly UgcPolicy $policy) {}

    public function show(): JsonResponse
    {
        return $this->response(['policy' => $this->policy->current()]);
    }

    public function status(Request $request): JsonResponse
    {
        $policy = $this->policy->current();

        return $this->response([
            'policy' => $policy,
            'accepted' => $policy === null || $this->policy->accepted($request->user(), $policy),
        ]);
    }

    public function accept(Request $request): JsonResponse
    {
        $data = $request->validate([
            'policy_id' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'accepted' => ['required', 'accepted'],
        ]);
        $policy = $this->policy->accept($request->user(), $data['policy_id']);

        return $this->response(['policy' => $policy, 'accepted' => true]);
    }

    private function response(array $data): JsonResponse
    {
        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }
}
