<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\SerializesPropertyCards;
use App\Services\PropertyDiscoveryFilterService;
use App\Services\PropertySemanticSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class PropertySemanticSearchController
{
    use SerializesPropertyCards;

    public function __invoke(Request $request, PropertySemanticSearch $search, PropertyDiscoveryFilterService $discovery): JsonResponse
    {
        abort_unless(config('ai_semantic.enabled'), 404);
        $input = $request->validate(['query' => ['required','string','max:120'], 'filters' => ['present','array'],
            'mode' => ['sometimes','in:lexical,semantic,hybrid'], 'exclude' => ['sometimes','array','list','max:100'],
            'exclude.*' => ['integer','min:1']]);
        $rules = $discovery->rules();
        if (array_diff_key($input['filters'], $rules) !== []) {
            throw ValidationException::withMessages(['filters' => ['يوجد فلتر غير مدعوم.']]);
        }
        $filters = Validator::make($input['filters'], $rules)->validate();
        $result = $search->search($input['query'], $filters, $input['mode'] ?? 'hybrid', $input['exclude'] ?? []);

        return response()->json(['data' => array_map(fn ($row) => [
            ...$this->summaryData($row[0], $request, knownPublic: true),
            'match' => $row[1],
            'match_reason' => $row[1] === 'lexical' ? 'تطابق نصي' : 'وصف قريب من معنى طلبك ضمن الفلاتر المحددة',
        ], $result['rows']), 'meta' => ['vector_status' => $result['vector_status'], 'limited' => $result['limited']]])
            ->header('Cache-Control', 'private, no-store');
    }
}
