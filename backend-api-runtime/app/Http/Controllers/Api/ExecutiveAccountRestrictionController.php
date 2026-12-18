<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SupportModerationAction;
use App\Models\User;
use App\Services\ExecutiveAccountRestrictionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ExecutiveAccountRestrictionController extends Controller
{
    public function __construct(private readonly ExecutiveAccountRestrictionService $restrictions) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'scope' => ['sometimes', Rule::in(['publication', 'account'])],
            'kind' => ['sometimes', Rule::in([...ExecutiveAccountRestrictionService::KINDS, 'account_suspension'])],
            'user_id' => ['sometimes', 'integer', 'min:1'],
            'search' => ['sometimes', 'string', 'max:120'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'active' => ['sometimes', Rule::in(['true', 'false', '1', '0'])],
        ]);
        if (array_key_exists('active', $filters)) $filters['active'] = $request->boolean('active');

        return response()->json($this->restrictions->index($request->user(), $filters));
    }

    public function apply(Request $request, User $user): JsonResponse
    {
        $values = $request->validate([
            'kind' => ['required', Rule::in(ExecutiveAccountRestrictionService::KINDS)],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'duration_days' => ['required_if:kind,account_temporary', 'prohibited_unless:kind,account_temporary,debt_payment_only', 'integer', 'min:1', 'max:365'],
            'receivable_id' => ['nullable', 'required_if:kind,debt_payment_only', 'integer', 'min:1'],
        ]);
        return response()->json(['data' => $this->restrictions->apply($request->user(), $user, $values, $request)], 201);
    }

    public function lift(Request $request, SupportModerationAction $restriction): JsonResponse
    {
        $values = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);
        return response()->json(['data' => $this->restrictions->lift($request->user(), $restriction, $values['reason'], $request)]);
    }

    public function receivables(Request $request, User $user): JsonResponse
    {
        return response()->json(['data' => $this->restrictions->outstandingFor($request->user(), $user)]);
    }
}
