<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ContentModeration\ViolationLedger;
use App\Models\PropertyImage;
use App\Models\SupportCase;
use App\Models\SupportTask;
use App\Services\ListingImageService;
use App\Services\SupportReportEvidence;
use App\Services\SupportReportGroups;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class SupportReportWorkspaceController extends Controller
{
    public function __construct(private readonly SupportReportGroups $reports) {}

    public function show(Request $request, SupportTask $task): JsonResponse
    {
        return response()->json(['data' => $this->reports->detail($request->user(), $task, $request)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function contact(Request $request, SupportTask $task, SupportCase $case): JsonResponse
    {
        $input = $request->validate([
            'body' => ['required', 'string', 'min:2', 'max:5000'],
            'client_key' => ['required', 'uuid'],
        ]);
        $case = $this->reports->contact($request->user(), $task, $case, trim($input['body']), $input['client_key'], $request);

        return response()->json(['data' => ['case_id' => $case->id]]);
    }

    public function listing(Request $request, SupportTask $task, SupportCase $case): JsonResponse
    {
        if ($case->target_type === 'listing_video') {
            $this->reports->assertEvidenceAccess($request->user(), $case, $task);
            $snapshot = SupportReportEvidence::reviewSnapshot($case);
            return response()->json(['data'=>[
                'id'=>$case->context_property_id, 'title'=>$snapshot['listing']['title'] ?? 'إعلان الفيديو المبلّغ عنه',
                'video'=>app(ListingVideoController::class)->evidencePresentation($task, $case),
                'images'=>[],
            ]])->header('Cache-Control', 'private, no-store');
        }
        $listing = $this->reports->reportedListing($request->user(), $task, $case);
        $photos = $case->target_type === 'listing_image'
            ? PropertyImage::query()->whereKey($case->target_id)->where('property_id', $listing->id)->get()
                ->filter(fn (PropertyImage $image) => SupportReportEvidence::matchesReportedImage($case, $image))
            : $listing->images()->get(['id', 'cdn_url']);

        return response()->json(['data' => [
            'id' => $listing->id, 'title' => $listing->title, 'description' => $listing->description,
            'price' => $listing->price, 'currency' => $listing->currency, 'address' => $listing->address,
            'purpose' => $listing->purpose, 'status' => $listing->status,
            'historical_listing' => $case->target_type === 'listing' ? (SupportReportEvidence::reviewSnapshot($case)['listing'] ?? null) : null,
            'visible' => $listing->isPubliclyVisible(),
            'images' => $photos->map(fn (PropertyImage $image) => [
                'id' => $image->id, 'legacy_url' => $image->cdn_url,
            ])->values(),
        ]])->header('Cache-Control', 'private, no-store');
    }

    public function listingPhoto(Request $request, SupportTask $task, SupportCase $case, PropertyImage $image, ListingImageService $images): Response
    {
        $listing = $this->reports->reportedListing($request->user(), $task, $case);
        abort_unless((int) $image->property_id === (int) $listing->id && !$image->cdn_url, 404);
        if ($case->target_type === 'listing_image') {
            abort_unless(SupportReportEvidence::matchesReportedImage($case, $image), 404);
        } else {
            abort_if($image->moderationActions()->effective()->exists(), 404);
        }

        return $images->response($image->path, 'detail', false);
    }

    public function decide(Request $request, SupportTask $task): JsonResponse
    {
        $input = $request->validate([
            'action' => ['required', Rule::in(['resolve', 'dismiss', 'ban_listing', 'suspend_listing', 'ban_account', 'suspend_account', 'hide_image', 'hide_video', 'lift', 'confirm_violation'])],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
            'client_key' => ['required', 'uuid'],
            'property_id' => ['required_if:action,ban_listing,suspend_listing', 'integer', 'min:1'],
            'case_id' => ['required_if:action,hide_image,hide_video,confirm_violation', 'integer', 'min:1'],
            'severity' => ['required_if:action,confirm_violation', Rule::in(ViolationLedger::SEVERITIES)],
            'expires_at' => ['required_if:action,suspend_listing,suspend_account', 'date'],
            'moderation_id' => ['required_if:action,lift', 'integer', 'min:1'],
        ]);
        if (isset($input['expires_at'])) $input['expires_at'] = Carbon::parse($input['expires_at'])->utc();
        $this->reports->decide($request->user(), $task, $input, $request);

        return response()->json(['data' => ['saved' => true]]);
    }
}
