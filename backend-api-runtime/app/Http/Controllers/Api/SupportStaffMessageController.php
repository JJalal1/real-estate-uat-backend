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
        if ($request->boolean('directory')) {
            return response()->json(['data' => $this->directory($actor)]);
        }
        abort_unless($actor->isActive() && $actor->hasRole('support_agent'), 403);
        $contacts = DB::table('support_teams as t')->join('users as u','u.id','=','t.manager_user_id')
            ->whereIn('t.id',$this->routing->memberTeamIds($actor,true))->where('t.is_active',true)
            ->where('u.id','<>',$actor->id)->where('u.account_status','active')->whereNotNull('u.phone_verified_at')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('user_role as ur')->join('roles as r','r.id','=','ur.role_id')
                ->whereColumn('ur.user_id','u.id')->where('r.key','support_manager'))
            ->orderBy('t.name_ar')->get(['t.id as team_id','t.name_ar as team_name','u.id as manager_id','u.name']);
        return response()->json(['data'=>$contacts]);
    }

    private function directory(User $actor): array
    {
        $executive = $this->isExecutive($actor);
        $manager = $actor->hasRole('support_manager');
        $agent = $actor->hasRole('support_agent');
        abort_unless($actor->isActive() && ($executive || $manager || $agent), 403);
        $managed = $executive || $manager ? $this->routing->managedTeamIds($actor) : [];
        $memberships = $agent ? $this->routing->memberTeamIds($actor, true) : [];
        $teams = DB::table('support_teams')->whereIn('id', array_unique([...$managed, ...$memberships]))
            ->where('is_active', true)->orderBy('id')->get()->keyBy('id');
        $members = DB::table('support_team_members')->whereIn('support_team_id', $teams->keys())
            ->where('member_role', 'agent')->get()->groupBy('support_team_id');
        $ids = $teams->pluck('manager_user_id')->merge($members->flatten(1)->pluck('user_id'))
            ->filter()->unique()->values();
        $people = User::query()->with('roles')->whereIntegerInRaw('id', $ids->all())
            ->get()->keyBy('id');
        $director = $executive ? null : $this->director($actor);
        $directory = [];
        $priority = ['executive' => 0, 'team' => 1, 'executive_direct' => 2, 'peer' => 3];
        $add = function (User $person, object $team, string $channel, ?string $name = null) use ($actor, $priority, &$directory): void {
            if (!$person->isActive() || $person->is($actor)) return;
            $existing = $directory[$person->id]['channel'] ?? null;
            if ($existing !== null && $priority[$existing] <= $priority[$channel]) return;
            $directory[$person->id] = [
                'user_id' => (int) $person->id,
                'team_id' => (int) $team->id,
                'team_name' => $team->name_ar,
                'channel' => $channel,
                'name' => $name ?? $person->name,
                'avatar_url' => $person->publicAvatarUrl(),
            ];
        };

        foreach ($teams as $team) {
            $teamId = (int) $team->id;
            $manages = !$executive && in_array($teamId, $managed, true);
            $teamManager = $people->get($team->manager_user_id);
            if (($executive || !$manages) && $teamManager?->hasRole('support_manager')) {
                $add($teamManager, $team, $executive ? 'executive' : 'team');
            }
            foreach ($members->get($teamId, []) as $member) {
                $person = $people->get($member->user_id);
                if (!$person?->hasRole('support_agent') || $teamManager?->is($person)) continue;
                $add($person, $team, $executive ? 'executive_direct' : ($manages ? 'team' : 'peer'));
            }
            if ($director !== null) {
                $add($director, $team, $manages ? 'executive' : 'executive_direct', 'المدير العام');
            }
        }

        return array_values($directory);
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
        $executive = $this->isExecutive($actor);
        abort_unless($actor->isActive() && ($executive || $actor->hasRole('support_manager') || $actor->hasRole('support_agent')), 403);
        $v = $request->validate([
            'channel' => ['required', Rule::in(['team', 'executive', 'peer', 'executive_direct'])],
            'member_id' => ['required_if:channel,team,peer,executive_direct', 'integer', 'min:1'],
            'team_id' => ['nullable', 'integer', 'min:1'],
        ]);
        if (in_array($v['channel'], ['peer', 'executive_direct'], true)) {
            $recipient = User::query()->findOrFail($v['member_id']);
            abort_unless($recipient->isActive() && !$recipient->is($actor), 404);
            $teams = $this->directTeamIds($actor, $recipient, $v['channel']);
            $thread = DB::table('support_staff_threads')
                ->where('channel', $v['channel'])
                ->where('manager_user_id', min($actor->id, $recipient->id))
                ->where('recipient_user_id', max($actor->id, $recipient->id))
                ->whereIn('support_team_id', $teams)->orderBy('id')->first();
            if (isset($v['team_id'])) abort_unless(in_array((int) $v['team_id'], $teams, true), 404);
            sort($teams);
            $teamId = $thread ? (int) $thread->support_team_id : ($teams[0] ?? null);
            abort_unless($teamId, 404);
            return $this->openThread($actor, $teamId, min($actor->id, $recipient->id),
                max($actor->id, $recipient->id), $v['channel']);
        }
        if ($executive) {
            abort_unless($v['channel'] === 'executive' && isset($v['team_id']), 422);
            $teamId = (int) $v['team_id'];
            $managerId = DB::table('support_teams')->where('id', $teamId)
                ->where('is_active', true)->value('manager_user_id');
            $manager = User::query()->find($managerId);
            abort_unless($manager?->isActive() && $manager->hasRole('support_manager')
                && !$manager->is($actor) && in_array($teamId, $this->routing->managedTeamIds($manager), true), 404);

            return $this->openThread($actor, $teamId, (int) $manager->id, (int) $actor->id, 'executive');
        }

        if ($v['channel'] === 'team' && isset($v['team_id']) && (int)$v['member_id'] !== (int)$actor->id) {
            $teamId = (int)$v['team_id'];
            $managerId = DB::table('support_teams')->where('id',$teamId)->where('is_active',true)->value('manager_user_id');
            if ($managerId && (int)$v['member_id'] === (int)$managerId && in_array($teamId,$this->routing->memberTeamIds($actor,true),true)) {
                $manager = User::find($managerId);
                abort_unless($manager?->isActive() && $manager->hasRole('support_manager'),404);
                return $this->openThread($actor,$teamId,(int)$managerId,(int)$actor->id,'team');
            }
        }
        abort_unless($actor->hasRole('support_manager'),403);
        $teamIds = $this->routing->managedTeamIds($actor);
        $teams = DB::table('support_teams')->whereIn('id', $teamIds)->where('is_active', true);
        if (isset($v['team_id'])) $teams->where('id', $v['team_id']);
        if ($v['channel'] === 'team') {
            $recipient = User::query()->findOrFail((int) $v['member_id']);
            $teams->whereIn('id', DB::table('support_team_members')->select('support_team_id')
                ->where('user_id', $recipient->id)->where('member_role', 'agent'));
        } else {
            $recipient = $this->director($actor);
        }
        $teamId = $teams->orderBy('id')->value('id');
        abort_unless($teamId && $recipient?->isActive() && !$recipient->is($actor), 404);
        return $this->openThread($actor, (int) $teamId, (int) $actor->id, (int) $recipient->id, $v['channel']);
    }

    private function directTeamIds(User $first, User $second, string $channel): array
    {
        if ($channel === 'peer') {
            if (!$first->hasRole('support_agent') || !$second->hasRole('support_agent')) return [];
            return array_values(array_intersect(
                $this->routing->memberTeamIds($first, true),
                $this->routing->memberTeamIds($second, true),
            ));
        }
        $executiveFirst = $this->isExecutive($first);
        if ($executiveFirst === $this->isExecutive($second)) return [];
        $agent = $executiveFirst ? $second : $first;
        return $agent->hasRole('support_agent') ? $this->routing->memberTeamIds($agent, true) : [];
    }

    private function openThread(User $actor, int $team, int $manager, int $recipient, string $channel): JsonResponse
    {
        $identity = [
            'support_team_id' => $team,
            'manager_user_id' => $manager,
            'recipient_user_id' => $recipient,
            'channel' => $channel,
        ];
        DB::table('support_staff_threads')->insertOrIgnore($identity + ['created_at' => now(), 'updated_at' => now()]);
        $thread = DB::table('support_staff_threads')->where($identity)->first();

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
        $tasks = SupportTask::query()->where('support_team_id', $thread->support_team_id)
            ->where('source_type', '!=', 'contact_followup');
        if ($thread->channel === 'collection') {
            return $tasks->where('source_type', 'receivable_followup')
                ->where('assigned_to_user_id', $thread->recipient_user_id);
        }
        if (in_array($thread->channel, ['peer', 'executive_direct'], true)) {
            return $tasks->whereRaw('1 = 0');
        }
        if ($thread->channel !== 'team') return $tasks;
        return $tasks->where('assigned_to_user_id', $thread->recipient_user_id)->whereNotNull('claimed_at')
            ->where(function ($query) use ($thread): void {
                foreach (['listing_review' => ['listing_review'], 'payment_review' => ['payment_review', 'receivable_followup'],
                    'support_ticket' => ['support_ticket', 'report', 'account_verification']] as $type => $sources) {
                    $eligible = $this->routing->eligibleAgents($type)->where('member.user_id', $thread->recipient_user_id)
                        ->where('team.id', $thread->support_team_id)->selectRaw('1');
                    $query->orWhere(fn ($tasks) => $tasks->whereIn('source_type', $sources)->whereExists($eligible));
                }
            });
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
                'رسالة جديدة من فريق الدعم', 'افتح المحادثة لقراءة الرسالة.', 'support_staff_thread', (int) $thread->id);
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
        $manager = User::query()->find($thread->manager_user_id);
        $recipient = User::query()->find($thread->recipient_user_id);
        if (!$manager?->isActive() || !$recipient?->isActive()) return false;
        if (in_array($thread->channel, ['peer', 'executive_direct'], true)) {
            return in_array((int) $thread->support_team_id,
                $this->directTeamIds($manager, $recipient, $thread->channel), true);
        }
        if ($thread->channel === 'collection') {
            return ($manager->is_platform_owner || $manager->hasRole('super_admin'))
                && $this->routing->eligibleAgents('payment_review')->where('team.id', $thread->support_team_id)
                    ->where('member.user_id', $recipient->id)->exists();
        }
        if (!$manager->hasRole('support_manager')) return false;
        $team = DB::table('support_teams')->where('id', $thread->support_team_id)->first();
        if (!$team) return false;
        if ($team->is_active) {
            if (!in_array((int) $team->id, $this->routing->managedTeamIds($manager), true)) return false;
        } elseif (!$this->canReadArchivedTeam($team, $manager, $recipient, $thread->channel)) {
            return false;
        }
        if ($thread->channel === 'executive') return $recipient->is_platform_owner || $recipient->hasRole('super_admin');

        return DB::table('support_team_members')->where('support_team_id', $thread->support_team_id)
            ->where('user_id', $recipient->id)->where('member_role', 'agent')->exists();
    }

    private function canReadArchivedTeam(object $team, User $manager, User $recipient, string $channel): bool
    {
        $canonical = (int) ($team->archived_into_team_id ?? 0);
        if (!$canonical || !DB::table('support_teams')->where('id', $canonical)->where('is_active', true)->exists()) {
            return false;
        }
        $historicalManager = (int) $team->manager_user_id === (int) $manager->id
            || DB::table('support_team_members')->where('support_team_id', $team->id)
                ->where('user_id', $manager->id)->where('member_role', 'manager')->exists();

        return $historicalManager && ($channel === 'executive'
            || ($recipient->hasRole('support_agent')
                && in_array($canonical, $this->routing->memberTeamIds($recipient, true), true)));
    }

    private function canReply(object $thread): bool
    {
        if ($thread->channel === 'collection') {
            return $this->shareableTasks($thread)->whereIn('status', SupportTaskService::ACTIVE_STATUSES)->exists();
        }

        return DB::table('support_teams')->where('id', $thread->support_team_id)->where('is_active', true)->exists();
    }

    private function summary(User $actor, object $thread): array
    {
        $managerSide = (int) $thread->manager_user_id === (int) $actor->id;
        $other = $managerSide ? $thread->recipient_user_id : $thread->manager_user_id;
        $participant = User::query()->find($other);
        $name = $participant && $this->isExecutive($participant) && in_array($thread->channel, ['executive', 'executive_direct'], true)
            ? 'المدير العام' : $participant?->name;
        $last = DB::table('support_staff_messages')->where('support_staff_thread_id', $thread->id)->latest('id')->first();

        return [
            'id' => (int) $thread->id,
            'channel' => $thread->channel,
            'name' => $name,
            'other_user_id' => (int) $other,
            'avatar_url' => $participant?->publicAvatarUrl(),
            'team' => DB::table('support_teams')->where('id', $thread->support_team_id)->value('name_ar'),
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
