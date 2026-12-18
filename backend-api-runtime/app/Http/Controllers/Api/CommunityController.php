<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\AdvertiserRating;
use App\Models\ListingComment;
use App\Models\Property;
use App\Models\User;
use App\Services\ApiTokenService;
use App\Services\AuditLogService;
use App\Services\ContentModeration\CapabilityRestriction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CommunityController extends Controller
{
    public function __construct(
        private readonly ApiTokenService $tokens,
        private readonly AuditLogService $audit,
    ) {}

    public function comments(Request $request, Property $property): JsonResponse
    {
        abort_unless($property->isPubliclyVisible(), 404);
        $viewer=$this->tokens->authenticate($request,false);
        $rows=ListingComment::query()->publiclyVisible()->where('property_id',$property->id)->latest('id')->limit(100)->get();
        return response()->json(['data'=>$rows->map(fn(ListingComment $comment)=>$this->commentData($comment,$viewer))->values()]);
    }

    public function storeComment(Request $request, Property $property): JsonResponse
    {
        /** @var User $user */ $user=$request->user();
        abort_unless($property->isPubliclyVisible(), 404);
        app(CapabilityRestriction::class)->assertAllowed($user, 'comments');
        $validated=$request->validate(['body'=>['required','string','min:2','max:1500']]);
        $validated=app(\App\Services\ContentModeration\ContentModerationWriteService::class)->guard($request,'comment',$validated,newType:'comment');
        $comment = DB::transaction(function () use ($request, $property, $user, $validated): ListingComment {
            app(CapabilityRestriction::class)->lockAndAssert($user, 'comments');
            $comment=ListingComment::query()->create([
                'property_id'=>$property->id,'author_user_id'=>$user->id,'author_name_snapshot'=>$user->name,
                'body'=>trim($validated['body']),'status'=>'visible',
            ]);
            app(\App\Services\ContentModeration\ContentModerationWriteService::class)->bind($request,$comment,'comment');
            $this->audit->record($user,'community.comment_created',$comment,['property_id'=>$property->id],$request,$user->id);

            return $comment;
        });
        return response()->json(['message'=>'Comment added.','data'=>$this->commentData($comment,$user)],201);
    }

    public function updateComment(Request $request, ListingComment $comment): JsonResponse
    {
        /** @var User $user */ $user=$request->user();
        abort_unless((int)$comment->author_user_id===(int)$user->id,403);
        abort_if($comment->status==='deleted',409,'Deleted comments cannot be edited.');
        app(CapabilityRestriction::class)->assertAllowed($user, 'comments');
        $validated=$request->validate(['body'=>['required','string','min:2','max:1500']]);
        $validated=app(\App\Services\ContentModeration\ContentModerationWriteService::class)->guard($request,'comment',$validated,$comment);
        DB::transaction(function () use ($request, $user, $comment, $validated): void {
            app(CapabilityRestriction::class)->lockAndAssert($user, 'comments');
            $locked = ListingComment::query()->lockForUpdate()->findOrFail($comment->id);
            abort_if($locked->status === 'deleted', 409, 'Deleted comments cannot be edited.');
            $locked->forceFill(['body'=>trim($validated['body']),'edited_at'=>now()])->save();
            $this->audit->record($user,'community.comment_edited',$locked,[],$request,$user->id);
        });
        return response()->json(['message'=>'Comment updated.','data'=>$this->commentData($comment->fresh(),$user)]);
    }

    public function deleteComment(Request $request, ListingComment $comment): JsonResponse
    {
        /** @var User $user */ $user=$request->user();
        abort_unless((int)$comment->author_user_id===(int)$user->id,403);
        if($comment->status!=='deleted'){
            $comment->forceFill(['status'=>'deleted','edited_at'=>now()])->save();
            $this->audit->record($user,'community.comment_deleted',$comment,[],$request,$user->id);
        }
        return response()->json(['message'=>'Comment removed.']);
    }

    public function hideComment(Request $request, ListingComment $comment): JsonResponse
    {
        /** @var User $actor */ $actor=$request->user();
        $validated=$request->validate(['reason'=>['required','string','min:5','max:500']]);
        abort_if($comment->status==='deleted',409,'Deleted comments cannot be moderated.');
        $comment->forceFill([
            'status'=>'hidden','moderated_by_user_id'=>$actor->id,'moderated_by_name_snapshot'=>$actor->name,
            'moderation_reason'=>trim($validated['reason']),'moderated_at'=>now(),
        ])->save();
        $this->audit->record($actor,'community.comment_hidden',$comment,['reason'=>$validated['reason']],$request,$comment->author_user_id);
        return response()->json(['message'=>'Comment hidden.','data'=>$this->commentData($comment->fresh(),$actor,true)]);
    }

    public function unhideComment(Request $request, ListingComment $comment): JsonResponse
    {
        /** @var User $actor */ $actor=$request->user();
        abort_unless($comment->status==='hidden',409);
        $text=app(\App\Services\ContentModeration\ContentModerationWriteService::class)->guard(
            $request,'comment',['body'=>$comment->body],$comment,User::query()->find($comment->author_user_id));
        $sourceBody=$comment->body;
        $comment=\Illuminate\Support\Facades\DB::transaction(function()use($comment,$actor,$text,$sourceBody){
            $locked=ListingComment::query()->lockForUpdate()->findOrFail($comment->id);
            abort_unless($locked->status==='hidden' && $locked->body===$sourceBody,409,'تغير التعليق. أعد فتحه قبل استعادته.');
            $locked->forceFill([
                'body'=>$text['body'],
                'status'=>'visible','moderated_by_user_id'=>$actor->id,'moderated_by_name_snapshot'=>$actor->name,
                'moderation_reason'=>null,'moderated_at'=>now(),
            ])->save();
            return $locked;
        });
        $this->audit->record($actor,'community.comment_unhidden',$comment,[],$request,$comment->author_user_id);
        return response()->json(['message'=>'Comment restored.','data'=>$this->commentData($comment->fresh(),$actor,true)]);
    }

    public function ratingSummary(Request $request, User $advertiser): JsonResponse
    {
        abort_if($advertiser->account_status === User::STATUS_DELETED && AuditLog::isErasedSupportAccount($advertiser->id), 404);
        $viewer=$this->tokens->authenticate($request,false);
        return response()->json(['data'=>$this->ratingSummaryData($advertiser,$viewer)]);
    }

    public function upsertRating(Request $request, User $advertiser): JsonResponse
    {
        abort_if($advertiser->account_status === User::STATUS_DELETED && AuditLog::isErasedSupportAccount($advertiser->id), 404);
        /** @var User $rater */ $rater=$request->user();
        app(CapabilityRestriction::class)->assertAllowed($rater, 'comments');
        if((int)$rater->id===(int)$advertiser->id) throw ValidationException::withMessages(['advertiser'=>['You cannot rate your own advertiser account.']]);
        $validated=$request->validate([
            'rating'=>['required','integer','between:1,5'],
            'comment'=>['nullable','string','max:1000'],
            'property_id'=>['nullable','integer','exists:properties,id'],
        ]);
        $completed=\App\Models\BrokerDealOutcome::query()->where('advertiser_user_id',$advertiser->id)
            ->where('customer_user_id',$rater->id)->where('status','confirmed')
            ->when(isset($validated['property_id']),fn ($q) => $q->where('property_id',$validated['property_id']))
            ->latest('id')->first();
        if (!$completed) throw ValidationException::withMessages(['advertiser'=>['التقييم متاح فقط بعد صفقة أكدها الطرفان.']]);

        $existing=AdvertiserRating::query()->where('advertiser_user_id',$advertiser->id)->where('rater_user_id',$rater->id)->first();
        $validated=app(\App\Services\ContentModeration\ContentModerationWriteService::class)->guard($request,'rating',$validated,$existing,newType:'rating');
        $created = DB::transaction(function () use ($request, $rater, $advertiser, $completed, $validated): bool {
            app(CapabilityRestriction::class)->lockAndAssert($rater, 'comments');
            $rating = AdvertiserRating::query()->where('advertiser_user_id', $advertiser->id)
                ->where('rater_user_id', $rater->id)->lockForUpdate()->first();
            $created = $rating === null;
            $rating ??= new AdvertiserRating(['advertiser_user_id' => $advertiser->id, 'rater_user_id' => $rater->id, 'status' => 'visible']);
            $rating->fill([
                'broker_deal_outcome_id' => $completed->id, 'rating' => (int) $validated['rating'],
                'comment' => isset($validated['comment']) ? trim((string) $validated['comment']) : null,
                'source_property_id' => $completed->property_id,
                'advertiser_name_snapshot' => $advertiser->name, 'rater_name_snapshot' => $rater->name,
            ])->save();
            app(\App\Services\ContentModeration\ContentModerationWriteService::class)->bind($request, $rating, 'rating');
            $this->audit->record($rater, $created ? 'community.rating_created' : 'community.rating_updated', $rating,
                ['advertiser_user_id' => $advertiser->id, 'rating' => $rating->rating], $request, $advertiser->id);

            return $created;
        });
        return response()->json(['message'=>$created?'Rating added.':'Rating updated.','data'=>$this->ratingSummaryData($advertiser,$rater)],$created?201:200);
    }

    public function deleteRating(Request $request, User $advertiser): JsonResponse
    {
        /** @var User $rater */ $rater=$request->user();
        $rating=AdvertiserRating::query()->where('advertiser_user_id',$advertiser->id)->where('rater_user_id',$rater->id)->firstOrFail();
        $id=$rating->id;$rating->delete();
        $this->audit->record($rater,'community.rating_deleted',null,['rating_id'=>$id,'advertiser_user_id'=>$advertiser->id],$request,$advertiser->id);
        return response()->json(['message'=>'Rating removed.']);
    }

    public function hideRating(Request $request, AdvertiserRating $rating): JsonResponse
    {
        /** @var User $actor */ $actor=$request->user();
        $validated=$request->validate(['reason'=>['required','string','min:5','max:500']]);
        $rating->forceFill([
            'status'=>'hidden','moderated_by_user_id'=>$actor->id,'moderated_by_name_snapshot'=>$actor->name,
            'moderation_reason'=>trim($validated['reason']),'moderated_at'=>now(),
        ])->save();
        $this->audit->record($actor,'community.rating_hidden',$rating,['reason'=>$validated['reason']],$request,$rating->rater_user_id);
        return response()->json(['message'=>'Rating hidden.']);
    }

    public function unhideRating(Request $request, AdvertiserRating $rating): JsonResponse
    {
        /** @var User $actor */ $actor=$request->user();
        abort_unless($rating->status==='hidden',409);
        $text=app(\App\Services\ContentModeration\ContentModerationWriteService::class)->guard(
            $request,'rating',['comment'=>$rating->comment],$rating,User::query()->find($rating->rater_user_id));
        $sourceComment=$rating->comment;
        $rating=\Illuminate\Support\Facades\DB::transaction(function()use($rating,$actor,$text,$sourceComment){
            $locked=AdvertiserRating::query()->lockForUpdate()->findOrFail($rating->id);
            abort_unless($locked->status==='hidden' && $locked->comment===$sourceComment,409,'تغير التقييم. أعد فتحه قبل استعادته.');
            $locked->forceFill(['comment'=>$text['comment'],'status'=>'visible','moderated_by_user_id'=>$actor->id,
                'moderated_by_name_snapshot'=>$actor->name,'moderation_reason'=>null,'moderated_at'=>now()])->save();
            return $locked;
        });
        $this->audit->record($actor,'community.rating_unhidden',$rating,[],$request,$rating->rater_user_id);
        return response()->json(['message'=>'Rating restored.']);
    }

    private function commentData(ListingComment $comment, ?User $viewer, bool $includeModeration=false): array
    {
        $data=[
            'id'=>$comment->id,'property_id'=>$comment->property_id,'author_user_id'=>$comment->author_user_id,
            'author_name'=>$comment->author_name_snapshot,'body'=>$comment->body,'status'=>$comment->status,
            'edited_at'=>$comment->edited_at?->toIso8601String(),'created_at'=>$comment->created_at?->toIso8601String(),
            'is_owner'=>$viewer!==null&&(int)$viewer->id===(int)$comment->author_user_id,
        ];
        if($includeModeration){$data['moderation_reason']=$comment->moderation_reason;$data['moderated_at']=$comment->moderated_at?->toIso8601String();}
        return $data;
    }

    private function ratingSummaryData(User $advertiser, ?User $viewer): array
    {
        $base=AdvertiserRating::query()->publiclyVisible()->confirmedCustomerRatings()->where('advertiser_user_id',$advertiser->id);
        $count=(clone $base)->count();$average=$count>0?round((float)(clone $base)->avg('rating'),2):0.0;
        $distribution=[];for($score=1;$score<=5;$score++)$distribution[(string)$score]=(clone $base)->where('rating',$score)->count();
        $mine=$viewer?AdvertiserRating::query()->where('advertiser_user_id',$advertiser->id)->where('rater_user_id',$viewer->id)->first():null;
        return [
            'advertiser_id'=>$advertiser->id,'advertiser_name'=>$advertiser->name,'average'=>$average,'count'=>$count,
            'distribution'=>$distribution,
            'can_rate'=>$viewer && \App\Models\BrokerDealOutcome::query()->where('advertiser_user_id',$advertiser->id)->where('customer_user_id',$viewer->id)->where('status','confirmed')->exists(),
            'my_rating'=>$mine?['id'=>$mine->id,'rating'=>(int)$mine->rating,'comment'=>$mine->comment,'status'=>$mine->status]:null,
        ];
    }
}
