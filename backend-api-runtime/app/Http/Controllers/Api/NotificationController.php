<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SupportModerationAction;
use App\Models\PropertyPlatformReceivable;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\BrokerAvailabilityService;
use App\Services\TemporaryAccountSuspension;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    private const WORK_ENTITIES = ['support_task', 'support_staff_thread', 'executive_support_task'];

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */ $user=$request->user();
        $data=$request->validate([
            'page'=>['sometimes','integer','min:1'],
            'per_page'=>['sometimes','integer','between:1,200'],
            'platform_history'=>['sometimes','boolean'],
            'unread_only'=>['sometimes','boolean'],
            'work_only'=>['sometimes','boolean'],
        ]);
        $suspension = TemporaryAccountSuspension::forRequest($request);
        $platformHistory = $request->boolean('platform_history');
        $query = $this->notificationsFor($user, $platformHistory, now(), $request->boolean('work_only'), $suspension);
        if ($platformHistory || $suspension !== null) {
            $unreadCount = (clone $query)->whereNull('read_at')->count();
            $query->latest('created_at');
        }
        // The active decision remains accessible even after it has been read.
        if ($suspension === null && (!$platformHistory || $request->boolean('unread_only'))) {
            $query->whereNull('read_at');
        }
        $page = $query->latest('id')
            ->paginate((int)($data['per_page']??200),['*'],'page',(int)($data['page']??1));
        $meta = [
            'current_page'=>$page->currentPage(),'last_page'=>$page->lastPage(),
            'per_page'=>$page->perPage(),'total'=>$page->total(),
        ];
        if ($platformHistory || $suspension !== null) {
            $meta['unread_count'] = $unreadCount;
        }
        if ($suspension !== null) {
            $meta['active_account_suspension'] = true;
        }
        return response()->json([
            'data' => $page->getCollection()->map(fn (UserNotification $notice) => $this->data($notice, $suspension))->values(),
            'meta' => $meta,
        ])->header('Cache-Control', 'private, no-store');
    }
    public function unreadCount(Request $request): JsonResponse
    {
        /** @var User $user */ $user=$request->user();
        $request->validate(['platform_history'=>['sometimes','boolean']]);
        $count = $this->notificationsFor($user, $request->boolean('platform_history'), now(),
                suspension: TemporaryAccountSuspension::forRequest($request))
            ->whereNull('read_at')->count();
        return response()->json(['data'=>['count'=>$count]]);
    }
    public function open(Request $request, int $notification): JsonResponse
    {
        $suspension=TemporaryAccountSuspension::forRequest($request);
        $notice=$this->notificationsFor($request->user(),false,now(),suspension:$suspension)
            ->whereKey($notification)->firstOrFail();
        if (!$notice->read_at) $notice->forceFill(['read_at'=>now()])->save();
        return response()->json(['data'=>$this->data($notice,$suspension)])
            ->header('Cache-Control','private, no-store');
    }

    public function read(Request $request, UserNotification $notification): JsonResponse
    {
        /** @var User $user */ $user=$request->user();abort_unless((int)$notification->user_id===(int)$user->id,404);
        $suspension = TemporaryAccountSuspension::forRequest($request);
        if ($suspension !== null) {
            abort_unless(TemporaryAccountSuspension::onlyNotice(UserNotification::query(), $suspension)
                ->whereKey($notification->id)->exists(), 404);
        }
        if(!$notification->read_at)$notification->forceFill(['read_at'=>now()])->save();
        return response()->json(['message'=>'Notification marked read.','data'=>$this->data($notification, $suspension)]);
    }
    public function readAll(Request $request): JsonResponse
    {
        /** @var User $user */ $user=$request->user();
        $now = now();
        $count = $this->notificationsFor($user, false, $now,
                suspension: TemporaryAccountSuspension::forRequest($request))
            ->whereNull('read_at')->update(['read_at' => $now]);
        return response()->json(['message'=>'Notifications marked read.','data'=>['updated'=>$count]]);
    }

    public function readAllHistory(Request $request): JsonResponse
    {
        /** @var User $user */ $user=$request->user();
        $request->validate(['work_only' => ['sometimes', 'boolean']]);
        $now = now();
        $count = $this->notificationsFor($user, true, $now, $request->boolean('work_only'),
                TemporaryAccountSuspension::forRequest($request))
            ->whereNull('read_at')->update(['read_at'=>$now]);
        return response()->json(['message'=>'Notifications marked read.','data'=>['updated'=>$count]]);
    }

    private function notificationsFor(User $user, bool $platformHistory, CarbonInterface $now, bool $workOnly = false,
        ?SupportModerationAction $suspension = null): Builder {
        $query = UserNotification::query()->where('user_id', $user->id);
        if ($suspension !== null) {
            return TemporaryAccountSuspension::onlyNotice($query, $suspension);
        }
        if ($workOnly) {
            $query->whereIn('entity_type', self::WORK_ENTITIES);
        }
        if ($platformHistory) {
            $query->where('type', '<>', 'message_received')->where('created_at', '>=', $now->copy()->subDays(7));
        }
        // Resolve every historical copy against the authoritative receivable.
        // A submitted proof or partial payment does not confirm settlement, and
        // the notice/ledger rows remain intact for audit and reconciliation.
        $settled = PropertyPlatformReceivable::query()->owedBy((int) $user->id)
            ->where('status', 'paid')->whereColumn('amount_paid', '>=', 'amount_total')
            ->whereColumn('property_platform_receivables.id', 'user_notifications.entity_id');
        $query->where(fn (Builder $visible) => $visible
            ->where('type', '<>', 'platform_receivable_reminder')
            ->orWhereNull('entity_type')->orWhere('entity_type', '<>', 'property_platform_receivable')
            ->orWhereNotExists($settled->selectRaw('1')->toBase()));
        return $query;
    }

    private function data(UserNotification $n, ?SupportModerationAction $suspension = null): array
    {
        $isListingReminder = $n->type === 'broker_availability_due';
        $title = $isListingReminder ? BrokerAvailabilityService::REMINDER_TITLE : $n->title;
        $body = $isListingReminder ? BrokerAvailabilityService::REMINDER_BODY : $n->body;
        $data = $n->data;
        if ($suspension !== null && $n->entity_type === 'support_moderation' && (int) $n->entity_id === (int) $suspension->id) {
            $title = 'تم إيقاف حسابك مؤقتًا';
            $body = 'افتح تفاصيل الإيقاف لمعرفة السبب والمدة.';
            $data = array_merge($data ?? [], ['ends_at' => $suspension->expires_at?->toIso8601String(),
                'active_account_suspension' => true]);
        }
        return ['id'=>$n->id,'type'=>$n->type,
            'title'=>$title,'body'=>$body,
            'entity_type'=>$n->entity_type,'entity_id'=>$n->entity_id,'data'=>$data,
            'read_at'=>$n->read_at?->toIso8601String(),'created_at'=>$n->created_at?->toIso8601String()];
    }
}
