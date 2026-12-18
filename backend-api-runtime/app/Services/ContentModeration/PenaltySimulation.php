<?php

namespace App\Services\ContentModeration;

/** Projects a synthetic scenario without consulting or changing account records. */
final class PenaltySimulation
{
    public const SEVERITIES = ['minor', 'moderate', 'serious'];

    public const PROPOSAL = [
        'minor' => ['points' => 1, 'valid_days' => 30],
        'moderate' => ['points' => 3, 'valid_days' => 60],
        'serious' => ['points' => 5, 'valid_days' => 90],
    ];

    public const THRESHOLDS = [
        'notice' => ['points' => 3, 'duration_days' => 0],
        'capability_review' => ['points' => 6, 'duration_days' => 1],
        'senior_review' => ['points' => 10, 'duration_days' => 0],
    ];

    public function evaluate(array $cases, array $proposal, array $thresholds): array
    {
        $entries = [];
        $confirmed = [];
        $appealResults = array_filter($cases, fn (array $case): bool => $case['state'] === 'reversed');
        $reversed = array_fill_keys(array_map('intval', array_column($appealResults, 'reference')), true);
        $total = 0;
        foreach ($cases as $case) {
            $reference = (int) $case['reference'];
            $reason = match (true) {
                isset($reversed[$reference]) => 'reversed',
                $case['state'] !== 'confirmed' => $case['state'],
                isset($confirmed[$reference]) => 'duplicate',
                $case['age_days'] >= $proposal[$case['severity']]['valid_days'] => 'expired',
                default => 'counted',
            };
            $points = $reason === 'counted' ? (int) $proposal[$case['severity']]['points'] : 0;
            $entries[] = ['reference' => $reference, 'result' => $reason, 'points' => $points];
            if ($case['state'] === 'confirmed') {
                $confirmed[$reference] = true;
            }
            $total += $points;
        }

        $outcome = 'none';
        foreach ($thresholds as $action => $threshold) {
            if ($total >= $threshold['points']) {
                $outcome = $action;
            }
        }

        return [
            'mode' => 'simulation', 'enforcement_enabled' => false, 'entries' => $entries,
            'total_points' => $total, 'result' => $outcome,
            'duration_days' => $thresholds[$outcome]['duration_days'] ?? 0,
        ];
    }
}
