<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ContentModeration\PenaltySimulation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ContentModerationSimulationController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json(['data' => [
            'mode' => 'simulation', 'enforcement_enabled' => false,
            'proposal' => PenaltySimulation::PROPOSAL, 'thresholds' => PenaltySimulation::THRESHOLDS,
        ]]);
    }

    public function simulate(Request $request, PenaltySimulation $simulation): JsonResponse
    {
        if (array_diff(array_keys($request->all()), ['cases', 'proposal', 'thresholds', 'capability_duration_days']) !== []) {
            throw ValidationException::withMessages(['cases' => ['أرسل عناصر المحاكاة المرقمة وقيم الاقتراح فقط.']]);
        }
        $input = $request->validate([
            'cases' => ['required', 'list', 'min:1', 'max:100'],
            'cases.*' => ['required', 'array:reference,severity,state,age_days'],
            'cases.*.reference' => ['required', 'integer', 'between:1,100'],
            'cases.*.severity' => ['required', Rule::in(PenaltySimulation::SEVERITIES)],
            'cases.*.state' => ['required', Rule::in(['confirmed', 'unproven', 'reversed'])],
            'cases.*.age_days' => ['required', 'integer', 'between:0,3650'],
            'proposal' => ['sometimes', 'required_array_keys:minor,moderate,serious', 'array:minor,moderate,serious'],
            'proposal.*' => ['required', 'array:points,valid_days'],
            'proposal.*.points' => ['required', 'integer', 'between:1,10'],
            'proposal.*.valid_days' => ['required', 'integer', 'between:1,365'],
            'thresholds' => ['sometimes', 'required_array_keys:notice,capability_review,senior_review', 'array:notice,capability_review,senior_review'],
            'thresholds.notice' => ['required_with:thresholds', 'integer', 'between:1,100'],
            'thresholds.capability_review' => ['required_with:thresholds', 'integer', 'between:1,100', 'gt:thresholds.notice'],
            'thresholds.senior_review' => ['required_with:thresholds', 'integer', 'between:1,100', 'gt:thresholds.capability_review'],
            'capability_duration_days' => ['sometimes', 'integer', 'between:1,7'],
        ]);

        $proposal = $input['proposal'] ?? PenaltySimulation::PROPOSAL;
        $thresholds = PenaltySimulation::THRESHOLDS;
        foreach ($thresholds as $action => $threshold) {
            $thresholds[$action]['points'] = (int) ($input['thresholds'][$action] ?? $threshold['points']);
        }
        $thresholds['capability_review']['duration_days'] = (int) ($input['capability_duration_days'] ?? 1);

        return response()->json(['data' => $simulation->evaluate($input['cases'], $proposal, $thresholds)]);
    }
}
