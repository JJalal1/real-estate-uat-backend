<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PropertyPlatformReceivable;
use App\Models\SupportTask;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\ReceivableFollowUpService;
use App\Services\SupportTaskService;
use App\Services\SupportTeamRoutingService;
use App\Services\UserNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SupportStaffMessageController extends Controller
{
    public function __construct(
        private readonly SupportTeamRoutingService $routing,
        private readonly UserNotificationService $notifications,
    ) {}

    public function contacts(Request $request): JsonResponse
    {
        $actor = $request->user();
        $executive = $this->isExecutive($actor);
        abort_unless($actor->isActive() && ($executive || $actor->hasRole('support_agent')), 403);

        $contacts = User::query()->where('account_status', User::STATUS_ACTIVE)->whereNotNull('phone_verified_at')
            ->whereKeyNot($actor->id)->whereHas('roles', fn ($roles) => $roles->where('roles.key', 'support_agent'))
            ->orderBy('name')->get()->map(fn (User $user) => [
                'user_id' => $user->id,
                'channel' => $executive ? 'executive_direct' : 'peer',
                'name' => $user->name,
                'avatar_url' => $user->publicAvatarUrl(),
            ]);

        $director = $executive ? null : $this->director($actor);
        if ($director) {
            $contacts->push([
                'user_id' => $director->id, 'channel' => 'executive_direct',
                'name' => 'المدير العام', 'avatar_url' => $director->publicAvatarUrl(),
            ]);
        }

        return response()->json(['data' => $contacts->unique('user_id')->values()]);
    }

    private function isExecutive(User $actor): bool
    {
        return $actor->is_platform_owner || $actor->hasRole('super_admin');
    }

    private function director(User $actor): ?User
    {
        return User::query()->where('account_status', User::STATUS_ACTIVE)->whereNotNull('phone_verified_at')
            ->where('id', '!=', $actor->id)
            ->where(fn ($query) => $query->where('is_platform_owner', true)
                ->orWhereHas('roles', fn ($roles) => $roles->where('key', 'super_admin')))
            ->orderByDesc('is_platform_owner')->orderBy('id')->first();
    }

    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();
        $threads = DB::table('support_staff_threads')
            ->where(fn ($query) => $query->where('manager_user_id', $actor->id)->orWhere('recipient_user_id', $actor->id))
            ->latest('updated_at')->latest('id')->cursor();
        $result = [];
        foreach ($threads as $thread) {
            if (!$this->mayRead($actor, $thread)) continue;
            $result[] = $this->summary($actor, $thread);
            if (count($result) >= 60) break;
        }

        return response()->json(['data' => $result]);
    }

    public function open(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->isActive() && ($this->isExecutive($actor) || $actor->hasRole('support_agent')), 403);
        $data = $request->validate([
            'channel' => ['required', Rule::in(['peer', 'executive_direct'])],
            'member_id' => ['required', 'integer', 'min:1'],
        ]);

        $recipient = User::query()->findOrFail($data['member_id']);
        abort_unless(!$recipient->is($actor) && $this->canMessage($actor, $recipient, $data['channel']), 404);
        $centerId = $this->routing->fallbackTeamId();
        abort_unless($centerId, 404);

        return $this->openThread($actor, $centerId, min($actor->id, $recipient->id),
            max($actor->id, $recipient->id), $data['channel']);
    }

    private function canMessage(User $first, User $second, string $channel): bool
    {
        if (!$first->isActive() || !$second->isActive()) return false;

        return match ($channel) {
            'peer' => $first->hasRole('support_agent') && $second->hasRole('support_agent'),
            'executive_direct' => ($this->isExecutive($first) && $second->hasRole('support_agent'))
                || ($this->isExecutive($second) && $first->hasRole('support_agent')),
            'collection' => $this->isExecutive($first) && $second->hasRole('support_agent')
                && $second->hasPermission('payments.review'),
            default => false,
        };
    }

    private function openThread(User $actor, int $team, int $manager, int $recipient, string $channel): JsonResponse
    {
        $identity = [
            'manager_user_id' => $manager,
            'recipient_user_id' => $recipient,
            'channel' => $channel,
        ];
        $thread = DB::table('support_staff_threads')->where($identity)->orderBy('id')->first();
        if (!$thread) {
            $identity['support_team_id'] = $team;
            DB::table('support_staff_threads')->insertOrIgnore($identity + ['created_at' => now(), 'updated_at' => now()]);
            $thread = DB::table('support_staff_threads')->where($identity)->first();
        }

        return response()->json(['data' => $this->summary($actor, $thread)]);
    }

    public function openReceivableConversation(
        Request $request,
        PropertyPlatformReceivable $receivable,
        ReceivableFollowUpService $followUp,
    ): JsonResponse {
        $actor = $request->user();

        return DB::transaction(function () use ($actor, $receivable, $followUp): JsonResponse {
            $task = $followUp->taskForConversation($actor, $receivable);
            abort_if((int) $task->assigned_to_user_id === (int) $actor->id, 422);

            return $this->openThread($actor, (int) $task->support_team_id,
                (int) $actor->id, (int) $task->assigned_to_user_id, 'collection');
        });
    }

    public function show(Request $request, int $threadId): JsonResponse
    {
        $actor = $request->user();
        $thread = $this->thread($actor, $threadId);
        $v = $request->validate(['before' => ['nullable', 'integer', 'min:1']]);
        $messages = DB::table('support_staff_messages')->where('support_staff_thread_id', $threadId)
            ->when(isset($v['before']), fn ($query) => $query->where('id', '<', $v['before']))
            ->latest('id')->limit(50)->get();
        if (!isset($v['before']) && $messages->isNotEmpty()) {
            $this->unread($actor, $threadId)->where('created_at', '<=', $messages->first()->created_at)
                ->update(['read_at' => now()]);
        }
        $ids = $messages->pluck('support_task_id')->filter()->unique()->values();
        $linked = $ids->isEmpty() ? collect() : $this->shareableTasks($thread)->whereIntegerInRaw('id', $ids->all())->pluck('id')->flip();
        $rows = $messages->reverse()->values()->map(fn ($row) => [
                'id' => (int) $row->id, 'mine' => (int) $row->sender_user_id === (int) $actor->id,
                'body' => $row->body, 'task_id' => $linked->has($row->support_task_id) ? (int) $row->support_task_id : null,
                'task_source_type' => $thread->channel === 'collection' && $linked->has($row->support_task_id)
                    ? 'receivable_followup' : null,
                'created_at' => $row->created_at,
            ]);

        return response()->json(['data' => $this->summary($actor, $thread) + ['messages' => $rows]]);
    }

    private function shareableTasks(object $thread): \Illuminate\Database\Eloquent\Builder
    {
        if ($thread->channel !== 'collection') return SupportTask::query()->whereRaw('1 = 0');

        return SupportTask::query()->where('source_type', 'receivable_followup')
            ->where('assigned_to_user_id', $thread->recipient_user_id);
    }

    public function send(Request $request, int $threadId): JsonResponse
    {
        $actor = $request->user();
        $v = $request->validate([
            'body' => ['required', 'string', 'max:4000'],
            'client_key' => ['required', 'uuid'],
            'task_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $body = trim($v['body']);
        abort_if($body === '', 422, 'اكتب رسالتك.');

        DB::transaction(function () use ($actor, $threadId, $v, $body): void {
            $thread = $this->thread($actor, $threadId, true);
            abort_unless($this->canReply($thread), 409, 'هذه المراسلة متاحة للقراءة فقط.');
            if (isset($v['task_id'])) {
                $tasks = $this->shareableTasks($thread)->whereKey($v['task_id']);
                if ($thread->channel === 'collection') {
                    $tasks->whereIn('status', SupportTaskService::ACTIVE_STATUSES);
                }
                abort_unless($tasks->exists(), 404);
            }
            $inserted = DB::table('support_staff_messages')->insertOrIgnore([
                'support_staff_thread_id' => $thread->id,
                'sender_user_id' => $actor->id,
                'support_task_id' => $v['task_id'] ?? null,
                'client_key' => $v['client_key'],
                'body' => $body,
                'created_at' => now(),
            ]);
            if (!$inserted) return;
            DB::table('support_staff_threads')->where('id', $thread->id)->update(['updated_at' => now()]);
            $other = (int) $thread->manager_user_id === (int) $actor->id
                ? (int) $thread->recipient_user_id : (int) $thread->manager_user_id;
            $this->notifications->create($other, 'support_staff_message',
                'رسالة جديدة من الدعم', 'افتح المحادثة لقراءة الرسالة.', 'support_staff_thread', (int) $thread->id);
        });

        return $this->show($request, $threadId);
    }

    private function thread(User $actor, int $id, bool $lock = false): object
    {
        $thread = DB::table('support_staff_threads')->where('id', $id)
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
        abort_unless($thread && $this->mayRead($actor, $thread), 404);

        return $thread;
    }

    private function mayRead(User $actor, object $thread): bool
    {
        if (!in_array((int) $actor->id, [(int) $thread->manager_user_id, (int) $thread->recipient_user_id], true)) return false;
        $first = User::query()->find($thread->manager_user_id);
        $second = User::query()->find($thread->recipient_user_id);

        return $first && $second && $this->canMessage($first, $second, $thread->channel);
    }

    private function canReply(object $thread): bool
    {
        return $thread->channel !== 'collection'
            || $this->shareableTasks($thread)->whereIn('status', SupportTaskService::ACTIVE_STATUSES)->exists();
    }

    private function summary(User $actor, object $thread): array
    {
        $managerSide = (int) $thread->manager_user_id === (int) $actor->id;
        $other = $managerSide ? $thread->recipient_user_id : $thread->manager_user_id;
        $participant = User::query()->find($other);
        $name = $participant && $this->isExecutive($participant) && $thread->channel === 'executive_direct'
            ? 'المدير العام' : $participant?->name;
        $last = DB::table('support_staff_messages')->where('support_staff_thread_id', $thread->id)->latest('id')->first();

        return [
            'id' => (int) $thread->id,
            'channel' => $thread->channel,
            'name' => $name,
            'other_user_id' => (int) $other,
            'avatar_url' => $participant?->publicAvatarUrl(),
            'preview' => $last === null ? null : mb_substr($last->body, 0, 120),
            'last_message_at' => $last === null ? null : \Illuminate\Support\Carbon::parse($last->created_at)->toIso8601String(),
            'last_message_mine' => $last !== null && (int) $last->sender_user_id === (int) $actor->id,
            'unread' => $this->unread($actor, (int) $thread->id)->count(),
            'can_reply' => $this->canReply($thread),
        ];
    }

    private function unread(User $actor, int $thread): \Illuminate\Database\Eloquent\Builder
    {
        return UserNotification::query()->where('user_id', $actor->id)->where('entity_type', 'support_staff_thread')
            ->where('entity_id', $thread)->whereNull('read_at');
    }
}
