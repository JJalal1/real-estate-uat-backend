<?php

namespace App\Http\Controllers\Api;

use App\Models\ListingVideo;
use App\Models\ApiToken;
use App\Models\Property;
use App\Models\SupportCase;
use App\Models\SupportTask;
use App\Models\User;
use App\Services\ApiTokenService;
use App\Services\CloudAssetStorageService;
use App\Services\ListingEditorDraftService;
use App\Services\ListingVideoIntake;
use App\Services\SupportReportEvidence;
use App\Services\SupportReportGroups;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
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
        $viewer = config('app.marketplace_catalog_only') ? null
            : ($tokens->authenticate($request, false) ?? $this->previewViewer($request, $video, 'listing'));
        $this->authorizeMedia($request, $video, $viewer);
        return $this->serve($request, $video, $asset, $storage);
    }

    public function previewGrant(Request $request, ListingVideo $video): JsonResponse
    {
        $this->authorizeMedia($request, $video, $request->user());
        return $this->grant($request, $video, 'listing');
    }

    public function evidenceGrant(Request $request, SupportTask $task, SupportCase $case): JsonResponse
    {
        $video = $this->evidenceVideo($task, $case, $request->user());

        return $this->grant($request, $video, "evidence:$task->id:$case->id");
    }

    private function grant(Request $request, ListingVideo $video, string $scope): JsonResponse
    {
        $tokenId = (int) $request->attributes->get('stage6_api_token_id');
        abort_unless($tokenId > 0, 401);
        $expires = now()->addMinutes(5)->timestamp;
        return $this->privateData(['cookie'=>Crypt::encryptString(json_encode([
            'video'=>$video->id, 'scope'=>$scope, 'token'=>$tokenId, 'expires'=>$expires,
        ], JSON_THROW_ON_ERROR)), 'expires'=>$expires]);
    }

    private function previewViewer(Request $request, ListingVideo $video, string $scope): ?User
    {
        $cookie = $request->cookie('aqari_video_preview');
        if (!is_string($cookie) || strlen($cookie) > 1024) return null;
        try {
            $grant = json_decode(Crypt::decryptString($cookie), true, 8, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }
        if (($grant['video'] ?? null) !== $video->id || ($grant['scope'] ?? null) !== $scope
            || ($grant['expires'] ?? 0) < now()->timestamp) return null;
        $user = ApiToken::query()->whereKey($grant['token'] ?? 0)->where('expires_at', '>', now())->first()?->user;
        return $user?->isActive() ? $user : null;
    }

    private function authorizeMedia(Request $request, ListingVideo $video, ?User $viewer): void
    {
        abort_unless($video->active && $video->state === 'ready', 404);
        $listing = $video->property_id ? Property::find($video->property_id) : null;
        abort_if($video->property_id && (!$listing || $video->actor_id !== (int) $listing->user_id), 404);
        $owner = $viewer && (int) $viewer->id === $video->actor_id && $viewer->canManageExistingListings();
        $public = $video->publiclyPlayable($listing);
        if (!$owner && !$public) {
            abort_unless($viewer?->hasPermission('listings.moderate') && $listing
                && in_array($listing->review_status, ['submitted', 'under_review'], true), 404);
            app(ListingReviewController::class)->assertReviewerCanView($request, $listing, $viewer);
        }

    }

    public function evidence(Request $request, SupportTask $task, SupportCase $case, string $asset, ApiTokenService $tokens, CloudAssetStorageService $storage): Response
    {
        abort_if(config('app.marketplace_catalog_only') || !$case->listing_video_id, 404);
        $video = ListingVideo::findOrFail($case->listing_video_id);
        $viewer = $tokens->authenticate($request, false)
            ?? $this->previewViewer($request, $video, "evidence:$task->id:$case->id");
        $video = $this->evidenceVideo($task, $case, $viewer);

        return $this->serve($request, $video, $asset, $storage);
    }

    private function evidenceVideo(SupportTask $task, SupportCase $case, ?User $viewer): ListingVideo
    {
        abort_unless($viewer?->isActive(), 404);
        $groups = app(SupportReportGroups::class);
        if ($task->source_type === 'support_ticket') {
            $appeal = SupportCase::findOrFail($task->source_id);
            abort_unless($groups->videoAppealReport($viewer, $task, $appeal)?->is($case), 404);
        } else {
            $groups->assertEvidenceAccess($viewer, $case, $task);
        }

        $video = $this->recordedVideo($case);
        abort_unless($video, 404);

        return $video;
    }

    public function evidencePresentation(SupportTask $task, SupportCase $case): ?array
    {
        return $this->recordedVideo($case)?->playbackData(url("/api/admin/workspace/tasks/$task->id/reports/$case->id/listing/video"));
    }

    private function recordedVideo(SupportCase $case): ?ListingVideo
    {
        if ($case->target_type !== 'listing_video' || !$case->listing_video_id) return null;
        $video = ListingVideo::find($case->listing_video_id);
        $snapshot = SupportReportEvidence::reviewSnapshot($case)['video'] ?? [];
        return $video && !$video->cleaned_at && $video->state === 'ready'
            && $video->id === ($snapshot['id'] ?? null) && $video->attempt === ($snapshot['attempt'] ?? null)
            && $video->property_id === (int) $case->context_property_id ? $video : null;
    }

    private function serve(Request $request, ListingVideo $video, string $asset, CloudAssetStorageService $storage): Response
    {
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
