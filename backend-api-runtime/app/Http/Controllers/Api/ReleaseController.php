<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReleaseController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $platform = $request->query('platform', 'android');
        abort_unless(in_array($platform, ['android', 'ios'], true), 422, 'Unsupported platform.');

        $release = (array) config('release.'.$platform, []);
        $minimum = max(1, (int) ($release['minimum_supported_build'] ?? 1));
        $latest = max($minimum, (int) ($release['latest_build'] ?? $minimum));

        return response()->json([
            'data' => [
                'platform' => $platform,
                'minimum_supported_build' => $minimum,
                'latest_build' => $latest,
                'store_url' => filled($release['store_url'] ?? null)
                    ? (string) $release['store_url']
                    : null,
                'message' => (string) ($release['message'] ?? 'يتوفر إصدار أحدث من عقار.'),
            ],
        ])->header('Cache-Control', 'public, max-age=300');
    }
}
