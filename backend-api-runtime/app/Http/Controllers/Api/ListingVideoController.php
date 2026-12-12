<?php

namespace App\Http\Controllers\Api;

use App\Models\ListingVideo;
use App\Models\Property;
use App\Services\ApiTokenService;
use App\Services\CloudAssetStorageService;
use App\Services\ListingEditorDraftService;
use App\Services\ListingVideoIntake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class ListingVideoController
{
    public function __construct(private readonly ListingVideoIntake $intake) {}

    public function status(Request $request, string $key, ListingEditorDraftService $drafts): JsonResponse
    {
        $draft = $drafts->owned($request->user(), $key);
        return $this->privateData(['video'=>$this->intake->forDraft($draft)?->statusData(true)]);
    }

    public function issue(Request $request, string $key, string $fileKey): JsonResponse
    {
        $input = $request->validate([
            'bytes'=>['required', 'integer', 'min:1', 'max:'.config('listing_video.max_bytes')],
            'duration_ms'=>['required', 'integer', 'min:250', 'max:'.(config('listing_video.max_seconds') * 1000)],
            'mime'=>['required', Rule::in(ListingVideoIntake::MIMES)],
            'sha256'=>['required', 'regex:/^[0-9a-f]{64}$/D'],
        ]);
        $input['bytes'] = (int) $input['bytes'];
        $input['duration_ms'] = (int) $input['duration_ms'];
        return $this->privateData($this->intake->issue($request->user(), $key, $fileKey, $input, $request->header('Origin')));
    }

    public function offset(Request $request, string $key, string $video): JsonResponse
    {
        return $this->privateData(['offset'=>$this->intake->offset($request->user(), $key, $video)]);
    }

    public function complete(Request $request, string $key, string $video): JsonResponse
    {
        return $this->privateData($this->intake->complete($request->user(), $key, $video));
    }

    public function retry(Request $request, string $key, string $video): JsonResponse
    {
        return $this->privateData($this->intake->retry($request->user(), $key, $video));
    }

    public function remove(Request $request, string $key, string $video): Response
    {
        $this->intake->remove($request->user(), $key, $video);
        return response()->noContent()->header('Cache-Control', 'private, no-store');
    }

    public function media(Request $request, ListingVideo $video, string $asset, ApiTokenService $tokens, CloudAssetStorageService $storage): Response
    {
        abort_unless($video->active && $video->state === 'ready', 404);
        $listing = $video->property_id ? Property::find($video->property_id) : null;
        abort_if($video->property_id && (!$listing || $video->actor_id !== (int) $listing->user_id), 404);
        $viewer = config('app.marketplace_catalog_only') ? null : $tokens->authenticate($request, false);
        $owner = $viewer && (int) $viewer->id === $video->actor_id && $viewer->canManageExistingListings();
        $public = config('listing_video.playback') && $video->review === 'approved' && $listing?->isPubliclyVisible();
        if (!$owner && !$public) {
            abort_unless($viewer?->hasPermission('listings.moderate') && $listing
                && in_array($listing->review_status, ['submitted', 'under_review'], true), 404);
            app(ListingReviewController::class)->assertReviewerCanView($request, $listing, $viewer);
        }

        try {
            if ($asset === 'poster') return $storage->responsePrivateVideoPoster($video->derivativePath('poster.jpg'));
            $size = (int) ($video->renditions[$asset]['bytes'] ?? 0);
            if ($size < 1) return response('', 404)->header('Cache-Control', 'private, no-store');
            $headers = [
                'Content-Type'=>'video/mp4', 'Cache-Control'=>'private, no-store',
                'X-Content-Type-Options'=>'nosniff', 'Accept-Ranges'=>'bytes',
            ];
            $range = $request->header('Range');
            $path = $video->derivativePath("$asset.mp4");
            if (!$range || $request->isMethod('HEAD')) {
                $headers['Content-Length'] = (string) $size;
                return $request->isMethod('HEAD')
                    ? response('', 200, $headers) : $storage->responsePrivateVideo($path, $size, $headers);
            }
            $window = $this->byteWindow($range, $size);
            if (!$window) return response('', 416, $headers + ['Content-Range'=>"bytes */$size"]);
            [$first, $last] = $window;
            return response($storage->readPrivateRange($path, $first, $last), 206, $headers + [
                'Content-Range'=>"bytes $first-$last/$size", 'Content-Length'=>(string) ($last-$first+1),
            ]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable) {
            return response('', 503)->header('Cache-Control', 'private, no-store');
        }
    }

    private function byteWindow(string $range, int $size): ?array
    {
        if (!preg_match('/^bytes=([0-9]{0,12})-([0-9]{0,12})$/D', $range, $parts)) return null;
        $limit = 2 * 1024 * 1024;
        if ($parts[1] === '') {
            $length = min((int) $parts[2], $size, $limit);
            return $length > 0 ? [$size - $length, $size - 1] : null;
        }
        $first = (int) $parts[1];
        $last = min($parts[2] === '' ? $size - 1 : (int) $parts[2], $size - 1, $first + $limit - 1);
        return $last >= $first ? [$first, $last] : null;
    }

    private function privateData(array $data): JsonResponse
    {
        return response()->json(['data'=>$data])->header('Cache-Control', 'private, no-store');
    }
}
