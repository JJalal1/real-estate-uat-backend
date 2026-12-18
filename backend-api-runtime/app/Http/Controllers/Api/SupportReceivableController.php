<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PropertyPlatformReceivable;
use App\Services\ReceivableFollowUpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SupportReceivableController extends Controller
{
    public function index(Request $request, ReceivableFollowUpService $followUp): JsonResponse
    {
        return response()->json(['data' => $followUp->supportWorkspace($request->user())]);
    }

    public function remind(Request $request, PropertyPlatformReceivable $receivable, ReceivableFollowUpService $followUp): JsonResponse
    {
        $values = $request->validate([
            'body' => ['required', 'string', 'min:2', 'max:1000'],
            'client_key' => ['required', 'string', 'max:90'],
        ]);

        return response()->json(['data' => $followUp->remind($request->user(), $receivable, $values['body'], $values['client_key'], $request)]);
    }
}
