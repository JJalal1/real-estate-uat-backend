<?php

namespace App\Http\Middleware;

use App\Models\Governorate;
use App\Services\SanaaRegion;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CanonicalGovernorate
{
    public function handle(Request $request, Closure $next): Response
    {
        // Old APKs and saved links can still submit the retired code or its numeric ID.
        foreach ([$request->query, $request->isJson() ? $request->json() : $request->request] as $bag) {
            $data = $bag->all();
            if (!$data) continue;
            $canonical = SanaaRegion::fields($data);
            if (isset($data['governorate_id']) && is_numeric($data['governorate_id'])
                && Governorate::query()->whereKey($data['governorate_id'])->where('code', SanaaRegion::LEGACY_CODE)->exists()) {
                $canonical['governorate_id'] = Governorate::query()->where('code', 'SANAA')->value('id')
                    ?? $data['governorate_id'];
            }
            if ($canonical !== $data) $bag->replace($canonical);
        }
        return $next($request);
    }
}
